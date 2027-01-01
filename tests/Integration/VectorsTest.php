<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use FediE2EE\PKD\Crypto\{
    ActivityPub\WebFinger as PKDCryptoWebFinger,
    Enums\ProtocolVersion,
    Merkle\InclusionProof,
    PublicKey,
    SecretKey
};
use FediE2EE\PKD\Crypto\Protocol\{
    Cosignature,
    Handler,
    LogEntry,
    ProtocolPayload
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Math,
    Meta\Params,
    Protocol,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait
};
use FediE2EE\PKDServer\Dependency\{
    HPKE,
    SigningKeys,
    WrappedEncryptedRow
};
use FediE2EE\PKDServer\Exceptions\{
    DependencyException,
    ProtocolException
};
use FediE2EE\PKDServer\Protocol\{
    KeyWrapping,
    Payload,
    ReplayState,
    RewrapConfig
};
use FediE2EE\PKDServer\RequestHandlers\Api\{
    HistorySince,
    HistoryView,
    Info,
    ListKeys
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    AuxData,
    MerkleState,
    Peers,
    PublicKeys,
    TOTP
};
use FediE2EE\PKDServer\Tables\Records\{
    Actor,
    ActorKey,
    MerkleLeaf,
    Peer
};
use FediE2EE\PKDServer\Traits\{
    ConfigTrait,
    SnapshotTrait,
    TOTPTrait
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\{
    Factory,
    KEM\PQKEM\DecapsKey
};
use PHPUnit\Framework\Attributes\{
    CoversClass,
    DataProvider,
    Group,
    UsesClass,
    UsesTrait
};
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use const FediE2EE\PKDServer\PKD_SERVER_ROOT;

#[CoversClass(Protocol::class)]
#[Group('test-vectors')]
#[UsesClass(Actor::class)]
#[UsesClass(Actors::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(AuxData::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Math::class)]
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
#[UsesClass(HPKE::class)]
#[UsesClass(HistorySince::class)]
#[UsesClass(HistoryView::class)]
#[UsesClass(Info::class)]
#[UsesClass(ListKeys::class)]
#[UsesClass(Params::class)]
#[UsesClass(ReplayState::class)]
#[UsesClass(SigningKeys::class)]
#[UsesTrait(SnapshotTrait::class)]
class VectorsTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;
    use TOTPTrait;

    private const string TEST_VECTORS_PATH = PKD_SERVER_ROOT . '/tests/TestVectors/test-vectors.json';

    /** @var array<string, mixed>|null */
    private static ?array $testVectors = null;

    /**
     * @throws Throwable
     */
    private static function loadTestVectors(): array
    {
        if (self::$testVectors !== null) {
            return self::$testVectors;
        }

        if (!file_exists(self::TEST_VECTORS_PATH)) {
            throw new RuntimeException(
                'Test vectors not found at: ' . self::TEST_VECTORS_PATH . "\n" .
                'Please ensure the public-key-directory-specification repository is available.'
            );
        }

        $content = file_get_contents(self::TEST_VECTORS_PATH);
        if ($content === false) {
            throw new RuntimeException('Failed to read test vectors file');
        }

        self::$testVectors = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        return self::$testVectors;
    }

    /**
     * @throws Throwable
     */
    public static function provideTestCases(): iterable
    {
        $vectors = self::loadTestVectors();

        foreach ($vectors['test-cases'] as $testCase) {
            yield $testCase['name'] => [$testCase['name']];
        }
    }

    /**
     * @throws Throwable
     */
    public function setUp(): void
    {
        $this->config = $this->getConfig();
        // Clear table cache to avoid stale state between tests
        TableCache::instance()->clearCache();
        $this->truncateTables();
        Handler::setWebFinger(new PKDCryptoWebFinger($this->getMockClient()));
    }

    /**
     * @throws Throwable
     */
    public function tearDown(): void
    {
        Handler::setWebFinger(new PKDCryptoWebFinger($this->getMockClient()));
        TableCache::instance()->clearCache();
    }

    /**
     * @throws Throwable
     */
    public function testSavedMerklePaths(): void
    {
        // Each vector contains the tree size, leaf index, root and sibling hashes in proof order.
        $vectors = [
            [
                1, 0,
                '9e9eb377a9582b0cc1dea06119a6c8288a02b9d115b7767cb7014ce9b1c07ff2',
                [],
            ],
            [
                2, 0,
                'c1071f4688079661b82c379f889aabffcaad64a57770edc1c41664a8f459b67b',
                [
                    '835a40459390670cdff3c468411334e75fe602972224f62399644a1efe760bec',
                ],
            ],
            [
                2, 1,
                'c1071f4688079661b82c379f889aabffcaad64a57770edc1c41664a8f459b67b',
                [
                    '9e9eb377a9582b0cc1dea06119a6c8288a02b9d115b7767cb7014ce9b1c07ff2',
                ],
            ],
            [
                3, 0,
                '5ec2866878acc18164139d82045dd46eea80d4971f45de14badf2d45e9700832',
                [
                    '835a40459390670cdff3c468411334e75fe602972224f62399644a1efe760bec',
                    'e73f3868836f5fa6898c553f7022ff4601ace4b0b928b835046d21326368eecf',
                ],
            ],
            [
                3, 2,
                '5ec2866878acc18164139d82045dd46eea80d4971f45de14badf2d45e9700832',
                [
                    'c1071f4688079661b82c379f889aabffcaad64a57770edc1c41664a8f459b67b',
                ],
            ],
            [
                5, 0,
                '18326f0c120b73556ea70143754a5251a0290fbbb4b7362ffea490931e03d0f2',
                [
                    '835a40459390670cdff3c468411334e75fe602972224f62399644a1efe760bec',
                    '43cecac3066cd3e6c240e092599b951eba4b18a7d8c56693a3a4d2df2b214aa3',
                    'fd435ee4e5d379a60bad34747bb203fd509cc451afee35d1c1c87f9ec24e66e0',
                ],
            ],
            [
                5, 4,
                '18326f0c120b73556ea70143754a5251a0290fbbb4b7362ffea490931e03d0f2',
                [
                    '1c759ed54111d5a3bbf16b266ba11f8d6292c1e614d159a9a4c357b15d36695a',
                ],
            ],
            [
                7, 0,
                '4621f3da4caf8cddadbbb1891f20f9c8d54f32bae43327b1c92bd34d1f80858a',
                [
                    '835a40459390670cdff3c468411334e75fe602972224f62399644a1efe760bec',
                    '43cecac3066cd3e6c240e092599b951eba4b18a7d8c56693a3a4d2df2b214aa3',
                    '5e4f11751a0131a22ca36ffa741c36a21920a545a2630c2ad9f89809328aa9f5',
                ],
            ],
            [
                7, 6,
                '4621f3da4caf8cddadbbb1891f20f9c8d54f32bae43327b1c92bd34d1f80858a',
                [
                    'a6bf376a63cda0a351d82cc41c631ed857dabb481e5df25d7b06d54c0b54753a',
                    '1c759ed54111d5a3bbf16b266ba11f8d6292c1e614d159a9a4c357b15d36695a',
                ],
            ],
            [
                8, 0,
                '0f0be703212a282dfb762b1ed280c8c9171cb00b68bd56b02fd2c56998e631d7',
                [
                    '835a40459390670cdff3c468411334e75fe602972224f62399644a1efe760bec',
                    '43cecac3066cd3e6c240e092599b951eba4b18a7d8c56693a3a4d2df2b214aa3',
                    '9077a2dd1e4fada6a2f1e8e22e382282f450889b670325d36fcfc1ee05bf5d20',
                ],
            ],
            [
                8, 7,
                '0f0be703212a282dfb762b1ed280c8c9171cb00b68bd56b02fd2c56998e631d7',
                [
                    '95b2f0d6e992b3e40f5f32d9eb904f3dbd595dd8b3e5553bf637a27809af8ae4',
                    'a6bf376a63cda0a351d82cc41c631ed857dabb481e5df25d7b06d54c0b54753a',
                    '1c759ed54111d5a3bbf16b266ba11f8d6292c1e614d159a9a4c357b15d36695a',
                ],
            ],
            [
                9, 0,
                '3a46cabf9667626b874ee44071fcd56ef9237196c303cc32568cf425e13e1bb6',
                [
                    '835a40459390670cdff3c468411334e75fe602972224f62399644a1efe760bec',
                    '43cecac3066cd3e6c240e092599b951eba4b18a7d8c56693a3a4d2df2b214aa3',
                    '9077a2dd1e4fada6a2f1e8e22e382282f450889b670325d36fcfc1ee05bf5d20',
                    '02c032f24f0901e03d72a5a1a7e880eea5d432efe18fe63271f8beb67ef73e5c',
                ],
            ],
            [
                9, 8,
                '3a46cabf9667626b874ee44071fcd56ef9237196c303cc32568cf425e13e1bb6',
                [
                    '0f0be703212a282dfb762b1ed280c8c9171cb00b68bd56b02fd2c56998e631d7',
                ],
            ],
        ];
        foreach ($vectors as [$size, $index, $root, $siblings]) {
            $proof = new InclusionProof($index, array_map('hex2bin', $siblings));
            $entry = str_repeat(pack('n', $index), 1242);
            $this->assertTrue($proof->verifyEntry($entry, $size, hex2bin($root)), "Leaf $index of $size");
        }
    }

    /**
     * @throws Throwable
     */
    public function testSavedSignatureContexts(): void
    {
        $fixtures = self::loadTestVectors()['signature-fixtures'];
        $key = PublicKey::fromString($fixtures['public-key']);
        $head = Cosignature::verifyCosignature($key, $fixtures['cosign']['cosigned']);
        $this->assertArrayHasKey('log-url', $head);
        $request = $fixtures['totp-disenroll'];
        $this->assertTrue(ProtocolPayload::verifyTotp(json_encode($request), $key));
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('provideTestCases')]
    public function testVectorCase(string $testCaseName): void
    {
        $case = array_column(self::loadTestVectors()['test-cases'], null, 'name')[$testCaseName];
        $keys = $case['server-keys'];
        $signer = new SecretKey(Base64UrlSafe::decodeNoPadding($keys['sign-secret-key']));
        // Replay the saved, randomized directory signatures so subsequent signed requests
        // refer to the exact historical roots. Independently verify each supplied signature.
        $directory = new class($signer, $signer->getPublicKey()) extends SigningKeys {
            public string $entry;
            public function signRecord(string $record): LogEntry
            {
                $entry = LogEntry::decode(Base64UrlSafe::decodeNoPadding($this->entry));
                if (!$entry->verify($this->publicKey, $record)) {
                    throw new RuntimeException('Saved directory entry does not authenticate this canonical record');
                }
                return $entry;
            }
        };
        $suite = Factory::xwing_hkdf_sha256_chacha20poly1305();
        $secret = new DecapsKey(
            $suite->kem->algorithm,
            Base64UrlSafe::decodeNoPadding($keys['hpke-decaps-key'])
        );
        $base = $this->getConfig();
        $now = (int) (json_decode($case['steps'][0]['protocol-message'], true)['message']['time'] ?? 0);
        $this->config = (new ServerConfig(
            new Params(hostname: 'pkd-b.example.com'),
            fn () => $now
        ))->withDatabase($base->getDb())->withCipherSweet($base->getCipherSweet())
            ->withAuxDataRegistry($base->getAuxDataRegistry())
            ->withAuxDataTypeAllowList([...$base->getAuxDataTypeAllowList(), 'test'])
            ->withCACertFetch($base->getCaCertFetch())->withLogger($base->getLogger())
            ->withHPKE(new HPKE($suite, $secret, $secret->getEncapsKey()))->withSigningKeys($directory);
        Handler::setWebFinger(new class($this->getMockClient()) extends PKDCryptoWebFinger {
            public function canonicalize(string $actorUsernameOrUrl): string
            {
                return $actorUsernameOrUrl;
            }
        });
        $protocol = new Protocol($this->config);
        /** @var MerkleState $log */
        $log = $this->table('MerkleState');
        $view = $this->instantiateHandler(HistoryView::class, $this->config);
        $since = $this->instantiateHandler(HistorySince::class, $this->config);
        $list = $this->instantiateHandler(ListKeys::class, $this->config);
        $request = $this->makeGetRequest('/api/history');
        $empty = $log->getLatestRoot();
        $emptyView = $view->handle($request->withAttribute('hash', $empty));
        $this->assertSame('0', json_decode((string) $emptyView->getBody(), true)['tree-size']);
        foreach ($case['steps'] as $step) {
            $this->assertSame($step['merkle-root-before'], $log->getLatestRoot());
            $record = json_decode($step['protocol-message'], true, flags: JSON_THROW_ON_ERROR);
            $action = $record['action'];
            $directory->entry = $step['merkle-leaf'];
            $duplicate = $action === 'RevokeKeyThirdParty' && $step['expect-fail'];
            if ($action === 'Checkpoint') {
                $m = $record['message'];
                $identity = $case['identities']['directory:' . $m['from-directory']]['mldsa44'];
                $this->mockCheckpointInfo(
                    $this->config,
                    new SecretKey(Base64UrlSafe::decodeNoPadding($identity['secret-key']))
                );
                $this->table('Peers')->create(
                    PublicKey::fromString($m['from-public-key']),
                    parse_url($m['from-directory'], PHP_URL_HOST)
                );
            }
            // The fixture describes the authenticated HTTP principal in delivery order.
            preg_match_all('~https://[^\s]+~', $step['description'], $urls);
            $actor = end($urls[0]) ?: '';
            try {
                match ($action) {
                    'RevokeKeyThirdParty' => $protocol->revokeKeyThirdParty($step['protocol-message']),
                    'Checkpoint' => $protocol->checkpoint($step['signed-message']),
                    'BurnDown' => $protocol->burnDown($step['signed-message'], $actor),
                    default => $protocol->{lcfirst($action)}($step['hpke-wrapped-message'], $actor),
                };
                $this->assertTrue(
                    !$step['expect-fail'] || $duplicate,
                    $step['description']
                );
            } catch (ProtocolException $e) {
                $this->assertTrue(
                    $step['expect-fail'] && !$duplicate,
                    $step['description'] . ': ' . $e->getMessage()
                );
            }
            $this->assertSame($step['merkle-root-after'], $log->getLatestRoot(), $step['description']);
            if (!$step['expect-fail']) {
                $response = $view->handle($request->withAttribute('hash', $log->getLatestRoot()));
                $this->assertSame(200, $response->getStatusCode());
                $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $entry = Base64UrlSafe::decodeNoPadding($body['entry']);
                $this->assertSame(Base64UrlSafe::decodeNoPadding($step['merkle-leaf']), $entry);
                $this->assertSame(hash('sha256', $body['encrypted-message'], true)
                    . Base64UrlSafe::decodeNoPadding($body['dir-signature'])
                    . hash('sha256', $directory->publicKey->getBytes(), true), $entry);
                $proof = InclusionProof::fromV1Fields($body['leaf-index'], $body['inclusion-proof']);
                $this->assertTrue($proof->verifyEntry(
                    $entry,
                    (int) $body['tree-size'],
                    ProtocolVersion::V1->decodeMerkleRoot($body['merkle-root'])
                ));
            }
        }
        $rows = json_decode(
            (string) $since->handle($request->withAttribute('hash', $empty))->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR
        )['records'];
        $passes = [];
        for ($pass = 0; $pass < 2; ++$pass) {
            $replay = new ReplayState(
                $this->config,
                $directory->publicKey,
                $this->config->getParams()->logUrl
            );
            foreach ($rows as $row) {
                $replay->append($row);
            }
            $this->assertSame($log->getLatestRoot(), $replay->tree->getEncodedRoot());
            $passes[] = $replay;
        }
        foreach ($case['final-mapping']['actors'] as $name => $state) {
            $replayed = $passes[0]->actor($name);
            $this->assertSame($replayed, $passes[1]->actor($name));
            $this->assertEqualsCanonicalizing(
                array_column($state['public-keys'], 'public-key'),
                array_keys($replayed['keys'] ?? [])
            );
            $response = $list->handle($request->withAttribute('actor_id', $name));
            if ($replayed !== null) {
                $this->assertSame(200, $response->getStatusCode());
                $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame((string) count($rows), $body['tree-size']);
                $this->assertSame($log->getLatestRoot(), $body['merkle-root']);
                $this->assertEqualsCanonicalizing(
                    array_keys($replayed['keys']),
                    array_column($body['public-keys'], 'public-key')
                );
                foreach ($body['public-keys'] as $key) {
                    $this->assertSame($replayed['keys'][$key['public-key']]['record-root'], $key['record-root']);
                    $this->assertSame($body['merkle-root'], $key['merkle-root']);
                }
            }
            $actor = $this->table('Actors')->searchForActor($name);
            $actual = $this->table('PublicKeys')->getPublicKeysFor($name);
            $this->assertEqualsCanonicalizing(
                array_column($state['public-keys'], 'public-key'),
                array_map(fn ($key) => Payload::wireKey($key['public-key']), $actual)
            );
            $this->assertSame($state['fireproof'], $actor?->fireProof ?? false);
        }
    }
}
