<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Protocol\Handler,
    Revocation,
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
    Math,
    Meta\Params,
    Protocol,
    Protocol\KeyWrapping,
    Protocol\Payload,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait,
    Traits\ConfigTrait
};
use FediE2EE\PKDServer\Dependency\{
    HPKE,
    SigningKeys,
    WrappedEncryptedRow
};
use FediE2EE\PKDServer\RequestHandlers\Api\{
    Actor,
    Extensions,
    GetAuxData,
    GetKey,
    History,
    HistorySince,
    HistoryView,
    ListAuxData,
    ListKeys,
    Revoke,
    ServerPublicKey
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
    MerkleLeaf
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
#[CoversClass(Extensions::class)]
#[CoversClass(GetAuxData::class)]
#[CoversClass(GetKey::class)]
#[CoversClass(History::class)]
#[CoversClass(HistorySince::class)]
#[CoversClass(HistoryView::class)]
#[CoversClass(ListAuxData::class)]
#[CoversClass(ListKeys::class)]
#[CoversClass(Revoke::class)]
#[CoversClass(ServerPublicKey::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(ActorRecord::class)]
#[UsesClass(Actors::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(AuxData::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(Params::class)]
#[UsesClass(Payload::class)]
#[UsesClass(Peers::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Math::class)]
#[UsesClass(HPKE::class)]
#[UsesClass(SigningKeys::class)]
class ApiTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws Throwable
     */
    public function setUp(): void
    {
        $this->config = $this->getConfig();
        $this->assertNotInTransaction();
        $this->truncateTables();
    }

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
    public function testActorInfo(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor('example.com');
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
        $akm = new AttributeKeyMap()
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
        $this->clearOldTransaction($config);

        // Add aux data
        $addAux = new AddAuxData($canonical, 'test', 'test');
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('aux-data', SymmetricKey::generate());
        $latestRoot = $merkleState->getLatestRoot();
        $encryptedMsg = $addAux->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $protocol->addAuxData($encryptedForServer, $canonical);
        $this->clearOldTransaction($config);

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
    public function testActorKeys(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor('example.com');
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
        $akm = new AttributeKeyMap()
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

        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/keys');
        $request = $request->withAttribute('actor_id', $actorId);

        $reflector = new ReflectionClass(ListKeys::class);
        $listKeysHandler = $reflector->newInstanceWithoutConstructor();
        $listKeysHandler->injectConfig($config);
        $listKeysHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($listKeysHandler);
        }

        $this->assertNotInTransaction();
        $response = $listKeysHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/get-keys', $body['!pkd-context']);
        $this->assertSame($canonical, $body['actor-id']);
        $this->assertCount(1, $body['public-keys']);
        $this->assertSame(Payload::wireKey($keypair->getPublicKey()), $body['public-keys'][0]['public-key']);
        $keyId = $body['public-keys'][0]['key-id'];

        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/key/' . $keyId);
        $request = $request->withAttribute('actor_id', $actorId);
        $request = $request->withAttribute('key_id', $keyId);

        $reflector = new ReflectionClass(GetKey::class);
        $getKeyHandler = $reflector->newInstanceWithoutConstructor();
        $getKeyHandler->injectConfig($config);
        $getKeyHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($getKeyHandler);
        }

        $this->assertNotInTransaction();
        $response = $getKeyHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/key-info', $body['!pkd-context']);
        $this->assertSame($canonical, $body['actor-id']);
        $this->assertSame(Payload::wireKey($keypair->getPublicKey()), $body['public-key']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testActorAuxiliary(): void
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
        $akm = new AttributeKeyMap()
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

        // Add aux data
        $auxId = 'owjIAXLU6qOzNs3BfnF-Domk4isHEqM5eZs6J5KAtjg';
        $addAux = new AddAuxData($canonical, 'test', 'test-data', $auxId);
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('aux-data', SymmetricKey::generate());
        $latestRoot = $merkleState->getLatestRoot();
        $encryptedMsg = $addAux->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $protocol->addAuxData($encryptedForServer, $canonical);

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

        $this->assertNotInTransaction();
        $response = $listAuxDataHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/aux-info', $body['!pkd-context']);
        $this->assertSame($canonical, $body['actor-id']);
        $this->assertCount(1, $body['auxiliary']);
        $this->assertSame('test', $body['auxiliary'][0]['aux-type']);
        $this->assertSame($auxId, $body['auxiliary'][0]['aux-id']);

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

        $this->assertNotInTransaction();
        $response = $getAuxDataHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/get-aux', $body['!pkd-context']);
        $this->assertSame($canonical, $body['actor-id']);
        $this->assertSame('test', $body['aux-type']);
        $this->assertSame('test-data', $body['aux-data']);
        $this->assertSame($auxId, $body['aux-id']);

        $legacy = 'umemqals2tvkhmzwzxax44l6b2e2jyrla4jkgolztm5cpeuawy4a';
        $request = $request->withAttribute('aux_data_id', $legacy);
        $response = $getAuxDataHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame($legacy, $body['aux-id']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testHistory(): void
    {
        [$actorId, $canonical] = $this->makeDummyActor();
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
        $akm = new AttributeKeyMap()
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
        $newRoot = $merkleState->getLatestRoot();
        $this->assertNotSame($newRoot, $latestRoot);

        $reflector = new ReflectionClass(History::class);
        $historyHandler = $reflector->newInstanceWithoutConstructor();
        $historyHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($historyHandler);
        }

        $this->assertNotInTransaction();
        $request = $this->makeGetRequest('/api/history');
        $response = $historyHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/history', $body['!pkd-context']);
        $this->assertSame($newRoot, $body['merkle-root']);

        $reflector = new ReflectionClass(HistorySince::class);
        $sinceHandler = $reflector->newInstanceWithoutConstructor();
        $sinceHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($sinceHandler);
        }

        $this->assertNotInTransaction();
        $latestRoot = $latestRoot === Table::FIRST_MESSAGE_ROOT
            ? $config->getParams()->getEmptyTreeRoot()
            : $latestRoot;
        $request = $this->makeGetRequest('/api/history/since/' . urlencode($latestRoot));
        $request = $request->withAttribute('hash', $latestRoot);
        $response = $sinceHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/history/since', $body['!pkd-context']);
        $this->assertCount(1, $body['records']);
        $this->assertSame($newRoot, $body['records'][0]['merkle-root']);

        $reflector = new ReflectionClass(HistoryView::class);
        $viewHandler = $reflector->newInstanceWithoutConstructor();
        $viewHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($viewHandler);
        }

        $this->assertNotInTransaction();
        $request = $this->makeGetRequest('/api/history/view/' . urlencode($newRoot));
        $request = $request->withAttribute('hash', $newRoot);
        $response = $viewHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/history/view', $body['!pkd-context']);
        $this->assertSame($newRoot, $body['merkle-root']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testMetaEndpoints(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $reflector = new ReflectionClass(Extensions::class);
        $extensionsHandler = $reflector->newInstanceWithoutConstructor();
        $extensionsHandler->injectConfig($config);

        $this->assertNotInTransaction();
        $request = $this->makeGetRequest('/api/extensions');
        $response = $extensionsHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/extensions', $body['!pkd-context']);
        $this->assertIsArray($body['extensions']);

        $reflector = new ReflectionClass(ServerPublicKey::class);
        $spkHandler = $reflector->newInstanceWithoutConstructor();
        $spkHandler->injectConfig($config);

        $this->assertNotInTransaction();
        $request = $this->makeGetRequest('/api/server-public-key');
        $response = $spkHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/server-public-key', $body['!pkd-context']);
        $this->assertNotEmpty($body['hpke-public-key']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    public function testRevoke(): void
    {
        [, $canonical] = $this->makeDummyActor();
        $pks = $this->table('PublicKeys');
        if (!($pks instanceof PublicKeys)) {
            $this->fail('table() did not return an instance of PublicKeys');
        }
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
        $akm = new AttributeKeyMap()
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
        $revokeJson = json_encode([
            '!pkd-context' => 'fedi-e2ee:v1/api/revoke',
            'current-time' => (string) time(),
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
        $this->assertNotInTransaction();
        $response = $revokeHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertEmpty($pks->getPublicKeysFor($canonical));
        $this->assertNotInTransaction();
    }
}
