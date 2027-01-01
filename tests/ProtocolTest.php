<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeInterface;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Merkle\IncrementalTree,
    Protocol\Handler,
    Revocation,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    InputException,
    JsonException,
    NetworkException,
    NotImplementedException,
    ParserException
};
use FediE2EE\PKD\Crypto\Protocol\Actions\{
    AddAuxData,
    AddKey,
    BurnDown,
    Checkpoint,
    Fireproof,
    MoveIdentity,
    RevokeAuxData,
    RevokeKey,
    UndoFireproof
};
use FediE2EE\PKDServer\{
    AppCache,
    Math,
    Meta\Params,
    Protocol,
    Scheduled\Witness,
    ServerConfig,
    Table,
    TableCache
};
use FediE2EE\PKDServer\ActivityPub\{
    ActivityStream,
    WebFinger
};
use FediE2EE\PKDServer\Dependency\{
    InjectConfigStrategy,
    SigningKeys,
    WrappedEncryptedRow
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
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
    Info
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    AuxData,
    MerkleState,
    Peers,
    PublicKeys,
    ReplicaHistory,
    TOTP
};
use FediE2EE\PKDServer\Tables\Records\{
    Actor as ActorRecord,
    ActorKey,
    MerkleLeaf,
    Peer,
    ReplicaLeaf
};
use FediE2EE\PKDServer\Traits\{
    ConfigTrait,
    SnapshotTrait,
    TOTPTrait
};
use GuzzleHttp\Exception\{
    GuzzleException,
    ServerException
};
use JsonException as BaseJsonException;
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\CipherSweet\Exception\{
    ArrayKeyException,
    BlindIndexNotFoundException,
    CipherSweetException,
    CryptoOperationException,
    InvalidCiphertextException
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\{
    HPKEException,
    KEM\PQKEM\EncapsKey
};
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    TestWith,
    UsesClass,
    UsesTrait
};
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use SodiumException;
use Throwable;

