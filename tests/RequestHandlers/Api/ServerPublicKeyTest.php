<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use Exception;
use FediE2EE\PKDServer\{
    ActivityPub\ActivityStream,
    AppCache,
    Dependency\HPKE,
    Exceptions\DependencyException,
    Exceptions\ProtocolException,
    Protocol,
    Protocol\RewrapConfig,
    RequestHandlers\Api\ServerPublicKey,
    ServerConfig,
    Tests\HttpTestTrait
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\Factory;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

#[CoversClass(ServerPublicKey::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(ActivityStream::class)]
#[UsesClass(HPKE::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(RewrapConfig::class)]
class ServerPublicKeyTest extends TestCase
{
    use HttpTestTrait;

    /**
     * @throws Exception
     */
    public function testHandle(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $reflector = new ReflectionClass(ServerPublicKey::class);
        $spkHandler = $reflector->newInstanceWithoutConstructor();
        $spkHandler->injectConfig($config);

        $request = $this->makeGetRequest('/api/server-public-key');
        $response = $spkHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/server-public-key', $body['!pkd-context']);
        $this->assertNotEmpty($body['hpke-public-key']);

        // Verify current-time field
        $this->assertArrayHasKey('current-time', $body);
        $this->assertIsString($body['current-time']);

        // Verify hpke-ciphersuite field
        $this->assertArrayHasKey('hpke-ciphersuite', $body);
        $this->assertIsString($body['hpke-ciphersuite']);
        $this->assertSame('X-Wing, HKDF-SHA256, ChaCha20Poly1305', $body['hpke-ciphersuite']);
        $key = Base64UrlSafe::decodeNoPadding($body['hpke-public-key']);
        $this->assertSame(Base64UrlSafe::encodeUnpadded(
            hash_hmac('sha256', 'fedi-e2ee/public-key-directory:v1:key-id', $key, true)
        ), $body['hpke-key-id']);
    }

    /**
     * @throws Throwable
     */
    public function testRejectsClassicalConfiguration(): void
    {
        $suite = Factory::dhkem_x25519sha256_hkdf_sha256_chacha20poly1305();
        [$sk, $pk] = $suite->kem->generateKeys();
        $this->expectException(DependencyException::class);
        new HPKE($suite, $sk, $pk);
    }

    /**
     * @throws Throwable
     */
    public function testRetainedKeyRequiresItsOwnIdAndSuite(): void
    {
        $old = $this->getConfig()->getHPKE();
        [$secret, $public] = $old->cs->kem->generateKeys();
        $current = new HPKE($old->cs, $secret, $public, [$old]);
        $this->assertSame($old, $current->select($old->suite(), $old->keyId()));
        $this->assertSame($current, $current->select($current->suite(), $current->keyId()));
        $this->expectException(ProtocolException::class);
        $current->select('DHKEM(X25519, HKDF-SHA256), HKDF-SHA256, ChaCha20Poly1305', $old->keyId());
    }

    /**
     * @throws Throwable
     */
    public function testRejectsClassicalReplicaWrapping(): void
    {
        $suite = Factory::dhkem_x25519sha256_hkdf_sha256_chacha20poly1305();
        $this->expectException(DependencyException::class);
        new RewrapConfig($suite->getSuiteName(), '');
    }

    /**
     * @throws Throwable
     */
    public function testRejectsClassicalWrapperBeforeDecryption(): void
    {
        $actor = 'https://example.com/a';
        $activity = new ActivityStream();
        $activity->actor = $actor;
        $activity->id = $actor . '/1';
        $activity->type = 'Create';
        $activity->object = (object) [
            'to' => ['https://localhost/inbox'],
            'type' => 'Note',
            'content' => json_encode([
                'actor' => $actor,
                '!pkd-context' => 'fedi-e2ee:v1-encrypted-message',
                'encrypted-message' => 'unreadable',
                'hpke-key-id' => $this->getConfig()->getHPKE()->keyId(),
                'hpke-ciphersuite' => 'DHKEM(X25519, HKDF-SHA256), HKDF-SHA256, ChaCha20Poly1305'
            ])
        ];
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Unknown HPKE key or cipher suite');
        (new Protocol($this->getConfig()))->process($activity);
    }
}
