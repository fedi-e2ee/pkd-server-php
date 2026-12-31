<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use Exception;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Protocol\Actions\AddKey,
    Protocol\Handler,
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
    Protocol,
    RequestHandlers\Api\History,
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
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\Attributes\{
    AllowMockObjectsWithoutExpectations,
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

#[CoversClass(History::class)]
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
#[UsesClass(Params::class)]
#[UsesClass(SigningKeys::class)]
class HistoryTest extends TestCase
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
        $newRoot = $merkleState->getLatestRoot();

        $reflector = new ReflectionClass(History::class);
        $historyHandler = $reflector->newInstanceWithoutConstructor();
        $historyHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($historyHandler);
        }

        $request = $this->makeGetRequest('/api/history');
        $response = $historyHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/history', $body['!pkd-context']);
        // Verify current-time is a string (kills CastString mutation)
        $this->assertArrayHasKey('current-time', $body);
        $this->assertIsString($body['current-time']);
        $this->assertArrayHasKey('created', $body);
        $this->assertSame($newRoot, $body['merkle-root']);
        $this->assertNotInTransaction();
    }

    /**
     * @throws Exception
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testHandleNullLeaf(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $latestRoot = 'pkd-mr-v1:dummy-root';

        // Create a mock for MerkleState
        $merkleStateMock = $this->createMock(MerkleState::class);
        $merkleStateMock->method('getLatestRoot')->willReturn($latestRoot);
        $merkleStateMock->method('getLeafByRoot')->willReturn(null);

        // Instantiate the handler
        $reflector = new ReflectionClass(History::class);
        $historyHandler = $reflector->newInstanceWithoutConstructor();

        // Inject config
        $historyHandler->injectConfig($config);

        // Replace the real MerkleState with our mock
        $merkleStateProp = $reflector->getProperty('merkleState');
        $merkleStateProp->setValue($historyHandler, $merkleStateMock);

        // Dispatch the request
        $request = $this->makeGetRequest('/api/history');
        $response = $historyHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/history', $body['!pkd-context']);
        // Verify current-time is a string
        $this->assertArrayHasKey('current-time', $body);
        $this->assertIsString($body['current-time']);
        $this->assertSame($latestRoot, $body['merkle-root']);
        $this->assertSame('0', $body['created']);
        $this->assertSame([], $body['witnesses']);
        $this->assertSame('0', $body['tree-size']);
        $this->assertNotInTransaction();
    }
}
