<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Protocol\{
    Actions\AddAuxData,
    Actions\AddKey,
    Handler
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Dependency\SigningKeys,
    Dependency\WrappedEncryptedRow,
    Exceptions\DependencyException,
    Math,
    Meta\Params,
    Protocol,
    Redirect,
    RequestHandlers\Api\Actor,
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
    AuxData,
    MerkleState,
    Peers,
    PublicKeys
};
use FediE2EE\PKDServer\Tables\Records\{
    Actor as ActorRecord,
    ActorKey,
    MerkleLeaf,
    Peer
};
use GuzzleHttp\Psr7\Response;
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\Attributes\{
    After,
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

#[CoversClass(Actor::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(Payload::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(Actors::class)]
#[UsesClass(AuxData::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Peers::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(Redirect::class)]
#[UsesClass(ActorRecord::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(Peer::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(Params::class)]
#[UsesClass(SigningKeys::class)]
class ActorTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws DependencyException
     */
    #[After]
    public function commitDanglingTransaction(): void
    {
        if ($this->config->getDb()->inTransaction()) {
            $this->config->getDb()->commit();
        }
    }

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
        $this->assertNotInTransaction();

        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId));
        $request = $request->withAttribute('actor_id', $actorId);

        $reflector = new ReflectionClass(Actor::class);
        $actorHandler = $reflector->newInstanceWithoutConstructor();
        $actorHandler->injectConfig($config);
        $actorHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($actorHandler);
        }
        $before = $actorHandler->handle($request);
        $this->assertSame(200, $before->getStatusCode());
        $initial = json_decode($before->getBody()->getContents(), true);
        $this->assertSame(0, $initial['count-aux']);
        $this->assertSame(1, $initial['count-keys']);
        $cache = new AppCache($config, 'api:actor');
        $key = $cache->deriveKey($merkleState->getLatestRoot() . ':' . $canonical);
        $this->assertTrue($cache->has($key));

        // Add aux data
        $latestRoot = $merkleState->getLatestRoot();
        $addAux = new AddAuxData($canonical, 'test', 'test');
        $akm = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('aux-type', SymmetricKey::generate())
            ->addKey('aux-data', SymmetricKey::generate());
        $encryptedMsg = $addAux->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $protocol->addAuxData($encryptedForServer, $canonical);
        $this->assertNotInTransaction();

        $response = $actorHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/info', $body['!pkd-context']);
        $this->assertSame($canonical, $body['actor-id']);
        $this->assertSame(1, $body['count-aux']);
        $this->assertSame(1, $body['count-keys']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testEmptyActorIdRedirects(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(Actor::class);
        $actorHandler = $reflector->newInstanceWithoutConstructor();
        $actorHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($actorHandler);
        }

        $request = $this->makeGetRequest('/api/actor/')
            ->withAttribute('actor_id', '');
        $response = $actorHandler->handle($request);

        // 300 <= Status code < 400
        $this->assertGreaterThanOrEqual(300, $response->getStatusCode());
        $this->assertLessThan(400, $response->getStatusCode());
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

        $reflector = new ReflectionClass(Actor::class);
        $actorHandler = $reflector->newInstanceWithoutConstructor();
        $actorHandler->injectConfig($config);
        $actorHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($actorHandler);
        }

        $request = $this->makeGetRequest('/api/actor/' . urlencode($nonExistentActor))
            ->withAttribute('actor_id', $nonExistentActor);
        $response = $actorHandler->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertStringContainsString('not found', strtolower($body['message']));
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testWebFingerErrorReturnsError(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        // Mock WebFinger to return an error
        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(500, [], 'Internal Server Error')
        ]));

        $reflector = new ReflectionClass(Actor::class);
        $actorHandler = $reflector->newInstanceWithoutConstructor();
        $actorHandler->injectConfig($config);
        $actorHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($actorHandler);
        }

        $request = $this->makeGetRequest('/api/actor/test@example.com')
            ->withAttribute('actor_id', 'test@example.com');
        $response = $actorHandler->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertStringStartsWith('A WebFinger error occurred: ', $body['message']);
        $this->assertStringContainsString('Internal Server Error', $body['message']);
        $this->assertNotInTransaction();
    }
}
