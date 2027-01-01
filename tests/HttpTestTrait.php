<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests;

use DateMalformedStringException;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    HttpSignature,
    Merkle\IncrementalTree,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    HttpSignatureException,
    InputException,
    JsonException,
    NetworkException,
    NotImplementedException
};
use FediE2EE\PKD\Crypto\Protocol\{
    Actions\AddKey,
    Handler
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    Dependency\SigningKeys,
    Protocol,
    RequestHandlers\Api\Info,
    ServerConfig,
    Table
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
};
use FediE2EE\PKDServer\Tables\{
    MerkleState,
    Records\ActorKey
};
use GuzzleHttp\{
    Client,
    Handler\MockHandler,
    HandlerStack
};
use GuzzleHttp\Exception\{
    ConnectException,
    GuzzleException,
    ServerException
};
use GuzzleHttp\Psr7\{
    Response,
    ServerRequest
};
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\{
    HPKEException,
    KEM\PQKEM\EncapsKey
};
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use PDOException;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use ReflectionClass;
use ReflectionException;
use RuntimeException;
use SodiumException;
use Throwable;
use TypeError;

/**
 * Helper methods for writing unit tests with HTTP messages
 *
 * @method fail(string $message = ''): never
 */
trait HttpTestTrait
{
    public function getConfig(): ServerConfig
    {
        if (!($GLOBALS['pkdConfig'] instanceof ServerConfig)) {
            $this->fail('Server config not injected');
        }
        return $GLOBALS['pkdConfig'];
    }

    /**
     * @throws DependencyException
     */
    public function clearOldTransaction(ServerConfig $config): void
    {
        $db = $config->getDb();
        if ($db->inTransaction()) {
            $db->rollback();
        }
    }

    /**
     * @throws DependencyException
     */
    public function recentRoot(MerkleState $state): string
    {
        $head = $state->getLatestRoot();
        return $head === $this->getConfig()->getParams()->getEmptyTreeRoot()
            ? Table::FIRST_MESSAGE_ROOT : $head;
    }

    public function ensureMerkleStateUnlocked(): void
    {
        $db = $this->config()->getDb();
        $lock = $db->cell("SELECT lock_challenge FROM pkd_merkle_state");
        $this->assertEmpty($lock, "lock = \"{$lock}\" but empty string was expected");
    }

    /**
     * Force-clear the Merkle state lock for test isolation.
     *
     * @throws DependencyException
     */
    public function clearMerkleStateLock(): void
    {
        $db = $this->config()->getDb();
        $db->safeQuery("UPDATE pkd_merkle_state SET lock_challenge = ''");
    }

    public function assertNotInTransaction(): void
    {
        $db = $this->config()->getDb();
        $this->assertFalse($db->inTransaction(), 'we should not be in transaction');
    }

    public function getMockClient(array $responses = []): Client
    {
        $mock = new MockHandler($responses);
        $handlerStack = HandlerStack::create($mock);
        return new Client(['handler' => $handlerStack]);
    }

    /**
     * @throws CacheException
     * @throws CertaintyException
     * @throws DependencyException
     * @throws InvalidArgumentException
     * @throws RandomException
     * @throws SodiumException
     */
    public function makeDummyActor(string $domain = 'example.com'): array
    {
        $username = 'test';
        $alphabet = 'abcdefghijklmnopqrstuvwxyz';
        for ($i = 0; $i < 24; ++$i) {
            $r = random_int(0, 25);
            $username .= $alphabet[$r];
        }
        $input = $username . '@' . $domain;
        $canon = 'https://' . $domain . '/users/' . $username;
        $wf = new WebFinger($this->getConfig(), $this->getMockClient());
        $wf->setCanonicalForTesting($input, $canon);
        return [$input, $canon];
    }

    public function makeGetRequest(
        string $uri,
        array $headers = []
    ): ServerRequest {
        return new ServerRequest('GET', $uri, $headers);
    }

    public function makePostRequest(
        string $uri,
        string|array|object $body = '',
        array $headers = []
    ): ServerRequest {
        if (!is_string($body)) {
            $body = json_encode(
                $body,
                JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            );
        }
        return new ServerRequest('POST', $uri, $headers, $body);
    }

