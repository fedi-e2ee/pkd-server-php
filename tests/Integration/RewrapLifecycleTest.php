<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Revocation,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Protocol\{
    Actions\AddKey,
    Handler,
    HPKEAdapter
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Math,
    Meta\Params,
    Protocol,
    Scheduled\Witness,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait,
    Traits\ConfigTrait
};
use FediE2EE\PKDServer\Dependency\{
    InjectConfigStrategy,
    SigningKeys,
    WrappedEncryptedRow
};
use FediE2EE\PKDServer\Protocol\{
    KeyWrapping,
    Payload,
    ReplayState,
    RewrapConfig
};
use FediE2EE\PKDServer\RequestHandlers\Api\{
    History,
    HistorySince,
    HistoryView,
    ListKeys
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    AuxData,
    MerkleState,
    Peers,
    PublicKeys,
    ReplicaActors,
    ReplicaAuxData,
    ReplicaHistory,
    ReplicaPublicKeys
};
use FediE2EE\PKDServer\Tables\Records\{
    Actor as ActorRecord,
    ActorKey,
    MerkleLeaf,
    Peer as PeerRecord,
    ReplicaLeaf
};
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(HistorySince::class)]
#[CoversClass(HistoryView::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(ActorRecord::class)]
#[UsesClass(Actors::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(AuxData::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(Params::class)]
#[UsesClass(Payload::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Peers::class)]
#[UsesClass(PeerRecord::class)]
#[UsesClass(ReplicaActors::class)]
#[UsesClass(ReplicaAuxData::class)]
#[UsesClass(ReplicaHistory::class)]
#[UsesClass(ReplicaPublicKeys::class)]
#[UsesClass(ReplicaLeaf::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(Math::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(History::class)]
#[UsesClass(InjectConfigStrategy::class)]
#[UsesClass(ListKeys::class)]
#[UsesClass(ReplayState::class)]
#[UsesClass(SigningKeys::class)]
class RewrapLifecycleTest extends TestCase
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

    /**
     * @throws Throwable
     */
    public function testRewrapLifecycle(): void
    {
        $this->assertNotInTransaction();
        $config = $this->getConfig();
        $db = $config->getDb();

        // 1. Set up the server as its own peer
        /** @var Peers $peersTable */
        $peersTable = $this->table('Peers');
        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $rewrapConfig = RewrapConfig::from($serverHpke->cs, $serverHpke->encapsKey);

        $peer = $peersTable->create(
            $config->getSigningKeys()->publicKey,
            $config->getParams()->hostname,
            false, // cosign
            true,  // replicate
            $rewrapConfig
        );
        $peerUniqueId = $peer->uniqueId;

        // 2. Add a new record
        [, $canonical] = $this->makeDummyActor();
        $keypair = SecretKey::generate();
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
        $latestRootBefore = Table::FIRST_MESSAGE_ROOT;

        $handler = new Handler();
        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRootBefore);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRootBefore);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );

        $this->assertNotInTransaction();
        $protocol->addKey($encryptedForServer, $canonical);
        $latestRootAfter = $merkleState->getLatestRoot();
        $this->assertNotEquals($latestRootBefore, $latestRootAfter);

        // 3. Verify re-wrapped keys in DB
        $rewrappedKeys = $db->run(
            "SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?",
            $peer->getPrimaryKey()
        );
        $this->assertGreaterThanOrEqual(
            2,
            count($rewrappedKeys),
            'Should have 2 re-wrapped keys (actor and public-key)'
        );

        // 4. Verify history/since
        $latestRootBefore = $config->getParams()->getEmptyTreeRoot();
        $requestSince = $this->makeGetRequest('/api/history/since/' . rawurlencode($latestRootBefore));
        $responseSince = $this->dispatchRequest($requestSince);
        $this->assertEquals(200, $responseSince->getStatusCode());
        $bodySince = json_decode($responseSince->getBody()->getContents(), true);

        $this->assertArrayHasKey('records', $bodySince);
        $found = false;
        foreach ($bodySince['records'] as $record) {
            if ($record['merkle-root'] === $latestRootAfter) {
                $this->assertArrayHasKey('rewrapped-keys', $record);
                $this->assertArrayHasKey($peerUniqueId, $record['rewrapped-keys']);
                $this->assertArrayHasKey('actor', $record['rewrapped-keys'][$peerUniqueId]);
                $this->assertArrayHasKey('public-key', $record['rewrapped-keys'][$peerUniqueId]);
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'Record not found in history/since');

        // 5. Verify history/view
        $requestView = $this->makeGetRequest('/api/history/view/' . rawurlencode($latestRootAfter));
        $responseView = $this->dispatchRequest($requestView);
        $keys = $this->dispatchRequest($this->makeGetRequest('/api/actor/' . rawurlencode($canonical) . '/keys'));
        $this->assertSame(200, $keys->getStatusCode());
        $this->assertSame($canonical, json_decode((string) $keys->getBody(), true)['actor-id']);
        $this->assertEquals(200, $responseView->getStatusCode());
        $bodyView = json_decode($responseView->getBody()->getContents(), true);

        $this->assertArrayHasKey('rewrapped-keys', $bodyView);
        $this->assertArrayHasKey($peerUniqueId, $bodyView['rewrapped-keys']);
        $this->assertArrayHasKey('actor', $bodyView['rewrapped-keys'][$peerUniqueId]);
        $this->assertArrayHasKey('public-key', $bodyView['rewrapped-keys'][$peerUniqueId]);

        // 6. Verify we can decrypt the re-wrapped keys
        $actorRewrapped = $bodyView['rewrapped-keys'][$peerUniqueId]['actor'];
        $adapter = new HPKEAdapter($serverHpke->cs);
        $decryptedActorKey = $adapter->open($serverHpke->decapsKey, $serverHpke->encapsKey, $actorRewrapped);
        $this->assertEquals($akm->getKey('actor')->getBytes(), $decryptedActorKey);

        // 7. Run Witness task
        $this->assertNotInTransaction();

        $head = $this->instantiateHandler(History::class, $config)
            ->handle($this->makeGetRequest('/api/history'));
        $fetchPage = function ($request, array $options) use ($protocol, $keypair) {
            $this->assertNotInTransaction();
            $this->assertGreaterThan(0, $options['timeout']);
            $this->assertGreaterThan(0, $options['connect_timeout']);
            // Advance the source after the advertised head and before the witness gets its page.
            $protocol->revokeKeyThirdParty(json_encode([
                'action' => 'RevokeKeyThirdParty',
                'revocation-token' => (new Revocation())->revokeThirdParty($keypair),
            ], JSON_THROW_ON_ERROR));
            return $this->dispatchRequest($this->makeGetRequest($request->getUri()->getPath()));
        };
        $witness = new Witness($config, $this->getMockClient([$head, $fetchPage]));
        $witness->run();
        $this->assertSame(2, $merkleState->tree()->getSize());

        $replicatedLeaves = $db->run(
            "SELECT * FROM pkd_replica_history WHERE peer = ?",
            $peer->getPrimaryKey()
        );
        $this->assertCount(1, $replicatedLeaves, 'Should have 1 replicated leaf');
        $this->assertEquals($latestRootAfter, $replicatedLeaves[0]['root']);
    }
}
