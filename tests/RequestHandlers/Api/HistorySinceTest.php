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
    RequestHandlers\Api\HistorySince,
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
use GuzzleHttp\Psr7\Response;
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;
use function json_decode, str_repeat, strlen, urlencode;

#[CoversClass(HistorySince::class)]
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
#[UsesClass(Params::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(SigningKeys::class)]
class HistorySinceTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws Throwable
     */
    public function testHandle(): void
    {
        [, $canonical] = $this->makeDummyActor('history-since-example.com');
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

        $reflector = new ReflectionClass(HistorySince::class);
        /** @var HistorySince $sinceHandler */
        $sinceHandler = $reflector->newInstanceWithoutConstructor();
        $sinceHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($sinceHandler);
        }

        $cursor = $latestRoot;
        if ($cursor === Table::FIRST_MESSAGE_ROOT) {
            $cursor = $config->getParams()->getEmptyTreeRoot();
        }
        $request = $this->makeGetRequest('/api/history/since/' . urlencode($cursor));
        $request = $request->withAttribute('hash', $cursor);
        $before = $sinceHandler->handle($request);
        $this->assertSame(200, $before->getStatusCode());
        $initial = json_decode($before->getBody()->getContents(), true);
        $this->assertSame([], $initial['records']);
        $cache = new AppCache($config, 'api:history-since');
        $this->assertTrue($cache->has($cache->deriveKey('cursor:' . $cursor)));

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

        // Reuse the same cursor after appending to the log.
        for ($i = 0; $i < 3; ++$i) {
            $response = $sinceHandler->handle($request);
            $this->assertSame(200, $response->getStatusCode());
            $json = $response->getBody()->getContents();
            $this->assertIsObject(json_decode($json)->records[0]->{'rewrapped-keys'});
            $body = json_decode($json, true);
            $this->assertSame('fedi-e2ee:v1/api/history/since', $body['!pkd-context']);
            // Verify current-time field
            $this->assertArrayHasKey('current-time', $body);
            $this->assertIsString($body['current-time']);
            $this->assertCount(1, $body['records']);
            $this->assertArrayHasKey('created', $body['records'][0]);
            $this->assertArrayHasKey('encrypted-message', $body['records'][0]);
            $this->assertArrayHasKey('dir-publickeyhash', $body['records'][0]);
            $this->assertSame(43, strlen($body['records'][0]['dir-publickeyhash']));
            $this->assertArrayHasKey('dir-signature', $body['records'][0]);
            $this->assertSame(3227, strlen($body['records'][0]['dir-signature']));
            $this->assertSame($newRoot, $body['records'][0]['merkle-root']);
            $this->assertNotInTransaction();
        }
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

        $reflector = new ReflectionClass(HistorySince::class);
        $sinceHandler = $reflector->newInstanceWithoutConstructor();
        $sinceHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($sinceHandler);
        }

        // Request without hash attribute
        $request = $this->makeGetRequest('/api/history/since/');
        $response = $sinceHandler->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertArrayHasKey('error', $body);
        $this->assertNotInTransaction();
    }

    /**
     * Test that unknown hash returns empty records (not error).
     *
     * @throws Exception
     */
    public function testUnknownHash(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        $reflector = new ReflectionClass(HistorySince::class);
        $sinceHandler = $reflector->newInstanceWithoutConstructor();
        $sinceHandler->injectConfig($config);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($sinceHandler);
        }

        // Use a hash that doesn't exist
        $fakeHash = str_repeat('a', 64);
        $request = $this->makeGetRequest('/api/history/since/' . $fakeHash);
        $request = $request->withAttribute('hash', $fakeHash);
        $response = $sinceHandler->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertNotInTransaction();
    }
}