    /**
     * @throws DependencyException
     */
    public function dispatchRequest(ServerRequestInterface $request): ResponseInterface
    {
        return $this->getConfig()->getRouter()->dispatch($request);
    }

    /**
     * @throws CertaintyException
     * @throws CryptoException
     * @throws DependencyException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ReflectionException
     * @throws SodiumException
     */
    public function mockCheckpointInfo(ServerConfig $config, SecretKey $signer): void
    {
        $peer = clone $config;
        $peer->withSigningKeys(new SigningKeys($signer, $signer->getPublicKey()));
        $response = $this->instantiateHandler(Info::class, $peer)
            ->handle($this->makeGetRequest('/api/info'));
        $config->withHttpClient($this->getMockClient([$response]));
    }


    /**
     * @param class-string<RequestHandlerInterface> $handlerClass
     * @param array<string, string> $fields
     * @throws Throwable
     */
    protected function assertUnsignedTotpRejected(
        string $handlerClass,
        string $operation,
        string $subKey,
        array $fields
    ): void {
        $actor = 'https://example.org/operator';
        $request = $this->makePostRequest('/api/totp/' . $operation, [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/' . $operation,
            'action' => 'TOTP-' . ucfirst($operation),
            'current-time' => (string) time(),
            $subKey => ['actor-id' => $actor, 'key-id' => 'id'] + $fields,
        ]);
        $webFinger = $this->createMock(WebFinger::class);
        $webFinger->expects($this->once())->method('getPublicKey')
            ->with($actor)->willReturn(SecretKey::generate()->getPublicKey());
        $handler = $this->instantiateHandler($handlerClass, $this->getConfig(), $webFinger);
        $response = $handler->handle($request);
        $this->assertSame(401, $response->getStatusCode());
        $decoded = json_decode((string) $response->getBody(), true);
        $this->assertSame(
            'Invalid operator HTTP signature',
            $decoded['message']
        );
    }

    /**
     * @throws CryptoException
     * @throws Exception
     * @throws HttpSignatureException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws ReflectionException
     * @throws SodiumException
     */
    public function sendTotpRequest(ServerRequestInterface $request, string $handlerClass): ResponseInterface
    {
        $body = (string) $request->getBody();
        $payload = json_decode($body, true);
        $fields = $payload['enrollment'] ?? $payload['rotation'] ?? $payload['disenrollment'] ?? [];
        $actor = $fields['actor-id'] ?? 'https://example.org/actor';
        $key = SecretKey::generate();
        $webFinger = $this->createMock(WebFinger::class);
        $webFinger->method('getPublicKey')->with($actor)->willReturn($key->getPublicKey());
        $request = $request
            ->withHeader('Content-Type', 'application/json')
            ->withHeader(
                'Content-Digest',
                'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':'
            );
        $signed = (new HttpSignature())->sign(
            $key,
            $request,
            ['@method', '@path', 'content-type', 'content-digest'],
            $actor . '#http'
        );
        if (!($signed instanceof ServerRequestInterface)) {
            $this->fail('Server request not injected properly; got a type error');
        }
        $this->assertTrue(
            (new HttpSignature())->verifyBody($key->getPublicKey(), $signed)
        );
        return $this->instantiateHandler($handlerClass, $this->getConfig(), $webFinger)->handle($signed);
    }

