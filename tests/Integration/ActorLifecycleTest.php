<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use DateTimeImmutable;
use DateTimeInterface;
use FediE2EE\PKD\Crypto\{
    ActivityPub\WebFinger as PKDCryptoWebFinger,
    AttributeEncryption\AttributeKeyMap,
    Merkle\IncrementalTree,
    Exceptions\InputException,
    Protocol\Handler,
    Protocol\HPKEAdapter,
    Revocation,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Protocol\Actions\{
    AddAuxData,
    AddKey,
    Checkpoint,
    Fireproof,
    MoveIdentity,
    RevokeAuxData,
    RevokeKey,
    UndoFireproof
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Dependency\SigningKeys,
    Dependency\WrappedEncryptedRow,
    Exceptions\ProtocolException,
    Math,
    Meta\Params,
    Protocol,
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
    Actor,
    Info,
    ListKeys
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
    Peer as PeerRecord
};
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Response;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

#[CoversClass(ListKeys::class)]
#[CoversClass(Protocol::class)]
#[CoversClass(WebFinger::class)]
#[UsesClass(Actor::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(ActorRecord::class)]
#[UsesClass(Actors::class)]
#[UsesClass(AuxData::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(Params::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(Payload::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Math::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Peers::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(PeerRecord::class)]
#[UsesClass(Info::class)]
#[UsesClass(SigningKeys::class)]
class ActorLifecycleTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws Throwable
     */
    public function setUp(): void
    {
        $this->config = $this->getConfig();
        $this->truncateTables();
    }

    /**
     * @throws Throwable
     */
    public function tearDown(): void
    {
        Handler::setWebFinger(new PKDCryptoWebFinger($this->getMockClient()));
    }

    /**
     * @throws Throwable
     */
    public function testOtherActionsWithPeerRewrapping(): void
    {
        $config = $this->getConfig();
        $db = $config->getDb();
        $this->truncateTables();

        // 1. Setup peer
        $peerKey = SecretKey::generate();
        $rewrapConfig = [
            'cs' => $config->getHPKE()->cs->getSuiteName(),
            'ek' => Base64UrlSafe::encodeUnpadded($config->getHPKE()->encapsKey->bytes)
        ];

        $db->insert('pkd_peers', [
            'uniqueid' => 'replica-1',
            'hostname' => 'replica1.example.org',
            'publickey' => $peerKey->getPublicKey()->toString(),
            'replicate' => 1,
            'cosign' => 1,
            'rewrap' => json_encode($rewrapConfig),
            'incrementaltreestate' => Base64UrlSafe::encodeUnpadded(
                (new IncrementalTree([], $config->getParams()->hashAlgo))->toJson()
            ),
            'latestroot' => '',
            'created' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'modified' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ]);
        $peerId = (int) $db->lastInsertId();

        // 2. Setup actor and add key
        $canonical = 'https://example.net/users/alice';
        $canonical2 = 'https://example.org/users/bob';
        $keypair = SecretKey::generate();

        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);

        try {
            $wf = new WebFinger($config);
        } catch (ServerException $ex) {
            $this->markTestSkipped($ex->getMessage());
        }
        $wf->setCanonicalForTesting($canonical, $canonical);
        $wf->setCanonicalForTesting($canonical2, $canonical2);

        // Mock for pkd-crypto side
        Handler::setWebFinger(new class($canonical, $canonical2, $this->getMockClient()) extends PKDCryptoWebFinger {
            public function __construct(private string $c1, private string $c2, Client $client)
            {
                parent::__construct($client);
            }

            public function canonicalize(string $actorUsernameOrUrl): string
            {
                if (str_contains($actorUsernameOrUrl, 'alice')) {
                    return $this->c1;
                }
                if (str_contains($actorUsernameOrUrl, 'bob')) {
                    return $this->c2;
                }
                return $actorUsernameOrUrl;
            }
        });

        $this->table('PublicKeys')->setWebFinger($wf);
        $this->table('AuxData')->setWebFinger($wf);
        $protocol->setWebFinger($wf);

        $this->addKeyForActor($canonical, $keypair, $protocol, $config);

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 3. MoveIdentity
        $db->safeQuery("DELETE FROM pkd_merkle_leaf_rewrapped_keys");
        $latestRoot = $this->recentRoot($merkleState);
        // Ensure they are exactly what we expect
        $oldActor = $canonical;
        $newActor = $canonical2;
        $moveIdentity = new MoveIdentity($oldActor, $newActor);
        $akm = new AttributeKeyMap();
        $akm->addKey('old-actor', SymmetricKey::generate());
        $akm->addKey('new-actor', SymmetricKey::generate());
        $bundle = $handler->handle($moveIdentity->encrypt($akm, $latestRoot), $keypair, $akm, $latestRoot);
        $encrypted = $handler->hpkeEncrypt($bundle, $encapsKey, $serverHpke->cs);
        $protocol->moveIdentity($encrypted, $newActor);
        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertNotEmpty($rewrapped, 'Rewrapped keys should have been stored for the peer after moveIdentity');

        // 4. Fireproof (required before UndoFireproof)
        $db->safeQuery("DELETE FROM pkd_merkle_leaf_rewrapped_keys");
        $latestRoot = $this->recentRoot($merkleState);
        $fireproof = new Fireproof($canonical2);
        $akm = new AttributeKeyMap();
        $akm->addKey('actor', SymmetricKey::generate());
        $bundle = $handler->handle($fireproof->encrypt($akm, $latestRoot), $keypair, $akm, $latestRoot);
        $encrypted = $handler->hpkeEncrypt($bundle, $encapsKey, $serverHpke->cs);
        $protocol->fireproof($encrypted, $canonical2);
        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertNotEmpty($rewrapped, 'Rewrapped keys should have been stored for the peer after fireproof');

        // 5. UndoFireproof
        $db->safeQuery("DELETE FROM pkd_merkle_leaf_rewrapped_keys");
        $latestRoot = $this->recentRoot($merkleState);
        $undoFireproof = new UndoFireproof($canonical2);
        $akm = new AttributeKeyMap();
        $akm->addKey('actor', SymmetricKey::generate());
        $bundle = $handler->handle($undoFireproof->encrypt($akm, $latestRoot), $keypair, $akm, $latestRoot);
        $encrypted = $handler->hpkeEncrypt($bundle, $encapsKey, $serverHpke->cs);
        $protocol->undoFireproof($encrypted, $canonical2);
        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertNotEmpty($rewrapped, 'Rewrapped keys should have been stored for the peer after undoFireproof');

        // 6. Checkpoint (Doesn't have symmetric keys, so rewrap won't happen)
        $latestRoot = $this->recentRoot($merkleState);
        $emptyRoot = $config->getParams()->getEmptyTreeRoot();
        /** @var Peers $peersTable */
        $peersTable = $this->table('Peers');
        $peersTable->create($keypair->getPublicKey(), 'from.example.org');
        $checkpoint = new Checkpoint(
            'https://from.example.org',
            $emptyRoot,
            $keypair->getPublicKey(),
            $config->getParams()->logUrl,
            $latestRoot
        );
        $akm = new AttributeKeyMap();
        // Checkpoints are not encrypted but still handled by Handler
        $bundle = $handler->handle($checkpoint, $keypair, $akm, $latestRoot);
        $this->mockCheckpointInfo($config, $keypair);
        $protocol->checkpoint($bundle->toString());
    }

    /**
     * @throws Throwable
     */
    public function testAddKeyWithPeerRewrapping(): void
    {
        $config = $this->getConfig();
        $db = $config->getDb();

        // 1. Setup peer
        $peerKey = SecretKey::generate();
        $rewrapConfig = [
            'cs' => $config->getHPKE()->cs->getSuiteName(),
            'ek' => Base64UrlSafe::encodeUnpadded($config->getHPKE()->encapsKey->bytes)
        ];

        $db->insert('pkd_peers', [
            'uniqueid' => 'replica-1',
            'hostname' => 'replica1.example.org',
            'publickey' => $peerKey->getPublicKey()->toString(),
            'replicate' => 1,
            'cosign' => 1,
            'rewrap' => json_encode($rewrapConfig),
            'incrementaltreestate' => Base64UrlSafe::encodeUnpadded(
                (new IncrementalTree([], $config->getParams()->hashAlgo))->toJson()
            ),
            'latestroot' => '',
            'created' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'modified' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ]);
        $peerId = (int) $db->lastInsertId();

        // 2. Setup actor and add key
        [, $canonical] = $this->makeDummyActor('example.net');
        $keypair = SecretKey::generate();

        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);
        $protocol->setWebFinger($this->createWebFingerMock($config, $canonical));

        $this->addKeyForActor($canonical, $keypair, $protocol, $config);

        // 3. Verify rewrapped keys
        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertNotEmpty($rewrapped, 'Rewrapped keys should have been stored for the peer');
    }

    /**
     * @throws Throwable
     */
    public function testRevokeKeyWithPeerRewrapping(): void
    {
        $config = $this->getConfig();
        $db = $config->getDb();
        $this->truncateTables();

        // 1. Setup peer
        $peerKey = SecretKey::generate();
        $rewrapConfig = [
            'cs' => $config->getHPKE()->cs->getSuiteName(),
            'ek' => Base64UrlSafe::encodeUnpadded($config->getHPKE()->encapsKey->bytes)
        ];

        $db->insert('pkd_peers', [
            'uniqueid' => 'replica-1',
            'hostname' => 'replica1.example.org',
            'publickey' => $peerKey->getPublicKey()->toString(),
            'replicate' => 1,
            'cosign' => 1,
            'rewrap' => json_encode($rewrapConfig),
            'incrementaltreestate' => Base64UrlSafe::encodeUnpadded(
                (new IncrementalTree([], $config->getParams()->hashAlgo))->toJson()
            ),
            'latestroot' => '',
            'created' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'modified' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ]);
        $peerId = (int) $db->lastInsertId();

        // 2. Setup actor and add two keys
        [, $canonical] = $this->makeDummyActor('example.net');
        $keypair1 = SecretKey::generate();
        $keypair2 = SecretKey::generate();

        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);
        $protocol->setWebFinger($this->createWebFingerMock($config, $canonical, 4));

        // Add key1 (self-signed)
        $this->addKeyForActor($canonical, $keypair1, $protocol, $config);
        $this->assertNotInTransaction();

        // Add key2 (signed by key1)
        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        $latestRoot = $this->recentRoot($merkleState);
        $addKey2 = new AddKey($canonical, $keypair2->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle2 = $handler->handle($addKey2->encrypt($akm2, $latestRoot), $keypair1, $akm2, $latestRoot);
        $encrypted2 = $handler->hpkeEncrypt($bundle2, $encapsKey, $serverHpke->cs);
        $protocol->addKey($encrypted2, $canonical);
        $this->assertNotInTransaction();

        // Clear rewrapped keys from addKey to check revokeKey's work
        $db->safeQuery("DELETE FROM pkd_merkle_leaf_rewrapped_keys");

        // 3. Revoke key2 (signed by key1)
        $latestRoot = $this->recentRoot($merkleState);
        $revokeKey = new RevokeKey($canonical, $keypair2->getPublicKey());
        $akm = new AttributeKeyMap();
        $akm->addKey('actor', SymmetricKey::generate());
        $akm->addKey('public-key', SymmetricKey::generate());
        $bundle = $handler->handle($revokeKey->encrypt($akm, $latestRoot), $keypair1, $akm, $latestRoot);
        $encrypted = $handler->hpkeEncrypt($bundle, $encapsKey, $serverHpke->cs);
        $protocol->revokeKey($encrypted, $canonical);

        // 4. Verify rewrapped keys
        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertNotEmpty($rewrapped, 'Rewrapped keys should have been stored for the peer after revokeKey');
    }

    /**
     * @throws Throwable
     */
    public function testFireproofWithPeerRewrapping(): void
    {
        $config = $this->getConfig();
        $db = $config->getDb();
        $this->truncateTables();

        // 1. Setup peer
        $peerKey = SecretKey::generate();
        $rewrapConfig = [
            'cs' => $config->getHPKE()->cs->getSuiteName(),
            'ek' => Base64UrlSafe::encodeUnpadded($config->getHPKE()->encapsKey->bytes)
        ];

        $db->insert('pkd_peers', [
            'uniqueid' => 'replica-1',
            'hostname' => 'replica1.example.org',
            'publickey' => $peerKey->getPublicKey()->toString(),
            'replicate' => 1,
            'cosign' => 1,
            'rewrap' => json_encode($rewrapConfig),
            'incrementaltreestate' => Base64UrlSafe::encodeUnpadded(
                (new IncrementalTree([], $config->getParams()->hashAlgo))->toJson()
            ),
            'latestroot' => '',
            'created' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'modified' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ]);
        $peerId = (int) $db->lastInsertId();

        // 2. Setup actor and add key
        [, $canonical] = $this->makeDummyActor('example.net');
        $keypair = SecretKey::generate();

        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);
        $protocol->setWebFinger($this->createWebFingerMock($config, $canonical, 2));

        $this->addKeyForActor($canonical, $keypair, $protocol, $config);

        // Clear rewrapped keys from addKey to check fireproof's work
        $db->safeQuery("DELETE FROM pkd_merkle_leaf_rewrapped_keys");

        // 3. Fireproof
        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);
        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $fireproof = new Fireproof($canonical, new DateTimeImmutable());
        $akm = new AttributeKeyMap();
        $akm->addKey('actor', SymmetricKey::generate());
        $bundle = $handler->handle($fireproof->encrypt($akm, $latestRoot), $keypair, $akm, $latestRoot);

        $invalid = json_decode($bundle->toString());
        $invalid->{'symmetric-keys'}->{'public-key'} = Base64UrlSafe::encodeUnpadded(random_bytes(32));
        $plaintext = json_encode($invalid, JSON_THROW_ON_ERROR);
        $hpke = new HPKEAdapter($serverHpke->cs);
        $encrypted = $hpke->seal($encapsKey, $plaintext);
        try {
            $protocol->fireproof($encrypted, $canonical);
            self::fail('An unrelated public-key attribute key must be rejected');
        } catch (InputException $e) {
            $this->assertSame('Unexpected attribute key for Fireproof', $e->getMessage());
        } catch (ProtocolException $e) {
            $this->assertStringContainsString('Unexpected encryption key', $e->getMessage());
        }
        $this->assertSame($latestRoot, $merkleState->getLatestRoot());

        $protocol->fireproof($handler->hpkeEncrypt($bundle, $encapsKey, $serverHpke->cs), $canonical);

        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertSame(['actor'], array_column($rewrapped, 'pkdattrname'));
    }

    /**
     * @throws Throwable
     */
    public function testAddAuxDataWithPeerRewrapping(): void
    {
        $config = $this->getConfig();
        $db = $config->getDb();
        $this->truncateTables();

        // 1. Setup peer
        $peerKey = SecretKey::generate();
        $rewrapConfig = [
            'cs' => $config->getHPKE()->cs->getSuiteName(),
            'ek' => Base64UrlSafe::encodeUnpadded($config->getHPKE()->encapsKey->bytes)
        ];

        $db->insert('pkd_peers', [
            'uniqueid' => 'replica-1',
            'hostname' => 'replica1.example.org',
            'publickey' => $peerKey->getPublicKey()->toString(),
            'replicate' => 1,
            'cosign' => 1,
            'rewrap' => json_encode($rewrapConfig),
            'incrementaltreestate' => Base64UrlSafe::encodeUnpadded(
                (new IncrementalTree([], $config->getParams()->hashAlgo))->toJson()
            ),
            'latestroot' => '',
            'created' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'modified' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ]);
        $peerId = (int) $db->lastInsertId();

        // 2. Setup actor and add key
        [, $canonical] = $this->makeDummyActor('example.net');
        $keypair = SecretKey::generate();

        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);
        $protocol->setWebFinger($this->createWebFingerMock($config, $canonical, 3));

        $this->addKeyForActor($canonical, $keypair, $protocol, $config);

        // Clear rewrapped keys from addKey
        $db->safeQuery("DELETE FROM pkd_merkle_leaf_rewrapped_keys");

        // 3. Add AuxData
        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);
        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $addAuxData = new AddAuxData($canonical, 'test-v1', 'some data');
        $akm = new AttributeKeyMap();
        $akm->addKey('actor', SymmetricKey::generate());
        $akm->addKey('aux-data', SymmetricKey::generate());
        $bundle = $handler->handle($addAuxData->encrypt($akm, $latestRoot), $keypair, $akm, $latestRoot);
        $encrypted = $handler->hpkeEncrypt($bundle, $encapsKey, $serverHpke->cs);
        $protocol->addAuxData($encrypted, $canonical);

        // 4. Verify rewrapped keys
        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertNotEmpty($rewrapped, 'Rewrapped keys should have been stored for the peer after addAuxData');

        // 5. Revoke AuxData
        $db->safeQuery("DELETE FROM pkd_merkle_leaf_rewrapped_keys");
        $latestRoot2 = $merkleState->getLatestRoot();
        $revokeAuxData = new RevokeAuxData($canonical, 'test-v1', 'some data');
        $akm2 = new AttributeKeyMap();
        $akm2->addKey('actor', SymmetricKey::generate());
        $akm2->addKey('aux-data', SymmetricKey::generate());
        $bundle2 = $handler->handle($revokeAuxData->encrypt($akm2, $latestRoot2), $keypair, $akm2, $latestRoot2);
        $encrypted2 = $handler->hpkeEncrypt($bundle2, $encapsKey, $serverHpke->cs);
        $protocol->revokeAuxData($encrypted2, $canonical);

        // Verify rewrapped keys again
        $rewrapped = $db->run("SELECT * FROM pkd_merkle_leaf_rewrapped_keys WHERE peer = ?", $peerId);
        $this->assertNotEmpty($rewrapped, 'Rewrapped keys should have been stored for the peer after revokeAuxData');
    }

    /**
     * @throws Throwable
     */
    public function testAddAndRevoke(): void
    {
        Handler::setWebFinger(new PKDCryptoWebFinger($this->getMockClient()));
        [$actorId, $canonical] = $this->makeDummyActor('example.net');

        // Generate key pair for alice
        $keypair1 = SecretKey::generate();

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
        $latestRoot1 = Table::FIRST_MESSAGE_ROOT;

        $serverHpke = $config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 1. AddKey (self-signed)
        $addKey1 = new AddKey($canonical, $keypair1->getPublicKey());
        $akm1 = new AttributeKeyMap()
            ->addRandomKey('actor')
            ->addRandomKey('public-key');
        $encryptedMsg1 = $addKey1->encrypt($akm1, $latestRoot1);
        $bundle1 = $handler->handle($encryptedMsg1, $keypair1, $akm1, $latestRoot1);
        $encryptedForServer1 = $handler->hpkeEncrypt(
            $bundle1,
            $encapsKey,
            $serverHpke->cs,
        );
        $this->assertNotInTransaction();
        $protocol->addKey($encryptedForServer1, $canonical);

        // Verify with HTTP request
        $request = $this->makeGetRequest('/api/actor/' . urlencode($actorId) . '/keys');
        $request = $request->withAttribute('actor_id', $actorId);

        $reflector = new ReflectionClass(ListKeys::class);
        $actorHandler = $reflector->newInstanceWithoutConstructor();
        $actorHandler->injectConfig($config);
        $actorHandler->setWebFinger($webFinger);

        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($actorHandler);
        }

        // Test the HTTP response
        $response = $actorHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('public-keys', $body);
        $this->assertCount(1, $body['public-keys']);
        $this->assertSame(
            Payload::wireKey($keypair1->getPublicKey()),
            $body['public-keys'][0]['public-key']
        );

        // 2. RevokeKeyThirdParty (uses revocation token to revoke last key)
        $revocation = new Revocation();
        $token = $revocation->revokeThirdParty($keypair1);

        // RevokeKeyThirdParty uses a minimal bundle: just action + revocation-token
        $revokeJson = json_encode([
            'action' => 'RevokeKeyThirdParty',
            'revocation-token' => $token,
        ]);
        $this->assertNotInTransaction();
        $protocol->revokeKeyThirdParty($revokeJson);
        $this->assertNotInTransaction();

        // Verify with HTTP request
        $response = $actorHandler->handle($request);
        $this->assertNotInTransaction();
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertIsArray($body);
        $this->assertSame([], $body['public-keys']);
        $this->assertSame('2', $body['tree-size']);
        $this->assertNotInTransaction();
    }
}
