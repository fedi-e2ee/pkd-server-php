<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use Exception;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Merkle\{
    IncrementalTree,
    Tree
};
use FediE2EE\PKD\Crypto\Protocol\{
    Actions\AddKey,
    CanonicalJson,
    Cosignature,
    Handler,
    HistoricalRecord
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Dependency\SigningKeys,
    Dependency\WrappedEncryptedRow,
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
    HistoryCosign,
    HistoryView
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
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;
use function bin2hex, hash, json_decode, random_bytes, str_repeat, strlen, urlencode;

#[CoversClass(HistoryView::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(HistoryCosign::class)]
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
#[UsesClass(Params::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(Actor::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(Peer::class)]
#[UsesClass(SigningKeys::class)]
class HistoryViewTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws Throwable
     */
    public function testHandle(): void
    {
        [, $canonical] = $this->makeDummyActor('example.com');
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
        $protocol->addKey($encryptedForServer, $canonical);
        $newRoot = $merkleState->getLatestRoot();

        $reflector = new ReflectionClass(HistoryView::class);
        $viewHandler = $reflector->newInstanceWithoutConstructor();
        $viewHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($viewHandler);
        }

        $request = $this->makeGetRequest('/api/history/view/' . urlencode($newRoot));
        $request = $request->withAttribute('hash', $newRoot);
        $response = $viewHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $json = $response->getBody()->getContents();
        $this->assertIsObject(json_decode($json)->{'rewrapped-keys'});
        $body = json_decode($json, true);
        $this->assertSame('fedi-e2ee:v1/api/history/view', $body['!pkd-context']);

        // Verify all expected response fields
        $this->assertArrayHasKey('created', $body);
        $this->assertArrayHasKey('encrypted-message', $body);
        $this->assertArrayHasKey('inclusion-proof', $body);
        $this->assertIsArray($body['inclusion-proof']);
        $this->assertArrayHasKey('message', $body);
        $this->assertArrayHasKey('merkle-root', $body);
        $this->assertSame($newRoot, $body['merkle-root']);
        $cache = new AppCache($config, 'api:history-view');
        $this->assertTrue($cache->has($cache->deriveKey($newRoot . ':' . $newRoot)));
        $this->assertArrayHasKey('rewrapped-keys', $body);
        $this->assertArrayHasKey('witnesses', $body);
        $this->assertIsArray($body['witnesses']);
        $this->assertIsArray($body['message']);
        $this->assertArrayHasKey('dir-publickeyhash', $body);
        $this->assertArrayHasKey('dir-signature', $body);
        $serverPublicKey = $config->getSigningKeys()->publicKey;
        $publicKeyHashBytes = Base64UrlSafe::decodeNoPadding($body['dir-publickeyhash']);
        $this->assertSame(
            32,
            strlen($publicKeyHashBytes),
            'dir-publickeyhash must decode to 32 raw bytes (sha-256)'
        );
        $this->assertSame(
            hash('sha256', $serverPublicKey->getBytes(), true),
            $publicKeyHashBytes,
            'dir-publickeyhash must match sha256(server signing key bytes)'
        );

        $expectedSigLen = $serverPublicKey->getAlgo()->signatureLength();
        $signatureBytes = Base64UrlSafe::decodeNoPadding($body['dir-signature']);
        $this->assertSame(
            $expectedSigLen,
            strlen($signatureBytes),
            'dir-signature must decode to raw signature bytes of the expected length'
        );

        $contentHash = hash('sha256', $body['encrypted-message'], true);
        $this->assertTrue(
            $serverPublicKey->verify($signatureBytes, $contentHash),
            'Decoded dir-signature must verify contentHash with the server public key'
        );

        $this->assertNotInTransaction();
    }

    /**
     * Test that missing hash returns 400 error.
     *
     * @throws Exception
     */
    public function testMissingHash(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(HistoryView::class);
        $viewHandler = $reflector->newInstanceWithoutConstructor();
        $viewHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($viewHandler);
        }

        // Request without hash attribute
        $request = $this->makeGetRequest('/api/history/view/');
        $response = $viewHandler->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertNotInTransaction();
    }

    /**
     * Test that unknown hash returns 404 error.
     *
     * @throws Exception
     */
    public function testUnknownHash(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(HistoryView::class);
        $viewHandler = $reflector->newInstanceWithoutConstructor();
        $viewHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($viewHandler);
        }

        // Use a hash that doesn't exist
        $fakeHash = str_repeat('a', 64);
        $request = $this->makeGetRequest('/api/history/view/' . $fakeHash);
        $request = $request->withAttribute('hash', $fakeHash);
        $response = $viewHandler->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertNotInTransaction();
    }

    /**
     * Test that witnesses array contains cosignatures when they exist.
     * This test ensures the ternary condition returns cosignatures, not empty array.
     *
     * @throws Throwable
     */
    public function testWitnessesContainsCosignatures(): void
    {
        $config = $this->getConfig();
        $this->truncateTables();
        [, $canonical] = $this->makeDummyActor('witnesses-test.com');
        $keypair = SecretKey::generate();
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
        $protocol->addKey($encryptedForServer, $canonical);
        $newRoot = $merkleState->getLatestRoot();

        $reflector = new ReflectionClass(HistoryView::class);
        $viewHandler = $reflector->newInstanceWithoutConstructor();
        $viewHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($viewHandler);
        }

        $request = $this->makeGetRequest('/api/history/view/' . urlencode($newRoot));
        $request = $request->withAttribute('hash', $newRoot);
        $before = $viewHandler->handle($request);
        $this->assertSame(200, $before->getStatusCode());
        $initial = json_decode($before->getBody()->getContents(), true);
        $this->assertSame([], $initial['witnesses']);

        // Create a witness keypair and register it
        $witnessSK = SecretKey::generate();
        $witnessPK = $witnessSK->getPublicKey();
        $witnessHostname = 'witness-' . bin2hex(random_bytes(8)) . '.example.com';

        $config->getDb()->insert(
            'pkd_merkle_witnesses',
            [
                'origin' => $witnessHostname,
                'publickey' => $witnessPK->toString(),
            ]
        );

        $empty = (new Cosignature(new IncrementalTree()))->cosign($witnessSK, $config->getParams()->logUrl);
        $emptyRoot = $config->getParams()->getEmptyTreeRoot();
        $older = $this->olderCosignature($empty, $witnessSK);
        $merkleState->addWitnessCosignature($witnessHostname, $emptyRoot, $older);
        $merkleState->addWitnessCosignature($witnessHostname, $emptyRoot, $empty);
        $merkleState->addWitnessCosignature($witnessHostname, $emptyRoot, $older);
        $observations = $merkleState->getCosignatures(null);
        $this->assertCount(1, $observations);
        $this->assertSame($empty, $observations[0]['cosignature']);

        // Build the Merkle tree from scratch to create a valid cosignature
        $zerothRoot = (new Tree())->getEncodedRoot();
        $allHashes = $merkleState->getHashesSince($zerothRoot, 1000);

        $tree = new IncrementalTree();
        $targetRoot = null;
        foreach ($allHashes as $record) {
            $cosign = new Cosignature($tree);
            $thisRoot = $record['merkle-root'];
            $hist = HistoricalRecord::fromArray($record);
            $cosign->append($hist, $thisRoot);

            // When we reach our target root, create the cosignature
            if ($thisRoot === $newRoot) {
                $cosigned = $cosign->cosign($witnessSK, $config->getParams()->logUrl);
                $older = $this->olderCosignature($cosigned, $witnessSK);
                $merkleState->addWitnessCosignature($witnessHostname, $thisRoot, $older);

                // Setup cosign handler and submit
                $reflector = new ReflectionClass(HistoryCosign::class);
                $cosignHandler = $reflector->newInstanceWithoutConstructor();
                $cosignHandler->injectConfig($config);
                $constructor = $reflector->getConstructor();
                if ($constructor) {
                    $constructor->invoke($cosignHandler);
                }

                $cosignRequest = $this->makePostRequest(
                    '/api/history/cosign/' . urlencode($thisRoot),
                    ['witness' => $witnessHostname, 'cosigned' => $cosigned],
                    ['Content-Type' => 'application/json']
                )->withAttribute('hash', $thisRoot);
                $cosignResponse = $cosignHandler->handle($cosignRequest);
                $this->assertSame(200, $cosignResponse->getStatusCode());
                $merkleState->addWitnessCosignature($witnessHostname, $thisRoot, $older);
                $targetRoot = $thisRoot;
            }
            $tree = $cosign->getTree();
        }

        $this->assertNotNull($targetRoot, 'Should have found target root');

        // Now verify HistoryView returns the witness
        $response = $viewHandler->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);

        // The key assertion: witnesses must NOT be empty when cosignatures exist
        $this->assertArrayHasKey('witnesses', $body);
        $this->assertIsArray($body['witnesses']);
        $this->assertNotEmpty($body['witnesses'], 'Witnesses array should contain cosignatures');
        $this->assertCount(1, $body['witnesses']);
        $this->assertSame($witnessHostname, $body['witnesses'][0]['witness']);
        $this->assertSame($cosigned, $body['witnesses'][0]['cosignature']);

        $this->assertNotInTransaction();
    }

    /**
     * @throws Throwable
     */
    private function olderCosignature(string $cosigned, SecretKey $key): string
    {
        $payload = (array) CanonicalJson::object($cosigned);
        $payload['current-time'] = (string) ((int) $payload['current-time'] - 600);
        $payload['signature'] = Base64UrlSafe::encodeUnpadded($key->sign(Cosignature::signatureInput($payload)));
        return CanonicalJson::encode($payload);
    }
}