    /**
     * This nukes every table in the database.
     *
     * @throws CryptoException
     * @throws DependencyException
     * @throws JsonException
     * @throws SodiumException
     */
    public function truncateTables(): void
    {
        if (method_exists($this, 'getConfig')) {
            $db = $this->getConfig()->getDb();
        } else {
            $db = $GLOBALS['pkdConfig']->getDb();
        }
        if ($db->inTransaction()) {
            $db->rollback();
        }
        $tables = [
            'pkd_merkle_witness_cosignatures',
            'pkd_merkle_witnesses',
            'pkd_revoked_keys',
            'pkd_actors_publickeys',
            'pkd_actors_auxdata',
            'pkd_actors',
            'pkd_merkle_leaves',
            'pkd_totp_secrets',
            'pkd_activitystream_queue',
            'pkd_log',
            'pkd_replica_witnesses',
            'pkd_peers',
            'pkd_merkle_leaf_rewrapped_keys',
            'pkd_replica_history',
            'pkd_replica_actors',
            'pkd_replica_actors_publickeys',
            'pkd_replica_actors_auxdata',
        ];

        switch ($db->getDriver()) {
            case 'pgsql':
                $tableList = implode(', ', $tables);
                $db->exec("TRUNCATE {$tableList} RESTART IDENTITY CASCADE");
                break;
            case 'mysql':
                $db->exec('SET FOREIGN_KEY_CHECKS = 0;');
                foreach ($tables as $table) {
                    $db->exec("TRUNCATE TABLE `{$table}`");
                }
                $db->exec('SET FOREIGN_KEY_CHECKS = 1;');
                break;
            case 'sqlite':
                foreach ($tables as $table) {
                    $db->exec("DELETE FROM `{$table}`");
                    try {
                        $db->exec("DELETE FROM `sqlite_sequence` WHERE `name` = '{$table}'");
                    } catch (PDOException $ex) {
                        // This is fine.
                    }
                }
                break;
            default:
                throw new RuntimeException("Unsupported driver: {$db->getDriver()}");
        }

        $incremental = new IncrementalTree([], $GLOBALS['pkdConfig']->getParams()->hashAlgo);
        $db->safeQuery(
            "UPDATE pkd_merkle_state SET merkle_state = ?, lock_challenge = ''",
            [
                Base64UrlSafe::encodeUnpadded($incremental->toJson())
            ]
        );
    }

    /**
     * Instantiate a request handler using reflection (bypasses DI container).
     *
     * @param class-string<RequestHandlerInterface> $handlerClass
     *
     * @throws ReflectionException
     */
    public function instantiateHandler(
        string $handlerClass,
        ServerConfig $config,
        ?WebFinger $webFinger = null
    ): RequestHandlerInterface {
        $reflector = new ReflectionClass($handlerClass);
        $handler = $reflector->newInstanceWithoutConstructor();
        $handler->injectConfig($config);
        if ($webFinger !== null && method_exists($handler, 'setWebFinger')) {
            $handler->setWebFinger($webFinger);
        }
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($handler);
        }
        if (!($handler instanceof RequestHandlerInterface)) {
            throw new TypeError('reflection failed to instantiate a class that implements RequestHandlerInterface');
        }
        return $handler;
    }

    /**
     * Create a simple WebFinger mock that returns the canonical URL.
     *
     * @throws CertaintyException
     * @throws DependencyException
     * @throws SodiumException
     */
    public function createWebFingerMock(
        ServerConfig $config,
        string $canonical,
        int $responseCount = 1
    ): WebFinger {
        $responses = [];
        for ($i = 0; $i < $responseCount; $i++) {
            $responses[] = new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode(['subject' => $canonical])
            );
        }
        return new WebFinger($config, $this->getMockClient($responses));
    }

    /**
     * Add a key for an actor via the Protocol class.
     *
     * @param string $canonical
     * @param SecretKey $keypair
     * @param Protocol $protocol
     * @param ServerConfig $config
     * @return ActorKey
     * @throws BundleException
     * @throws CacheException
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
     */
    public function addKeyForActor(
        string $canonical,
        SecretKey $keypair,
        Protocol $protocol,
        ServerConfig $config
    ): ActorKey {
        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $latestRoot = $merkleState->tree()->getSize() === 0
            ? Table::FIRST_MESSAGE_ROOT
            : $merkleState->getLatestRoot();

        $serverHpke = $config->getHPKE();
        $handler = new Handler();

        try {
            $addKey = new AddKey($canonical, $keypair->getPublicKey());
        } catch (ServerException|ConnectException $e) {
            $this->markTestSkipped($e->getMessage());
        }
        $akm = new AttributeKeyMap();
        $akm->addKey('actor', SymmetricKey::generate());
        $akm->addKey('public-key', SymmetricKey::generate());

        $bundle = $handler->handle($addKey->encrypt($akm, $latestRoot), $keypair, $akm, $latestRoot);
        $this->assertInstanceOf(EncapsKey::class, $serverHpke->encapsKey);
        /** @var EncapsKey $encapsKey */
        $encapsKey = $serverHpke->encapsKey;
        $encrypted = $handler->hpkeEncrypt($bundle, $encapsKey, $serverHpke->cs);

        return $protocol->addKey($encrypted, $canonical);
    }
}
