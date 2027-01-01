<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use Closure;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Merkle\IncrementalTree,
    Merkle\Tree,
    Revocation,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Protocol\{
    Actions\AddKey,
    Actions\MoveIdentity,
    Cosignature,
    Handler,
    HistoricalRecord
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
    InjectConfigStrategy,
    SigningKeys,
    WrappedEncryptedRow
};
use FediE2EE\PKDServer\RequestHandlers\Api\{
    HistoryCosign,
    HistoryView,
    ListKeys,
    Revoke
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
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

#[CoversClass(HistoryCosign::class)]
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
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Math::class)]
#[UsesClass(InjectConfigStrategy::class)]
#[UsesClass(ListKeys::class)]
#[UsesClass(Revoke::class)]
#[UsesClass(SigningKeys::class)]
class CosignLifecycleTest extends TestCase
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
    private function makeDummyEntries(): void
    {
        $this->assertNotInTransaction();
        [, $canonical] = $this->makeDummyActor();
        $keypair = SecretKey::generate();
        $config = $this->getConfig();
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
        $latestRoot = Table::FIRST_MESSAGE_ROOT;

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
    }

    public function tearDown(): void
    {
        TableCache::instance()->clearCache();
    }

    /**
     * @throws Throwable
     */
    public function testEmptyHeadSurvivesNewConnection(): void
    {
        $config = $this->getConfig();
        $empty = $config->getParams()->getEmptyTreeRoot();
        $witness = SecretKey::generate();
        $config->getDb()->insert('pkd_merkle_witnesses', [
            'origin' => 'observer.example',
            'publickey' => $witness->getPublicKey()->toString(),
        ]);
        $token = (new Cosignature(new IncrementalTree()))->cosign(
            $witness,
            $config->getParams()->logUrl
        );
        $post = $this->makePostRequest(
            '/api/history/cosign/' . rawurlencode($empty),
            [
                'witness' => 'observer.example',
                'cosigned' => $token
            ],
            ['Content-Type' => 'application/json']
        );
        $this->assertSame(200, $this->dispatchRequest($post)->getStatusCode());
        $reader = clone $config;
        $reader->withDatabase($GLOBALS['PKD_PHPUNIT_DB']);
        TableCache::instance()->clearCache();
        $view = $this->instantiateHandler(HistoryView::class, $reader);
        $body = json_decode((string) $view->handle($this->makeGetRequest('/')->withAttribute('hash', $empty))
            ->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('0', $body['tree-size']);
        $this->assertSame($token, $body['witnesses'][0]['cosignature']);
    }

    /**
     * @throws Throwable
     */
    public function testAppendDuringKeyList(): void
    {
        $config = $this->getConfig();
        $actor = 'https://example.com/users/reader';
        $sk = SecretKey::generate();
        $this->addKeyForActor($actor, $sk, new Protocol($config), $config);
        $list = $this->instantiateHandler(ListKeys::class, $config);
        $writer = clone $config;
        $writer->withDatabase($GLOBALS['PKD_PHPUNIT_DB']);
        $token = (new Revocation())->revokeThirdParty($sk);
        $table = new class($config) extends PublicKeys {
            public Closure $append;
            public function getPublicKeysFor(string $actorName, string $keyId = ''): array
            {
                ($this->append)();
                return parent::getPublicKeysFor($actorName, $keyId);
            }
        };
        $table->append = function () use ($writer, $token) {
            TableCache::instance()->clearCache();
            $post = $this->makePostRequest('/api/revoke', [
                '!pkd-context' => 'fedi-e2ee:v1/api/revoke',
                'current-time' => (string) time(),
                'revocation-token' => $token,
            ]);
            try {
                $revoke = $this->instantiateHandler(Revoke::class, $writer);
                $this->assertSame(200, $revoke->handle($post)->getStatusCode());
            } finally {
                TableCache::instance()->clearCache();
            }
        };
        (new ReflectionProperty($list, 'publicKeysTable'))->setValue($list, $table);
        $request = $this->makeGetRequest('/')->withAttribute('actor_id', $actor);
        $read = fn ($handler) =>
            json_decode(
                (string) $handler->handle($request)->getBody(),
                true,
                flags: JSON_THROW_ON_ERROR
            );
        $before = $read($list);
        $this->assertSame('1', $before['tree-size']);
        $this->assertSame($before['merkle-root'], $before['public-keys'][0]['record-root']);
        $after = $read($this->instantiateHandler(ListKeys::class, $config));
        $this->assertSame('2', $after['tree-size']);
        $this->assertSame([], $after['public-keys']);
    }

    /**
     * @throws Throwable
     */
    public function testMoveThenFreshEnrollmentAndGlobalRevocation(): void
    {
        $config = $this->getConfig();
        $protocol = new Protocol($config);
        $old = 'https://example.com/users/old';
        $new = 'https://example.org/users/new';
        $shared = SecretKey::generate();
        $first = $this->addKeyForActor($old, $shared, $protocol, $config);
        /** @var MerkleState $log */
        $log = $this->table('MerkleState');
        $enrollment = $log->getLatestRoot();
        $move = new MoveIdentity($old, $new);
        $map = (new AttributeKeyMap())->addKey('old-actor', SymmetricKey::generate())
            ->addKey('new-actor', SymmetricKey::generate());
        $handler = new Handler();
        $bundle = $handler->handle($move->encrypt($map, $enrollment), $shared, $map, $enrollment);
        $hpke = $config->getHPKE();
        $encapsKey = $hpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $protocol->moveIdentity($handler->hpkeEncrypt($bundle, $encapsKey, $hpke->cs), $new);
        $this->addKeyForActor($old, $shared, $protocol, $config);
        $list = $this->instantiateHandler(ListKeys::class, $config);
        $read = function (string $actor) use ($list): array {
            $response = $list->handle($this->makeGetRequest('/')->withAttribute('actor_id', $actor));
            $this->assertSame(200, $response->getStatusCode());
            return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        };
        $moved = $read($new)['public-keys'][0];
        $this->assertSame($enrollment, $moved['record-root']);
        $this->assertSame($first->keyID, $moved['key-id']);
        $this->assertNotSame($enrollment, $moved['merkle-root']);
        $this->assertSame('2', $read($old)['public-keys'][0]['leaf-index']);
        $revoke = $this->instantiateHandler(Revoke::class, $config);
        $token = (new Revocation())->revokeThirdParty($shared);
        for ($i = 0; $i < 2; ++$i) {
            $request = $this->makePostRequest(
                '/api/revoke',
                [
                    '!pkd-context' => 'fedi-e2ee:v1/api/revoke',
                    'current-time' => (string) time(),
                    'revocation-token' => $token,
                ]
            );
            $this->assertSame(200, $revoke->handle($request)->getStatusCode());
        }
        foreach ([$old, $new] as $actor) {
            $after = $read($actor);
            $this->assertSame('4', $after['tree-size']);
            $this->assertSame([], $after['public-keys']);
        }
    }

    /**
     * @throws Throwable
     */
    public function testCosignLifecycle(): void
    {
        $this->assertNotInTransaction();
        // First, we're going to generate a witness keypair
        $witnessSK = SecretKey::generate();
        $witnessPK = $witnessSK->getPublicKey();

        // Create a dummy hostname
        $hostname = 'phpunit-' . bin2hex(random_bytes(16)) . '.example.com';

        // Insert as a witness for testing:
        $this->config->getDb()->insert(
            'pkd_merkle_witnesses',
            [
                'origin' => $hostname,
                'publickey' => $witnessPK->toString(),
            ]
        );

        $tree = new IncrementalTree();
        // Let's get all history since the beginning:
        $zerothRoot = new Tree()->getEncodedRoot();
        $merkleState = $this->table('MerkleState');
        if (!($merkleState instanceof MerkleState)) {
            $this->fail('Could not load table: MerkleState');
        }
        $allHashes = $merkleState->getHashesSince($zerothRoot, 100);

        // We need to guarantee non-zero amounts of history:
        if (count($allHashes) < 1) {
            $this->makeDummyEntries();
            $allHashes = $merkleState->getHashesSince($zerothRoot, 10);
        }

        // Setup $cosignHandler
        $reflector = new ReflectionClass(HistoryCosign::class);
        $cosignHandler = $reflector->newInstanceWithoutConstructor();
        $cosignHandler->injectConfig($this->config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($cosignHandler);
        }

        // For every hash
        $count = 0;
        foreach ($allHashes as $record) {
            $cosign = new Cosignature($tree);
            $thisRoot = $record['merkle-root'];
            $leaf = $merkleState->getLeafByRoot($thisRoot);

            // Count number of cosignatures
            $numCosigs = $merkleState->countCosignatures($leaf->primaryKey);

            // Create cosignature
            $hist = HistoricalRecord::fromArray($record);
            $cosign->append($hist, $thisRoot);
            $cosigned = $cosign->cosign($witnessSK, $this->config->getParams()->logUrl);

            // Push cosignature to PKD
            $request = $this->makePostRequest(
                '/api/history/cosign/' . urlencode($thisRoot),
                [
                    'witness' => $hostname,
                    'cosigned' => $cosigned,
                ],
                [
                    'Content-Type' => 'application/json',
                ]
            )
                ->withAttribute('hash', $thisRoot);
            $response = $cosignHandler->handle($request);
            $body = json_decode($response->getBody()->getContents(), true);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertTrue($body['success']);
            $countAgain = $merkleState->countCosignatures($leaf->primaryKey);
            $this->assertNotSame($numCosigs, $countAgain, 'Number of cosignatures did not increase');
            $tree = $cosign->getTree();
            ++$count;
        }
    }
}
