<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\SecretKey;
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Dependency\SigningKeys,
    Dependency\WrappedEncryptedRow,
    Math,
    Protocol,
    Redirect,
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
use FediE2EE\PKDServer\RequestHandlers\Api\{
    GetKey,
    ListKeys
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
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

#[CoversClass(GetKey::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Peers::class)]
#[UsesClass(Peer::class)]
#[UsesClass(Payload::class)]
#[UsesClass(ListKeys::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(Actors::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(Actor::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(Redirect::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(SigningKeys::class)]
class GetKeyTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws Throwable
     */
    public function testHandle(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor('example.com');
        $keypair = SecretKey::generate();
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $protocol = new Protocol($config);
        $webFinger = $this->createWebFingerMock($config, $canonical, 2);
        $protocol->setWebFinger($webFinger);

        $this->addKeyForActor($canonical, $keypair, $protocol, $config);

        // First get the key ID via ListKeys
        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/keys');
        $request = $request->withAttribute('actor_id', $actorId);
        $listKeysHandler = $this->instantiateHandler(ListKeys::class, $config, $webFinger);
        $response = $listKeysHandler->handle($request);
        $body = json_decode($response->getBody()->getContents(), true);
        $keyId = $body['public-keys'][0]['key-id'];

        // Now test GetKey
        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/key/' . $keyId);
        $request = $request->withAttribute('actor_id', $actorId);
        $request = $request->withAttribute('key_id', $keyId);

        $getKeyHandler = $this->instantiateHandler(GetKey::class, $config, $webFinger);
        $response = $getKeyHandler->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/key-info', $body['!pkd-context']);
        $this->assertSame($canonical, $body['actor-id']);
        $this->assertSame(Payload::wireKey($keypair->getPublicKey()), $body['public-key']);
        $this->assertNull($body['revoked']);
        $this->assertNull($body['revoke-root']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testEmptyActorIdRedirects(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(GetKey::class);
        $handler = $reflector->newInstanceWithoutConstructor();
        $handler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($handler);
        }

        $request = $this->makeGetRequest('/api/actor//key/some-key-id')
            ->withAttribute('actor_id', '')
            ->withAttribute('key_id', 'some-key-id');
        $response = $handler->handle($request);

        $this->assertGreaterThanOrEqual(300, $response->getStatusCode());
        $this->assertLessThan(400, $response->getStatusCode());
        $this->assertNotInTransaction();

        $locations = $response->getHeader('Location');
        $this->assertIsArray($locations);
        $this->assertCount(1, $locations);
        $location = array_shift($locations);
        $this->assertSame('/api', $location);
    }

    /**
     * @throws Throwable
     */
    public function testEmptyKeyIdRedirects(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor('example.com');
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $webFinger = $this->createWebFingerMock($config, $canonical, 1);

        $handler = $this->instantiateHandler(GetKey::class, $config, $webFinger);

        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/key/')
            ->withAttribute('actor_id', $actorId)
            ->withAttribute('key_id', '');
        $response = $handler->handle($request);

        $this->assertGreaterThanOrEqual(300, $response->getStatusCode());
        $this->assertLessThan(400, $response->getStatusCode());
        $this->assertNotInTransaction();

        $locations = $response->getHeader('Location');
        $this->assertIsArray($locations);
        $this->assertCount(1, $locations);
        $location = array_shift($locations);
        $this->assertSame('/api/actor/' . urlencode($canonical) . '/keys', $location);
    }

    /**
     * @throws Throwable
     */
    public function testWebFingerErrorReturnsError(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(500, [], 'Internal Server Error')
        ]));

        $reflector = new ReflectionClass(GetKey::class);
        $handler = $reflector->newInstanceWithoutConstructor();
        $handler->injectConfig($config);
        $handler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($handler);
        }

        $request = $this->makeGetRequest('/api/actor/test@example.com/key/some-key')
            ->withAttribute('actor_id', 'test@example.com')
            ->withAttribute('key_id', 'some-key');
        $response = $handler->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertStringStartsWith('A WebFinger error occurred: ', $body['message']);
        $this->assertStringContainsString('Internal Server Error', $body['message']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testActorNotFoundReturns404(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $nonExistentActor = 'nonexistent' . bin2hex(random_bytes(8)) . '@example.com';
        $canonical = 'https://example.com/users/nonexistent' . bin2hex(random_bytes(8));

        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'subject' => 'acct:' . $nonExistentActor,
                'links' => [
                    [
                        'rel' => 'self',
                        'type' => 'application/activity+json',
                        'href' => $canonical
                    ]
                ]
            ])),
        ]));

        $reflector = new ReflectionClass(GetKey::class);
        $handler = $reflector->newInstanceWithoutConstructor();
        $handler->injectConfig($config);
        $handler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($handler);
        }

        $request = $this->makeGetRequest('/api/actor/' . urlencode($nonExistentActor) . '/key/some-key')
            ->withAttribute('actor_id', $nonExistentActor)
            ->withAttribute('key_id', 'some-key');
        $response = $handler->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertStringContainsString('not found', strtolower($body['message']));
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testKeyNotFoundRedirects(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor('example.com');
        $keypair = SecretKey::generate();
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $protocol = new Protocol($config);
        $webFinger = $this->createWebFingerMock($config, $canonical, 2);
        $protocol->setWebFinger($webFinger);

        $this->addKeyForActor($canonical, $keypair, $protocol, $config);
        $handler = $this->instantiateHandler(GetKey::class, $config, $webFinger);
        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/key/nonexistent-key')
            ->withAttribute('actor_id', $actorId)
            ->withAttribute('key_id', 'nonexistent-key');
        $response = $handler->handle($request);

        $this->assertGreaterThanOrEqual(300, $response->getStatusCode());
        $this->assertLessThan(400, $response->getStatusCode());
        $this->assertNotInTransaction();

        $locations = $response->getHeader('Location');
        $this->assertIsArray($locations);
        $this->assertCount(1, $locations);
        $location = array_shift($locations);
        $this->assertSame('/api/actor/' . urlencode($canonical) . '/keys', $location);
    }
}
