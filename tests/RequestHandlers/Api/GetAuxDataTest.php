<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Protocol\Handler,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Protocol\Actions\{
    AddAuxData,
    AddKey
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Dependency\SigningKeys,
    Dependency\WrappedEncryptedRow,
    Math,
    Meta\Params,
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
    GetAuxData,
    ListAuxData
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    AuxData,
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
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

#[CoversClass(GetAuxData::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Peers::class)]
#[UsesClass(Payload::class)]
#[UsesClass(ListAuxData::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(Actors::class)]
#[UsesClass(AuxData::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(Actor::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(Peer::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(Redirect::class)]
#[UsesClass(Params::class)]
#[UsesClass(SigningKeys::class)]
class GetAuxDataTest extends TestCase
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
        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/json'], '{"subject":"' . $canonical . '"}'),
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
        $this->ensureMerkleStateUnlocked();

        // Add aux data
        $latestRoot = $merkleState->getLatestRoot();
        $addAux = new AddAuxData($canonical, 'test', 'test-data');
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

        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/auxiliary');
        $request = $request->withAttribute('actor_id', $actorId);
        $reflector = new ReflectionClass(ListAuxData::class);
        $listAuxDataHandler = $reflector->newInstanceWithoutConstructor();
        $listAuxDataHandler->injectConfig($config);
        $listAuxDataHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($listAuxDataHandler);
        }
        $response = $listAuxDataHandler->handle($request);
        $body = json_decode($response->getBody()->getContents(), true);
        $auxId = $body['auxiliary'][0]['aux-id'];

        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/auxiliary/' . $auxId);
        $request = $request->withAttribute('actor_id', $actorId);
        $request = $request->withAttribute('aux_data_id', $auxId);

        $reflector = new ReflectionClass(GetAuxData::class);
        $getAuxDataHandler = $reflector->newInstanceWithoutConstructor();
        $getAuxDataHandler->injectConfig($config);
        $getAuxDataHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($getAuxDataHandler);
        }

        $response = $getAuxDataHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/get-aux', $body['!pkd-context']);
        $this->assertSame($canonical, $body['actor-id']);
        $this->assertSame('test', $body['aux-type']);
        $this->assertSame('test-data', $body['aux-data']);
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

        $reflector = new ReflectionClass(GetAuxData::class);
        $handler = $reflector->newInstanceWithoutConstructor();
        $handler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($handler);
        }

        $request = $this->makeGetRequest('/api/actor//auxiliary/some-aux-id')
            ->withAttribute('actor_id', '')
            ->withAttribute('aux_data_id', 'some-aux-id');
        $response = $handler->handle($request);

        $this->assertGreaterThanOrEqual(300, $response->getStatusCode());
        $this->assertLessThan(400, $response->getStatusCode());
        $location = $response->getHeader('Location');
        $this->assertCount(1, $location);
        $this->assertSame('/api', $location[0]);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testEmptyAuxDataIdRedirects(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor('example.com');
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $webFinger = $this->createWebFingerMock($config, $canonical, 1);

        $handler = $this->instantiateHandler(GetAuxData::class, $config, $webFinger);

        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/auxiliary/')
            ->withAttribute('actor_id', $actorId)
            ->withAttribute('aux_data_id', '');
        $response = $handler->handle($request);

        $this->assertGreaterThanOrEqual(300, $response->getStatusCode());
        $this->assertLessThan(400, $response->getStatusCode());
        $location = $response->getHeader('Location');
        $this->assertCount(1, $location);
        $this->assertSame('/api/actors/' . urlencode($canonical) . '/auxiliary', $location[0]);
        $this->assertNotInTransaction();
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

        $reflector = new ReflectionClass(GetAuxData::class);
        $handler = $reflector->newInstanceWithoutConstructor();
        $handler->injectConfig($config);
        $handler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($handler);
        }

        $request = $this->makeGetRequest('/api/actor/test@example.com/auxiliary/some-aux')
            ->withAttribute('actor_id', 'test@example.com')
            ->withAttribute('aux_data_id', 'some-aux');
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

        $reflector = new ReflectionClass(GetAuxData::class);
        $handler = $reflector->newInstanceWithoutConstructor();
        $handler->injectConfig($config);
        $handler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($handler);
        }

        $request = $this->makeGetRequest('/api/actor/' . urlencode($nonExistentActor) . '/auxiliary/some-aux')
            ->withAttribute('actor_id', $nonExistentActor)
            ->withAttribute('aux_data_id', 'some-aux');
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
    public function testAuxDataNotFoundReturns404(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor('example.com');
        $keypair = SecretKey::generate();
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $protocol = new Protocol($config);
        $webFinger = $this->createWebFingerMock($config, $canonical, 2);
        $protocol->setWebFinger($webFinger);

        // Add a key to ensure actor exists
        $this->addKeyForActor($canonical, $keypair, $protocol, $config);

        $handler = $this->instantiateHandler(GetAuxData::class, $config, $webFinger);

        // Request with a non-existent aux data ID
        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/auxiliary/nonexistent-aux')
            ->withAttribute('actor_id', $actorId)
            ->withAttribute('aux_data_id', 'nonexistent-aux');
        $response = $handler->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertStringContainsString('not found', strtolower($body['message']));
        $this->assertNotInTransaction();
    }
}
