<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Protocol\Actions\AddKey,
    Protocol\Handler,
    Revocation,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Dependency\SigningKeys,
    Dependency\WrappedEncryptedRow,
    Math,
    Meta\Params,
    Middleware\RateLimitMiddleware,
    Protocol,
    RateLimit\DefaultRateLimiting,
    RequestHandlers\Api\Revoke,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait,
    Traits\ConfigTrait
};
use FediE2EE\PKDServer\Protocol\{
    KeyWrapping,
    Payload,
    RewrapConfig
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    MerkleState,
    Peers,
    PublicKeys
};
use FediE2EE\PKDServer\Tables\Records\{
    Actor,
    ActorKey,
    MerkleLeaf,
    Peer
};
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;
use function hash;

#[CoversClass(Revoke::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Peers::class)]
#[UsesClass(Payload::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(Actors::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(Actor::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(Peer::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(RateLimitMiddleware::class)]
#[UsesClass(DefaultRateLimiting::class)]
#[UsesClass(Params::class)]
#[UsesClass(SigningKeys::class)]
class RevokeTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws Throwable
     */
    public function testIncompleteHttpSignatureIsRejected(): void
    {
        $handler = $this->instantiateHandler(Revoke::class, $this->getConfig());
        $request = $this->makePostRequest('/api/revoke', [
            '!pkd-context' => 'fedi-e2ee:v1/api/revoke',
            'current-time' => (string) time(),
            'revocation-token' => 'invalid',
        ], ['Content-Type' => 'application/json']);
        $response = $handler->handle($request->withHeader('Signature', 'incomplete'));
        $this->assertSame(401, $response->getStatusCode());
    }

    /**
     * @throws Throwable
     */
    public function testHandle(): void
    {
        [, $canonical] = $this->makeDummyActor('example.com');
        $keypair = SecretKey::generate();
        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);
        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"subject":"' . $canonical . '"}')
        ]));
        $protocol->setWebFinger($webFinger);

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);

        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // Add a key
        try {
            $addKey = new AddKey($canonical, $keypair->getPublicKey());
        } catch (ServerException $ex) {
            $this->markTestSkipped($ex->getMessage());
        }
        $akm = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $protocol->addKey($encryptedForServer, $canonical);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();

        // Now, let's build a revocation token.
        $revocation = new Revocation();
        $token = $revocation->revokeThirdParty($keypair);

        // RevokeKeyThirdParty uses a minimal bundle: just action + revocation-token
        $revokeJson = json_encode([
            '!pkd-context' => 'fedi-e2ee:v1/api/revoke', 'current-time' => (string) time(),
            'revocation-token' => $token,
        ]);

        // Now, let's revoke this key.
        $request = $this->makePostRequest(
            '/api/revoke',
            $revokeJson,
            ['Content-Type' => 'application/json']
        );

        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }
        $response = $revokeHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('fedi-e2ee:v1/api/revoke', $body['!pkd-context']);
        $this->assertIsString($body['time']);
        $this->assertSame(
            Base64UrlSafe::encodeUnpadded(hash('sha256', $token, true)),
            $body['revocation-token-hash']
        );

        $pks = $this->table('PublicKeys');
        $this->assertEmpty($pks->getPublicKeysFor($canonical));
        $this->assertNotInTransaction();
    }

    /**
     * Test that an empty body throws BundleException
     *
     * @throws Throwable
     */
    public function testEmptyBodyThrowsException(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }

        $request = $this->makePostRequest(
            '/api/revoke',
            '',
            ['Content-Type' => 'application/json']
        );

        // Empty body causes BundleException (not caught by handler)
        $this->assertSame(
            $request->getMethod() === 'POST' ? 400 : 405,
            $revokeHandler->handle($request)->getStatusCode()
        );
    }

    /**
     * Test that invalid JSON body throws BundleException
     *
     * @throws Throwable
     */
    public function testInvalidJsonThrowsException(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }

        $request = $this->makePostRequest(
            '/api/revoke',
            'not-valid-json',
            ['Content-Type' => 'application/json']
        );

        // Invalid JSON causes BundleException (not caught by handler)
        $this->assertSame(
            $request->getMethod() === 'POST' ? 400 : 405,
            $revokeHandler->handle($request)->getStatusCode()
        );
    }

    /**
     * Test that a GET request with empty body throws BundleException
     *
     * @throws Throwable
     */
    public function testGetRequestThrowsException(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }

        $request = $this->makeGetRequest('/api/revoke');

        // GET with empty body causes BundleException (not caught by handler)
        $this->assertSame(
            $request->getMethod() === 'POST' ? 400 : 405,
            $revokeHandler->handle($request)->getStatusCode()
        );
    }

    /**
     * Test that a valid token for non-existent key returns 404
     *
     * @throws Throwable
     */
    public function testRevokesNeverEnrolledKey(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        // Generate a fresh keypair that's never been registered
        $keypair = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);

        $revocation = new Revocation();
        $token = $revocation->revokeThirdParty($keypair);

        // RevokeKeyThirdParty uses a minimal bundle: just action + revocation-token
        $revokeJson = json_encode([
            '!pkd-context' => 'fedi-e2ee:v1/api/revoke', 'current-time' => (string) time(),
            'revocation-token' => $token,
        ]);

        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }

        $request = $this->makePostRequest(
            '/api/revoke',
            $revokeJson,
            ['Content-Type' => 'application/json']
        );
        $response = $revokeHandler->handle($request);

        // Valid tokens also revoke keys that have never enrolled.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testMissingTokenField(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }

        $request = $this->makePostRequest(
            '/api/revoke',
            '{"action": "RevokeKeyThirdParty"}', // Missing other keys
            ['Content-Type' => 'application/json']
        );

        $this->assertSame(400, $revokeHandler->handle($request)->getStatusCode());
    }

    /**
     * @throws Throwable
     */
    public function testInvalidTokenReturns204(): void
    {
        [, $canonical] = $this->makeDummyActor('example.com');
        $keypair = SecretKey::generate();
        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);
        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                '{"subject":"' . $canonical . '"}'
            )
        ]));
        $protocol->setWebFinger($webFinger);

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);

        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // Add a key
        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $protocol->addKey($encryptedForServer, $canonical);

        // Now, let's build a revocation token with a WRONG key.
        $wrongKey = SecretKey::generate();
        $revocation = new Revocation();
        $token = substr($revocation->revokeThirdParty($wrongKey), 0, -4);

        // RevokeKeyThirdParty uses a minimal bundle: just action + revocation-token
        $revokeJson = json_encode([
            '!pkd-context' => 'fedi-e2ee:v1/api/revoke', 'current-time' => (string) time(),
            'revocation-token' => $token,
        ]);

        $request = $this->makePostRequest(
            '/api/revoke',
            $revokeJson,
            ['Content-Type' => 'application/json']
        );

        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }
        $response = $revokeHandler->handle($request);

        // Invalid signature on revocation token should throw ProtocolException -> 204
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('', (string) $response->getBody());
        $this->assertTrue($response->hasHeader('Signature'));
        $this->assertSame(204, $response->getStatusCode());
    }

    /**
     * @throws Throwable
     */
    public function testHandleFlatFormat(): void
    {
        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        /** @var PublicKeys $pks */
        $pks = $this->table('PublicKeys');

        [, $canonical] = $this->makeDummyActor();
        $keypair = SecretKey::generate();
        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);
        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                '{"subject":"' . $canonical . '"}'
            )
        ]));
        $protocol->setWebFinger($webFinger);

        $latestRoot = $this->recentRoot($merkleState);

        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // Add a key
        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $protocol->addKey($encryptedForServer, $canonical);

        // Now, let's build a revocation token.
        $revocation = new Revocation();
        $token = $revocation->revokeThirdParty($keypair);

        // RevokeKeyThirdParty uses a minimal bundle: just action + revocation-token
        $request = $this->makePostRequest(
            '/api/revoke',
            json_encode([
                '!pkd-context' => 'fedi-e2ee:v1/api/revoke',
                'current-time' => (string) time(),
                'revocation-token' => $token,
            ]),
            ['Content-Type' => 'application/json']
        );
        $reflector = new ReflectionClass(Revoke::class);
        $revokeHandler = $reflector->newInstanceWithoutConstructor();
        $revokeHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($revokeHandler);
        }
        $response = $revokeHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('fedi-e2ee:v1/api/revoke', $body['!pkd-context']);
        $this->assertIsString($body['time']);

        $this->assertEmpty($pks->getPublicKeysFor($canonical));
    }
}