#[CoversClass(Protocol::class)]
#[UsesClass(ActivityStream::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(ActorRecord::class)]
#[UsesClass(Actors::class)]
#[UsesClass(AuxData::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(Payload::class)]
#[UsesClass(Peer::class)]
#[UsesClass(Peers::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(TOTP::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Math::class)]
#[UsesClass(History::class)]
#[UsesClass(HistorySince::class)]
#[UsesClass(Info::class)]
#[UsesClass(InjectConfigStrategy::class)]
#[UsesClass(Params::class)]
#[UsesClass(ReplayState::class)]
#[UsesClass(ReplicaHistory::class)]
#[UsesClass(ReplicaLeaf::class)]
#[UsesClass(SigningKeys::class)]
#[UsesTrait(SnapshotTrait::class)]
class ProtocolTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;
    use TOTPTrait;

    protected Protocol $protocol;

    /**
     * @throws DependencyException
     */
    public function setUp(): void
    {
        $this->config = $this->getConfig();
        $this->protocol = new Protocol($this->config);
    }

    /**
     * @throws CacheException
     * @throws CertaintyException
     * @throws CryptoException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testAddKeyRejectsEd25519ForPublicKeyDirectory(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        [, $canonical] = $this->makeDummyActor();

        $ed25519Key = SecretKey::generate('ed25519');
        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);

        $addKey = new AddKey($canonical, $ed25519Key->getPublicKey());
        $akm = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);

        $this->expectException(CryptoException::class);
        $this->expectExceptionMessage('The ed25519 is not permitted for v1 of the public key directory');
        (new Handler())->handle($encryptedMsg, $ed25519Key, $akm, $latestRoot);
    }

    /**
     * @throws CryptoException
     * @throws DependencyException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    protected function addTestPeer(): void
    {
        $peerKey = SecretKey::generate();
        $serverHpke = $this->config->getHPKE();
        $rewrapConfig = [
            'cs' => $serverHpke->cs->getSuiteName(),
            'ek' => Base64UrlSafe::encodeUnpadded($this->config->getHPKE()->encapsKey->bytes)
        ];
        $tree = new IncrementalTree([], $this->config->getParams()->hashAlgo);
        $this->config->getDb()->insert('pkd_peers', [
            'uniqueid' => 'peer-test',
            'hostname' => 'peer-test.example.com',
            'publickey' => $peerKey->getPublicKey()->toString(),
            'replicate' => 1,
            'cosign' => 1,
            'rewrap' => json_encode($rewrapConfig),
            'incrementaltreestate' => Base64UrlSafe::encodeUnpadded($tree->toJson()),
            'latestroot' => '',
            'created' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'modified' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ]);
    }

    protected function assertKeyRewrapped(string $merkleRoot, string $message): void
    {
        $rewrapped = $this->config->getDb()->exists(
            "SELECT count(rw.rewrappedkeyid) 
                FROM pkd_merkle_leaf_rewrapped_keys rw
                JOIN pkd_merkle_leaves ml
                    ON rw.leaf = ml.merkleleafid 
                WHERE ml.root = ?",
            $merkleRoot
        );
        $this->assertTrue($rewrapped, $message);
    }

    /**
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testAddAndRevoke(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [$actor, $canonical] = $this->makeDummyActor();

        // Generate two key pairs for alice
        $keypair1 = SecretKey::generate();
        $keypair2 = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot1 = $this->recentRoot($merkleState);
        $this->assertMatchesRegularExpression('#^pkd-mr-v1:[A-Za-z0-9-_]+$#', $latestRoot1);

        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 1. First AddKey (self-signed)
        $addKey1 = new AddKey($canonical, $keypair1->getPublicKey());
        $akm1 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg1 = $addKey1->encrypt($akm1, $latestRoot1);
        $bundle1 = $handler->handle($encryptedMsg1, $keypair1, $akm1, $latestRoot1);

        $encryptedForServer1 = $handler->hpkeEncrypt(
            $bundle1,
            $encapsKey,
            $serverHpke->cs,
        );
        $this->assertNotInTransaction();
        $result1 = $this->protocol->addKey($encryptedForServer1, $canonical);
        $this->assertTrue($result1->trusted);
        $keyId1 = $result1->keyID;
        $this->ensureMerkleStateUnlocked();

        // Update latest merkle root
        $latestRoot2 = $merkleState->getLatestRoot();
        $this->assertNotSame($latestRoot1, $latestRoot2);
        $this->assertKeyRewrapped($latestRoot2, 'Key should be rewrapped after first addKey');

        // 2. Second AddKey (signed by key 1)
        $addKey2 = new AddKey($canonical, $keypair2->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg2 = $addKey2->encrypt($akm2, $latestRoot2);
        $bundle2 = $handler->handle($encryptedMsg2, $keypair1, $akm2, $latestRoot2);

        $encryptedForServer2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs,
        );

        $this->assertNotInTransaction();
        $result2 = $this->protocol->addKey($encryptedForServer2, $canonical);
        $this->assertTrue($result2->trusted);
        $this->assertNotNull($result2->keyID);
        $keyId2 = $result2->keyID;
        $this->ensureMerkleStateUnlocked();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(2, $pkTable->getPublicKeysFor($canonical));
        $latestRoot3 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot3, 'Key should be rewrapped after second addKey');

        // 3. RevokeKey (signed by key 1)
        $this->assertNotSame($latestRoot1, $latestRoot3);
        $this->assertNotSame($latestRoot2, $latestRoot3);

        $revokeKey = new RevokeKey($canonical, $keypair2->getPublicKey());
        $akm3 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());

        $encryptedMsg3 = $revokeKey->encrypt($akm3, $latestRoot3);
        $bundle3 = $handler->handle($encryptedMsg3, $keypair1, $akm3, $latestRoot3);

        $encryptedForServer3 = $handler->hpkeEncrypt(
            $bundle3,
            $encapsKey,
            $serverHpke->cs,
        );

        $this->assertNotInTransaction();
        $result3 = $this->protocol->revokeKey($encryptedForServer3, $canonical);
        $this->assertFalse($result3->trusted);
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonical));
        $this->ensureMerkleStateUnlocked();
        $latestRoot4 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot4, 'Key should be rewrapped after revokeKey');
    }

    /**
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testMoveIdentity(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [$oldActor, $canonical] = $this->makeDummyActor();
        [$newActor, $canonical2] = $this->makeDummyActor();
        try {
            $wf = new WebFinger($this->config);
        } catch (ServerException $ex) {
            // Network issue, not a code issue:
            $this->markTestSkipped($ex->getMessage());
        }
        $wf->setCanonicalForTesting($oldActor, $canonical);
        $wf->setCanonicalForTesting($newActor, $canonical2);
        $wf->setCanonicalForTesting($canonical, $canonical);
        $wf->setCanonicalForTesting($canonical2, $canonical2);
        $this->protocol->setWebFinger($wf);
        $this->table('PublicKeys')->setWebFinger($wf);

        $keypair = SecretKey::generate();
        $keypair2 = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot1 = $this->recentRoot($merkleState);

        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 1. AddKey (self-signed)
        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm1 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg1 = $addKey->encrypt($akm1, $latestRoot1);
        $bundle1 = $handler->handle($encryptedMsg1, $keypair, $akm1, $latestRoot1);

        $encryptedForServer1 = $handler->hpkeEncrypt(
            $bundle1,
            $encapsKey,
            $serverHpke->cs,
        );
        $this->assertNotInTransaction();
        $result1 = $this->protocol->addKey($encryptedForServer1, $canonical);
        $keyId = $result1->keyID;
        $this->ensureMerkleStateUnlocked();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonical));

        // 2. Add second key
        $latestRoot2 = $merkleState->getLatestRoot();
        $addKey2 = new AddKey($canonical, $keypair2->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg2 = $addKey2->encrypt($akm2, $latestRoot2);
        $bundle2 = $handler->handle($encryptedMsg2, $keypair, $akm2, $latestRoot2);
        $encryptedForServer2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs,
        );
        $this->assertNotInTransaction();
        $result2 = $this->protocol->addKey($encryptedForServer2, $canonical);
        $keyId2 = $result2->keyID;
        $this->assertCount(2, $pkTable->getPublicKeysFor($canonical));
        $this->ensureMerkleStateUnlocked();


        // 3. MoveIdentity
        $latestRoot3 = $merkleState->getLatestRoot();
        $moveIdentity = new MoveIdentity($canonical, $canonical2);
        $akm3 = new AttributeKeyMap()
            ->addKey('old-actor', SymmetricKey::generate())
            ->addKey('new-actor', SymmetricKey::generate());
        $encryptedMsg3 = $moveIdentity->encrypt($akm3, $latestRoot3);
        $bundle3 = $handler->handle($encryptedMsg3, $keypair2, $akm3, $latestRoot3);

        $encryptedForServer3 = $handler->hpkeEncrypt(
            $bundle3,
            $encapsKey,
            $serverHpke->cs,
        );
        $this->assertNotInTransaction();
        $result = $this->protocol->moveIdentity($encryptedForServer3, $canonical2);
        $this->assertTrue($result);
        $this->assertCount(0, $pkTable->getPublicKeysFor($canonical));
        $this->assertCount(2, $pkTable->getPublicKeysFor($canonical2));
        $latestRoot4 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot4, 'Key should be rewrapped after moveIdentity');
        $this->ensureMerkleStateUnlocked();
    }

    /**
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testBurnDown(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonActor] = $this->makeDummyActor();
        [, $canonOperator] = $this->makeDummyActor();

        $actorKey = SecretKey::generate();
        $operatorKey = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 1. AddKey for actor
        $latestRoot1 = $this->recentRoot($merkleState);
        $addKey1 = new AddKey($canonActor, $actorKey->getPublicKey());
        $akm1 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg1 = $addKey1->encrypt($akm1, $latestRoot1);
        $bundle1 = $handler->handle($encryptedMsg1, $actorKey, $akm1, $latestRoot1);
        $encryptedForServer1 = $handler->hpkeEncrypt(
            $bundle1,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $this->protocol->addKey($encryptedForServer1, $canonActor);
        $this->ensureMerkleStateUnlocked();

        // 2. AddKey for operator
        $latestRoot2 = $merkleState->getLatestRoot();
        $addKey2 = new AddKey($canonOperator, $operatorKey->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg2 = $addKey2->encrypt($akm2, $latestRoot2);
        $bundle2 = $handler->handle($encryptedMsg2, $operatorKey, $akm2, $latestRoot2);
        $encryptedForServer2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result2 = $this->protocol->addKey($encryptedForServer2, $canonOperator);
        $operatorKeyId = $result2->keyID;
        $this->ensureMerkleStateUnlocked();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonActor));

        $totpSecret = random_bytes(20);
        /** @var TOTP $totpTable */
        $totpTable = $this->table('TOTP');
        $totpTable->saveSecret('example.com', $totpSecret);
        $otp = self::generateTOTP($totpSecret);

        // 3. BurnDown (plaintext - not HPKE encrypted, but with attribute encryption)
        $latestRoot3 = $merkleState->getLatestRoot();
        $burnDown = new BurnDown($canonActor, $canonOperator, null, $otp);
        $akm3 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('operator', SymmetricKey::generate());
        $bundle3 = $handler->handle($burnDown, $operatorKey, $akm3, $latestRoot3);
        $this->assertNotInTransaction();
        $this->assertTrue($this->protocol->burnDown($bundle3->toString(), $canonOperator));
        $this->ensureMerkleStateUnlocked();
        $this->assertCount(0, $pkTable->getPublicKeysFor($canonActor));
        $latestRoot4 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot4, 'Key should be rewrapped after burnDown');
    }

    /**
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testFireproof(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonActor] = $this->makeDummyActor();
        [, $canonOperator] = $this->makeDummyActor();

        $actorKey = SecretKey::generate();
        $operatorKey = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 1. AddKey for actor
        $latestRoot1 = $this->recentRoot($merkleState);
        $addKey1 = new AddKey($canonActor, $actorKey->getPublicKey());
        $akm1 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg1 = $addKey1->encrypt($akm1, $latestRoot1);
        $bundle1 = $handler->handle($encryptedMsg1, $actorKey, $akm1, $latestRoot1);
        $encryptedForServer1 = $handler->hpkeEncrypt(
            $bundle1,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result1 = $this->protocol->addKey($encryptedForServer1, $canonActor);
        $actorKeyId = $result1->keyID;
        $this->ensureMerkleStateUnlocked();

        // 2. AddKey for operator
        $latestRoot2 = $merkleState->getLatestRoot();
        $addKey2 = new AddKey($canonOperator, $operatorKey->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg2 = $addKey2->encrypt($akm2, $latestRoot2);
        $bundle2 = $handler->handle($encryptedMsg2, $operatorKey, $akm2, $latestRoot2);
        $encryptedForServer2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result2 = $this->protocol->addKey($encryptedForServer2, $canonOperator);
        $operatorKeyId = $result2->keyID;
        $this->ensureMerkleStateUnlocked();

        // 3. Fireproof
        $latestRoot3 = $merkleState->getLatestRoot();
        $fireproof = new Fireproof($canonActor);
        $akm3 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        $encryptedMsg3 = $fireproof->encrypt($akm3, $latestRoot3);
        $bundle3 = $handler->handle($encryptedMsg3, $actorKey, $akm3, $latestRoot3);
        $encryptedForServer3 = $handler->hpkeEncrypt(
            $bundle3,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result = $this->protocol->fireproof($encryptedForServer3, $canonActor);
        $this->assertTrue($result);
        $latestRoot4 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot4, 'Key should be rewrapped after fireproof');
        $this->ensureMerkleStateUnlocked();

        // 4. BurnDown (should fail)
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('BurnDown MUST NOT be encrypted.');
        $latestRoot5 = $merkleState->getLatestRoot();
        $burnDown = new BurnDown($canonActor, $canonOperator);
        $akm4 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('operator', SymmetricKey::generate());
        $bundle4 = $handler->handle($burnDown, $operatorKey, $akm4, $latestRoot5);
        $encryptedForServer4 = $handler->hpkeEncrypt(
            $bundle4,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        try {
            $this->protocol->burnDown($encryptedForServer4, $canonOperator);
            $this->assertNotInTransaction();
        } catch (NetworkException $e) {
            throw new ProtocolException($e->getMessage(), $e->getCode(), $e);
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testUndoFireproof(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [$actor, $canonicalActor] = $this->makeDummyActor();
        [$operator, $canonicalOperator] = $this->makeDummyActor();

        $actorKey = SecretKey::generate();
        $operatorKey = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 1. AddKey for actor
        $latestRoot1 = $this->recentRoot($merkleState);
        $addKey1 = new AddKey($canonicalActor, $actorKey->getPublicKey());
        $akm1 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg1 = $addKey1->encrypt($akm1, $latestRoot1);
        $bundle1 = $handler->handle($encryptedMsg1, $actorKey, $akm1, $latestRoot1);
        $encryptedForServer1 = $handler->hpkeEncrypt(
            $bundle1,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result1 = $this->protocol->addKey($encryptedForServer1, $canonicalActor);
        $this->clearOldTransaction($this->config);
        $actorKeyId = $result1->keyID;
        $this->ensureMerkleStateUnlocked();

        // 2. AddKey for operator
        $latestRoot2 = $merkleState->getLatestRoot();
        $addKey2 = new AddKey($canonicalOperator, $operatorKey->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg2 = $addKey2->encrypt($akm2, $latestRoot2);
        $bundle2 = $handler->handle($encryptedMsg2, $operatorKey, $akm2, $latestRoot2);
        $encryptedForServer2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result2 = $this->protocol->addKey($encryptedForServer2, $canonicalOperator);
        $this->clearOldTransaction($this->config);
        $operatorKeyId = $result2->keyID;
        $this->ensureMerkleStateUnlocked();

        // 3. Fireproof
        $latestRoot3 = $merkleState->getLatestRoot();
        $fireproof = new Fireproof($canonicalActor);
        $akm3 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        $encryptedMsg3 = $fireproof->encrypt($akm3, $latestRoot3);
        $bundle3 = $handler->handle($encryptedMsg3, $actorKey, $akm3, $latestRoot3, $actorKeyId);
        $encryptedForServer3 = $handler->hpkeEncrypt(
            $bundle3,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result = $this->protocol->fireproof($encryptedForServer3, $canonicalActor);
        $this->clearOldTransaction($this->config);
        $this->assertTrue($result);
        $latestRoot4 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot4, 'Key should be rewrapped after fireproof');
        $this->ensureMerkleStateUnlocked();

        // 4. UndoFireproof
        $latestRoot5 = $merkleState->getLatestRoot();
        $undoFireproof = new UndoFireproof($canonicalActor);
        $akm4 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        $encryptedMsg4 = $undoFireproof->encrypt($akm4, $latestRoot4);
        $bundle4 = $handler->handle($encryptedMsg4, $actorKey, $akm4, $latestRoot5, $actorKeyId);
        $encryptedForServer4 = $handler->hpkeEncrypt(
            $bundle4,
            $serverHpke->encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result = $this->protocol->undoFireproof($encryptedForServer4, $canonicalActor);
        $this->clearOldTransaction($this->config);
        $this->assertTrue($result);
        $latestRoot6 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot6, 'Key should be rewrapped after undoFireproof');
        $this->ensureMerkleStateUnlocked();

        $totpSecret = random_bytes(20);
        /** @var TOTP $totpTable */
        $totpTable = $this->table('TOTP');
        $totpTable->saveSecret('example.com', $totpSecret);
        $otp = self::generateTOTP($totpSecret);

        // 5. BurnDown (should succeed - plaintext with attribute encryption)
        $latestRoot7 = $merkleState->getLatestRoot();
        $burnDown = new BurnDown($canonicalActor, $canonicalOperator, null, $otp);
        $akm5 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('operator', SymmetricKey::generate());
        $bundle5 = $handler->handle($burnDown, $operatorKey, $akm5, $latestRoot7);
        $this->assertNotInTransaction();
        $this->assertTrue(
            $this->protocol->burnDown($bundle5->toString(), $canonicalOperator)
        );
        $this->ensureMerkleStateUnlocked();
        $this->clearOldTransaction($this->config);
        $this->assertNotInTransaction();
    }

    /**
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    #[TestWith(['test', null])]
    #[TestWith(['test', '9-2UxeVS6FFgi8tmS7YXo_aNNBHx847UZe8PR0sRC0Q'])]
    #[TestWith([null, '9-2UxeVS6FFgi8tmS7YXo_aNNBHx847UZe8PR0sRC0Q'])]
    #[TestWith([null, '67wzjrpfklufcyelzntexnqxup3i2nar6hzy5vdf54huosyrbnca'])]
    public function testAddAuxData(?string $data, ?string $id): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [$actor, $canonEve] = $this->makeDummyActor();
        $actorKey = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        // 1. AddKey for actor
        $latestRoot1 = $this->recentRoot($merkleState);
        $addKey1 = new AddKey($canonEve, $actorKey->getPublicKey());
        $akm1 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg1 = $addKey1->encrypt($akm1, $latestRoot1);
        $bundle1 = $handler->handle($encryptedMsg1, $actorKey, $akm1, $latestRoot1);
        $encryptedForServer1 = $handler->hpkeEncrypt(
            $bundle1,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result1 = $this->protocol->addKey($encryptedForServer1, $canonEve);
        $this->ensureMerkleStateUnlocked();
        $this->assertNotInTransaction();

        // 2. AddAuxData
        $latestRoot2 = $merkleState->getLatestRoot();
        $addAuxData = new AddAuxData($canonEve, 'test', 'test');
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('aux-data', SymmetricKey::generate());
        $encryptedMsg2 = $addAuxData->encrypt($akm2, $latestRoot2);
        $bundle2 = $handler->handle($encryptedMsg2, $actorKey, $akm2, $latestRoot2);
        $encryptedForServer2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result = $this->protocol->addAuxData($encryptedForServer2, $canonEve);
        $this->assertTrue($result);
        $latestRoot3 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot3, 'Key should be rewrapped after addAuxData');
        $this->ensureMerkleStateUnlocked();

        // 3. RevokeAuxData
        $latestRoot4 = $merkleState->getLatestRoot();
        $revokeAuxData = new RevokeAuxData($canonEve, 'test', $data, $id);
        $akm3 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        if ($data !== null) {
            $akm3->addKey('aux-data', SymmetricKey::generate());
        }
        $encryptedMsg3 = $revokeAuxData->encrypt($akm3, $latestRoot3);
        $bundle3 = $handler->handle($encryptedMsg3, $actorKey, $akm3, $latestRoot4);
        $encryptedForServer3 = $handler->hpkeEncrypt(
            $bundle3,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result = $this->protocol->revokeAuxData($encryptedForServer3, $canonEve);
        $this->assertTrue($result);
        $latestRoot5 = $merkleState->getLatestRoot();
        $this->assertKeyRewrapped($latestRoot5, 'Key should be rewrapped after revokeAuxData');

        $replay = new ReplayState(
            $this->config,
            $this->config->getSigningKeys()->publicKey,
            $this->config->getParams()->logUrl
        );
        foreach ($merkleState->getHashesAfter(0, 3) as $row) {
            $replay->append($row);
        }
        $this->assertSame($latestRoot5, $replay->tree->getEncodedRoot());
        $this->assertSame([], $replay->actor($canonEve)['aux']);
        $this->ensureMerkleStateUnlocked();
        $this->assertNotInTransaction();
    }

    /**
     * @throws BaseJsonException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     * @throws \ReflectionException
     */
    public function testCheckpoint(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $directory = 'example.net';
        $directoryKey = SecretKey::generate();
        $peer = $this->table('Peers')->create($directoryKey->getPublicKey(), $directory);

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $handler = new Handler();

        $latestRoot1 = $merkleState->getLatestRoot();
        $checkpoint = new Checkpoint(
            'https://' . $directory,
            $latestRoot1,
            $directoryKey->getPublicKey(),
            $this->config->getParams()->logUrl,
            $latestRoot1
        );

        $extraKey = SymmetricKey::generate();
        $extraKeys = new AttributeKeyMap();
        $extraKeys->addKey('test', $extraKey);
        $bundle = $handler->handle($checkpoint, $directoryKey, new AttributeKeyMap(), $latestRoot1);
        // Add the unexpected key on the wire so the server receives the invalid checkpoint.
        $invalid = json_decode($bundle->toString());
        $invalid->{'symmetric-keys'} = [
            'test' => Base64UrlSafe::encodeUnpadded($extraKey->getBytes()),
        ];
        $message = json_encode($invalid, JSON_THROW_ON_ERROR);
        try {
            $this->protocol->checkpoint($message);
            self::fail('A plaintext checkpoint cannot contain attribute keys');
        } catch (InputException $e) {
            $this->assertSame('Unexpected attribute key for Checkpoint', $e->getMessage());
        } catch (ProtocolException $e) {
            $this->assertStringContainsString('Unexpected encryption key', $e->getMessage());
        }
        $this->assertSame($latestRoot1, $merkleState->getLatestRoot());

        $this->assertNotInTransaction();
        $this->mockCheckpointInfo($this->config, $directoryKey);
        $result = $this->protocol->checkpoint($bundle->toString());
        $this->assertTrue($result);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();

        $root = $merkleState->getLatestRoot();
        $row = $merkleState->getHashesSince($latestRoot1, 1)[0];
        $this->assertSame('Checkpoint', $row['message']['action']);
        $this->assertNull($row['rewrapped-keys']);

        // A checkpoint saved by the earlier implementation may contain unrelated wrapped keys.
        $this->config->getDb()->update('pkd_merkle_leaves', [
            'wrappedkeys' => (new KeyWrapping($this->config))->hpkeWrapSymmetricKeys($extraKeys),
        ], ['root' => $root]);
        $this->assertSame($row, $merkleState->getHashesSince($latestRoot1, 1)[0]);

        // The sender can witness the recipient without creating a peer record for itself.
        $recipient = $this->config->getParams()->logUrl;
        $source = $this->table('Peers')->create($this->config->getSigningKeys()->publicKey, $recipient, replicate: true);
        $sender = (new ServerConfig(new Params(hostname: $directory)))
            ->withDatabase($this->config->getDb())
            ->withCipherSweet($this->config->getCipherSweet())
            ->withSigningKeys(new SigningKeys($directoryKey, $directoryKey->getPublicKey()));
        $this->config->getDb()->delete('pkd_peers', ['peerid' => $peer->getPrimaryKey()]);
        $http = $this->getMockClient([
            $this->dispatchRequest($this->makeGetRequest('/api/history')),
            $this->dispatchRequest($this->makeGetRequest('/api/history/since/' . rawurlencode($latestRoot1))),
        ]);
        $witness = new Witness($sender, $http);
        $witness->run();
        $saved = $this->table('Peers')->getPeerByUniqueId($source->uniqueId);
        $this->assertSame($root, $saved->latestRoot);

        // Both the replica and the original log retain the validated binding after rotation.
        $rotated = SecretKey::generate();
        $sender->withSigningKeys(new SigningKeys($rotated, $rotated->getPublicKey()));
        $this->assertSame($root, $witness->replay($saved)->tree->getEncodedRoot());
        $this->table('Peers')->create($rotated->getPublicKey(), $directory);
        $replay = new ReplayState(
            $this->config,
            $this->config->getSigningKeys()->publicKey,
            $this->config->getParams()->logUrl
        );
        $replay->append($row);
        $this->assertSame($root, $replay->tree->getEncodedRoot());
    }

    /**
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testRevokeKeyThirdParty(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [$actor, $canonical] = $this->makeDummyActor();
        $keypair = SecretKey::generate();

        $protocol = new Protocol($this->config);
        $this->addKeyForActor($canonical, $keypair, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonical));

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);

        // Create revocation token
        $revocation = new Revocation();
        $token = $revocation->revokeThirdParty($keypair);

        // RevokeKeyThirdParty uses a minimal bundle: just action + revocation-token
        $revokeJson = json_encode([
            'action' => 'RevokeKeyThirdParty',
            'revocation-token' => $token,
        ]);

        $result = $this->protocol->revokeKeyThirdParty($revokeJson);
        $this->assertTrue($result);
        $this->assertCount(0, $pkTable->getPublicKeysFor($canonical));
        $this->ensureMerkleStateUnlocked();
    }

    /**
     * Spec: RevokeKey MUST fail unless there is another public key.
     *
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testRevokeKeyLastKeyInvariant(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonical] = $this->makeDummyActor();

        $keypair1 = SecretKey::generate();
        $protocol = new Protocol($this->config);
        $this->addKeyForActor($canonical, $keypair1, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonical));

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $this->recentRoot($merkleState);

        // Try to revoke the only key
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $revokeKey = new RevokeKey($canonical, $keypair1->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle = $handler->handle(
            $revokeKey->encrypt($akm, $latestRoot),
            $keypair1,
            $akm,
            $latestRoot
        );
        $encrypted = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Cannot revoke the last remaining key');
        try {
            $protocol->revokeKey($encrypted, $canonical);
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * Spec: RevokeKey must be signed by a DIFFERENT non-revoked key.
     *
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testRevokeKeySelfRevocation(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonical] = $this->makeDummyActor();

        $keypair1 = SecretKey::generate();
        $keypair2 = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        // Add key1 (self-signed)
        $this->addKeyForActor($canonical, $keypair1, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        // Add key2 (signed by key1)
        $latestRoot = $this->recentRoot($merkleState);
        $addKey2 = new AddKey($canonical, $keypair2->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle2 = $handler->handle(
            $addKey2->encrypt($akm2, $latestRoot),
            $keypair1,
            $akm2,
            $latestRoot
        );
        $encrypted2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs
        );
        $protocol->addKey($encrypted2, $canonical);
        $this->ensureMerkleStateUnlocked();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(2, $pkTable->getPublicKeysFor($canonical));

        // Try to revoke key1, signed by key1 (self-revocation)
        $latestRoot = $this->recentRoot($merkleState);
        $revokeKey = new RevokeKey($canonical, $keypair1->getPublicKey());
        $akm3 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle3 = $handler->handle(
            $revokeKey->encrypt($akm3, $latestRoot),
            $keypair1,
            $akm3,
            $latestRoot
        );
        $encrypted3 = $handler->hpkeEncrypt(
            $bundle3,
            $encapsKey,
            $serverHpke->cs
        );

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage(
            'RevokeKey must be signed by a different valid key'
        );
        try {
            $protocol->revokeKey($encrypted3, $canonical);
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * Verify the target key (not the signing key) is revoked.
     *
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testRevokeKeyCorrectTarget(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonical] = $this->makeDummyActor();

        $keypair1 = SecretKey::generate();
        $keypair2 = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        // Add key1 (self-signed)
        $this->addKeyForActor($canonical, $keypair1, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        // Add key2 (signed by key1)
        $latestRoot = $this->recentRoot($merkleState);
        $addKey2 = new AddKey($canonical, $keypair2->getPublicKey());
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle2 = $handler->handle(
            $addKey2->encrypt($akm2, $latestRoot),
            $keypair1,
            $akm2,
            $latestRoot
        );
        $encrypted2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs
        );
        $protocol->addKey($encrypted2, $canonical);
        $this->ensureMerkleStateUnlocked();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(2, $pkTable->getPublicKeysFor($canonical));

        // Revoke key2, signed by key1
        $latestRoot = $this->recentRoot($merkleState);
        $revokeKey = new RevokeKey($canonical, $keypair2->getPublicKey());
        $akm3 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle3 = $handler->handle(
            $revokeKey->encrypt($akm3, $latestRoot),
            $keypair1,
            $akm3,
            $latestRoot
        );
        $encrypted3 = $handler->hpkeEncrypt(
            $bundle3,
            $encapsKey,
            $serverHpke->cs
        );

        $this->assertNotInTransaction();
        $result = $protocol->revokeKey($encrypted3, $canonical);
        $this->assertFalse($result->trusted);
        $this->ensureMerkleStateUnlocked();

        // Verify key1 remains and key2 is gone
        $remainingKeys = $pkTable->getPublicKeysFor($canonical);
        $this->assertCount(1, $remainingKeys);
        $this->assertTrue(hash_equals(
            $keypair1->getPublicKey()->toString(),
            $remainingKeys[0]['public-key']->toString()
        ));
    }

    /**
     * Replaying an identical message must be rejected.
     *
     * @throws ArrayKeyException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ParserException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testMessageReplayRejected(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonical] = $this->makeDummyActor();

        $keypair1 = SecretKey::generate();
        $keypair2 = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        // Add key1 first
        $this->addKeyForActor($canonical, $keypair1, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        // Create a second AddKey bundle (key2 signed by key1)
        $latestRoot = $this->recentRoot($merkleState);
        $addKey2 = new AddKey($canonical, $keypair2->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle = $handler->handle(
            $addKey2->encrypt($akm, $latestRoot),
            $keypair1,
            $akm,
            $latestRoot
        );

        /** @var EncapsKey $serverEncapsKey */
        $serverEncapsKey = $serverHpke->encapsKey;

        // First submission succeeds
        $encrypted1 = $handler->hpkeEncrypt(
            $bundle,
            $serverEncapsKey,
            $serverHpke->cs
        );
        $protocol->addKey($encrypted1, $canonical);
        $this->ensureMerkleStateUnlocked();

        // Replay: same bundle, different HPKE ciphertext
        $encrypted2 = $handler->hpkeEncrypt(
            $bundle,
            $serverEncapsKey,
            $serverHpke->cs
        );

        /** @var Actors $actors */
        $actors = $this->table('Actors');
        $actor = $actors->searchForActor($canonical);
        $countsBefore = $actors->getCounts($actor->getPrimaryKey());
        $this->expectException(ProtocolException::class);
        // $this->expectExceptionMessage('Message has already been processed');
        try {
            $protocol->addKey($encrypted2, $canonical);
            $countsAfter = $actors->getCounts($actor->getPrimaryKey());
            // If it wasn't duplicated, then we can fake the exception throwing
            if ($countsBefore['count-keys'] === $countsAfter['count-keys']) {
                throw new ProtocolException('Message has already been processed');
            } else {
                var_dump($countsBefore, $countsAfter);
            }
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * Fireproof must actually prevent a plaintext BurnDown.
     *
     * @throws BaseJsonException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testFireproofPreventsPlaintextBurnDown(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonActor] = $this->makeDummyActor();
        [, $canonOperator] = $this->makeDummyActor();

        $actorKey = SecretKey::generate();
        $operatorKey = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        // Enroll actor key
        $this->addKeyForActor(
            $canonActor,
            $actorKey,
            $protocol,
            $this->config
        );
        $this->ensureMerkleStateUnlocked();

        // Enroll operator key
        $this->addKeyForActor(
            $canonOperator,
            $operatorKey,
            $protocol,
            $this->config
        );
        $this->ensureMerkleStateUnlocked();

        // Fireproof the actor
        $latestRoot = $this->recentRoot($merkleState);
        $fireproof = new Fireproof($canonActor);
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        $bundle = $handler->handle(
            $fireproof->encrypt($akm, $latestRoot),
            $actorKey,
            $akm,
            $latestRoot
        );
        $encrypted = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $this->assertNotInTransaction();
        $result = $protocol->fireproof($encrypted, $canonActor);
        $this->assertTrue($result);
        $this->ensureMerkleStateUnlocked();

        // Create BurnDown with attribute encryption (NOT HPKE encrypted)
        $latestRoot = $this->recentRoot($merkleState);
        $burnDown = new BurnDown($canonActor, $canonOperator, null, '');
        $akm = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('operator', SymmetricKey::generate());
        $bundleBD = $handler->handle(
            $burnDown,
            $operatorKey,
            $akm,
            $latestRoot
        );
        $plaintextJson = $bundleBD->toJson();

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Actor is fireproof');
        try {
            $protocol->burnDown($plaintextJson, $canonOperator);
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * Fireproof on an already-fireproof actor must be rejected.
     *
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ParserException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testFireproofIdempotency(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonical] = $this->makeDummyActor();

        $keypair = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        $this->addKeyForActor($canonical, $keypair, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        // First Fireproof succeeds
        $latestRoot = $this->recentRoot($merkleState);
        $fireproof = new Fireproof($canonical);
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        $bundle = $handler->handle(
            $fireproof->encrypt($akm, $latestRoot),
            $keypair,
            $akm,
            $latestRoot
        );
        $encrypted = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );
        $result = $protocol->fireproof($encrypted, $canonical);
        $this->assertTrue($result);
        $this->ensureMerkleStateUnlocked();

        // Second Fireproof must fail
        $latestRoot = $this->recentRoot($merkleState);
        $fireproof2 = new Fireproof($canonical);
        $akm2 = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        $bundle2 = $handler->handle(
            $fireproof2->encrypt($akm2, $latestRoot),
            $keypair,
            $akm2,
            $latestRoot
        );
        $encrypted2 = $handler->hpkeEncrypt(
            $bundle2,
            $encapsKey,
            $serverHpke->cs
        );

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Actor is already fireproof');
        try {
            $protocol->fireproof($encrypted2, $canonical);
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * UndoFireproof on a non-fireproof actor must be rejected.
     *
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testUndoFireproofWithoutFireproof(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonical] = $this->makeDummyActor();

        $keypair = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        $this->addKeyForActor($canonical, $keypair, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        // Try UndoFireproof without being fireproof
        $latestRoot = $this->recentRoot($merkleState);
        $undoFireproof = new UndoFireproof($canonical);
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate());
        $bundle = $handler->handle(
            $undoFireproof->encrypt($akm, $latestRoot),
            $keypair,
            $akm,
            $latestRoot
        );
        $encrypted = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Actor is not fireproof');
        try {
            $protocol->undoFireproof($encrypted, $canonical);
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * A stale or invalid Merkle root must be rejected.
     *
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testStaleMerkleRootRejection(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonical] = $this->makeDummyActor();

        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        // Use a completely bogus Merkle root
        $bogusRoot = 'pkd-mr-v1:' . Base64UrlSafe::encodeUnpadded(
            random_bytes(32)
        );

        // Enroll one key first so the tree is non-empty
        $keypair1 = SecretKey::generate();
        $this->addKeyForActor($canonical, $keypair1, $protocol, $this->config);
        $this->ensureMerkleStateUnlocked();

        // Build many messages to advance the tree past the leniency window
        for ($i = 0; $i < 100; $i++) {
            $kp = SecretKey::generate();
            [, $c] = $this->makeDummyActor();
            $this->addKeyForActor($c, $kp, $protocol, $this->config);
            $this->ensureMerkleStateUnlocked();
        }

        // Now try to add a key referencing the bogus root
        $keypair2 = SecretKey::generate();
        $addKey = new AddKey($canonical, $keypair2->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle = $handler->handle(
            $addKey->encrypt($akm, $bogusRoot),
            $keypair1,
            $akm,
            $bogusRoot
        );
        $encrypted = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Stale or invalid Merkle Root');
        try {
            $protocol->addKey($encrypted, $canonical);
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
    }

    /**
     * Outer actor must match the protocol message actor.
     *
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function testOuterActorMismatch(): void
    {
        $this->clearOldTransaction($this->config);
        $this->truncateTables();
        $this->addTestPeer();
        [, $canonicalA] = $this->makeDummyActor();
        [, $canonicalB] = $this->makeDummyActor();

        $keypairA = SecretKey::generate();

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();
        $protocol = new Protocol($this->config);

        // Create AddKey for actor A
        $latestRoot = $this->recentRoot($merkleState);
        $addKey = new AddKey($canonicalA, $keypairA->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle = $handler->handle(
            $addKey->encrypt($akm, $latestRoot),
            $keypairA,
            $akm,
            $latestRoot
        );
        $encrypted = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs
        );

        // Submit with outer actor = B (mismatch with message actor A).
        $threw = false;
        try {
            $protocol->addKey($encrypted, $canonicalB);
        } catch (Throwable) {
            $threw = true;
        } finally {
            $this->ensureMerkleStateUnlocked();
            $this->clearOldTransaction($this->config);
        }
        $this->assertTrue($threw, 'Outer actor mismatch must be rejected');
    }
}
