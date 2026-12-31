<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use Exception;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Protocol\Actions\AddKey,
    Protocol\Handler,
    Protocol\ProtocolPayload,
    SecretKey,
    SymmetricKey,
    UtilTrait
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Math,
    Meta\Params,
    Middleware\RateLimitMiddleware,
    Protocol,
    RateLimit\DefaultRateLimiting,
    RequestHandlers\Api\TotpDisenroll,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait
};
use FediE2EE\PKDServer\Dependency\{
    EasyDBHandler,
    InjectConfigStrategy,
    SigningKeys,
    WrappedEncryptedRow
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
    TOTPTrait
};
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use Laminas\Diactoros\{
    ServerRequest,
    StreamFactory
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\PQCrypto\Compat;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    DataProvider,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(TotpDisenroll::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(EasyDBHandler::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(InjectConfigStrategy::class)]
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
#[UsesClass(TOTP::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(RateLimitMiddleware::class)]
#[UsesClass(DefaultRateLimiting::class)]
#[UsesClass(Params::class)]
#[UsesClass(SigningKeys::class)]
class TotpDisenrollTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;
    use TOTPTrait;
    use UtilTrait;

    /**
     * @throws Throwable
     */
    public function testMissingHttpSignature(): void
    {
        $this->assertUnsignedTotpRejected(
            TotpDisenroll::class,
            'disenroll',
            'disenrollment',
            ['otp' => 'example']
        );
    }

    public function setUp(): void
    {
        $this->config = $GLOBALS['pkdConfig'];
    }

    /**
     * @throws Throwable
     */
    public function testHandle(): void
    {
        [, $canonical] = $this->makeDummyActor('disenroll-example.com');
        $keypair = SecretKey::generate();

        /** @var TOTP $table */
        $table = $this->table('TOTP');
        if (!($table instanceof TOTP)) {
            $this->fail('type error: table() result not instance of TOTP table class');
        }

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        if (!($merkleState instanceof MerkleState)) {
            $this->fail('type error: table() result not instance of MerkleState table class');
        }

        // We need to add the key to the PKD first, so the signature can be verified.
        $config = $this->getConfig();
        $protocol = new Protocol($config);
        $this->clearOldTransaction($config);
        $latestRoot = $this->recentRoot($merkleState);
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs,
        );
        $result = $protocol->addKey($encryptedForServer, $canonical);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $this->assertObjectHasProperty('keyID', $result);

        // Create TOTP Secret:
        $totpSecret = random_bytes(32);

        // $domain = parse_url($canonical)['host'];
        $domain = 'disenroll-example.com';

        // Save and verify it's saved:
        $table->saveSecret($domain, $totpSecret);
        $storedSecret = $table->getSecretByDomain($domain);
        $this->assertSame($storedSecret, $totpSecret);

        // Prepare disenrollment request:
        $otpCurrent = self::generateTOTP($totpSecret);
        $disenrollment = [
            'actor-id' => $canonical,
            'key-id' => $result->keyID,
            'otp' => $otpCurrent,
        ];
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll', 'action' => 'TOTP-Disenroll',
            'disenrollment' => (object) $disenrollment,
        ]);
        $signature = $keypair->sign($messageToSign);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) time(),
            'disenrollment' => $disenrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($signature)
        ];

        // Dispatch the request
        $request = new ServerRequest(
            [],
            [],
            '/api/totp/disenroll',
            'POST'
        )
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        // Validate the HTTP response
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertTrue($responseBody['success']);
        // Verify response format includes !pkd-context
        $this->assertSame('fedi-e2ee:v1/api/totp/disenroll', $responseBody['!pkd-context']);
        $this->assertArrayHasKey('time', $responseBody);
        $this->assertIsString($responseBody['time']);

        // Let's check the domain now:
        $this->assertEmpty($table->getSecretByDomain($domain));
        $this->assertNotInTransaction();
    }

    /**
     * Test that missing actor-id returns error.
     *
     * @throws Exception
     */
    public function testMissingActorId(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) time(),
            'disenrollment' => [
                // actor-id is missing
                'key-id' => 'some-key-id',
                'otp' => '12345678',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/disenroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        $this->assertSame(400, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $responseBody);
    }

    /**
     * Test that missing key-id returns error.
     *
     * @throws Exception
     */
    public function testMissingKeyId(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) time(),
            'disenrollment' => [
                'actor-id' => 'https://example.com/users/test',
                // key-id is missing
                'otp' => '12345678',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/disenroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing otp returns error.
     *
     * @throws Exception
     */
    public function testMissingOtp(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) time(),
            'disenrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                // otp is missing
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/disenroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing action returns error.
     *
     * @throws Exception
     */
    public function testMissingAction(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            // action is missing
            'current-time' => (string) time(),
            'disenrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp' => '12345678',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/disenroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing current-time returns error.
     *
     * @throws Exception
     */
    public function testMissingCurrentTime(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            // current-time is missing
            'disenrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp' => '12345678',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/disenroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing !pkd-context returns error.
     *
     * @throws Exception
     */
    public function testMissingPkdContext(): void
    {
        $body = [
            // !pkd-context is missing
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) time(),
            'disenrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp' => '12345678',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/disenroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that invalid JSON returns error.
     *
     * @throws Exception
     */
    public function testInvalidJson(): void
    {
        $request = new ServerRequest([], [], '/api/totp/disenroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream('not valid json'));
        $this->clearOldTransaction($this->config());
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        $this->assertSame(400, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $responseBody);
    }

    /**
     * @throws Throwable
     */
    public function testInvalidSignature(): void
    {
        [, $canonical] = $this->makeDummyActor('invalid-sig-disenroll-example.com');
        $keypair = SecretKey::generate();

        /** @var TOTP $table */
        $table = $this->table('TOTP');
        if (!($table instanceof TOTP)) {
            $this->fail('type error: table() result not instance of TOTP table class');
        }

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        if (!($merkleState instanceof MerkleState)) {
            $this->fail('type error: table() result not instance of MerkleState table class');
        }

        // We need to add the key to the PKD first, so the signature can be verified.
        $config = $this->getConfig();
        $protocol = new Protocol($config);
        $this->clearOldTransaction($config);
        $latestRoot = $this->recentRoot($merkleState);
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs,
        );
        $result = $protocol->addKey($encryptedForServer, $canonical);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $this->assertObjectHasProperty('keyID', $result);

        // Create TOTP Secret:
        $totpSecret = random_bytes(32);

        // $domain = parse_url($canonical)['host'];
        $domain = 'invalid-sig-disenroll-example.com';

        // Save and verify it's saved:
        $table->saveSecret($domain, $totpSecret);
        $storedSecret = $table->getSecretByDomain($domain);
        $this->assertSame($storedSecret, $totpSecret);

        // Prepare disenrollment request:
        $otpCurrent = self::generateTOTP($totpSecret);
        $disenrollment = [
            'actor-id' => $canonical,
            'key-id' => $result->keyID,
            'otp' => $otpCurrent,
        ];
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll', 'action' => 'TOTP-Disenroll',
            'disenrollment' => (object) $disenrollment,
        ]);
        $signature = $keypair->sign($messageToSign);
        $signature ^= str_repeat("\xFF", Compat::MLDSA44_SIGNATURE_BYTES);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) time(),
            'disenrollment' => $disenrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($signature)
        ];

        // Dispatch the request
        $request = new ServerRequest(
            [],
            [],
            '/api/totp/disenroll',
            'POST'
        )
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        // Validate the HTTP response
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertArrayHasKey('error', $body);
        $this->assertStringStartsWith('Invalid signature', $body['message']);
    }


    public static function deletedKeysProvider(): array
    {
        return [
            [[
                '!pkd-context' => '',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Disenroll',
                'disenrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
                'current-time' => '',
                'action' => 'TOTP-Disenroll',
                'disenrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
                'current-time' => (string)(time()),
                'action' => '',
                'disenrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Disenroll',
                'disenrollment' => [
                    'actor-id' => '',
                    'key-id' => 'test',
                    'otp' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Disenroll',
                'disenrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => '',
                    'otp' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Disenroll',
                'disenrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp' => '',
                ]
            ]],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider("deletedKeysProvider")]
    public function testMissingFields(array $data): void
    {
        $request = $this->makePostRequest('/api/totp/disenroll', $data);
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);
        $this->assertSame(400, $response->getStatusCode());
        $body = $response->getBody()->getContents();
        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('error', $decoded);
        $this->assertSame('Missing required fields', $decoded['message']);
    }
    /**
     * Test that a timestamp outside the acceptable window returns error.
     *
     * @throws Throwable
     */
    public function testTimestampOutsideWindow(): void
    {
        [, $canonical] = $this->makeDummyActor('timestamp-test-example.com');
        $keypair = SecretKey::generate();

        /** @var TOTP $table */
        $table = $this->table('TOTP');
        if (!($table instanceof TOTP)) {
            $this->fail('type error: table() result not instance of TOTP table class');
        }

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        if (!($merkleState instanceof MerkleState)) {
            $this->fail('type error: table() result not instance of MerkleState table class');
        }

        // Add the key to the PKD first
        $config = $this->getConfig();
        $protocol = new Protocol($config);
        $this->clearOldTransaction($config);
        $latestRoot = $this->recentRoot($merkleState);
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs,
        );
        $result = $protocol->addKey($encryptedForServer, $canonical);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $this->assertObjectHasProperty('keyID', $result);

        // Create TOTP Secret
        $totpSecret = random_bytes(32);
        $domain = 'timestamp-test-example.com';

        // Save the secret
        $table->saveSecret($domain, $totpSecret);

        $oldTimestamp = time() - 86400;
        $otpCurrent = self::generateTOTP($totpSecret);
        $disenrollment = [
            'actor-id' => $canonical,
            'key-id' => $result->keyID,
            'otp' => $otpCurrent,
        ];
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'disenrollment' => (object) $disenrollment,
        ]);
        $signature = $keypair->sign($messageToSign);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) $oldTimestamp,
            'disenrollment' => $disenrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($signature)
        ];

        // Dispatch the request
        $request = new ServerRequest(
            [],
            [],
            '/api/totp/disenroll',
            'POST'
        )
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        // Should return 400 error for timestamp outside window
        $this->assertSame(400, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $responseBody);

        // Verify the TOTP secret is still there (disenrollment should not have succeeded)
        $storedSecret = $table->getSecretByDomain($domain);
        $this->assertSame($totpSecret, $storedSecret);
    }

    /**
     * @throws Throwable
     */
    public function testDisenrollReplay(): void
    {
        [, $canonical] = $this->makeDummyActor('replay-disenroll-example.com');
        $keypair = SecretKey::generate();

        /** @var TOTP $table */
        $table = $this->table('TOTP');
        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');

        // Add the key to the PKD first
        $config = $this->getConfig();
        $protocol = new Protocol($config);
        $this->clearOldTransaction($config);
        $latestRoot = $this->recentRoot($merkleState);
        $serverHpke = $this->config->getHPKE();
        $encapsKey = $serverHpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            $this->fail('Not a PQ Encaps Key');
        }
        $handler = new Handler();

        $addKey = new AddKey($canonical, $keypair->getPublicKey());
        $akm = new AttributeKeyMap()
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $encryptedMsg = $addKey->encrypt($akm, $latestRoot);
        $bundle = $handler->handle($encryptedMsg, $keypair, $akm, $latestRoot);
        $encryptedForServer = $handler->hpkeEncrypt(
            $bundle,
            $encapsKey,
            $serverHpke->cs,
        );
        $result = $protocol->addKey($encryptedForServer, $canonical);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();

        // Create TOTP Secret:
        $totpSecret = random_bytes(32);
        $domain = 'replay-disenroll-example.com';
        $table->saveSecret($domain, $totpSecret);

        // Prepare disenrollment request:
        $otpCurrent = self::generateTOTP($totpSecret);
        $disenrollment = [
            'actor-id' => $canonical,
            'key-id' => $result->keyID,
            'otp' => $otpCurrent,
        ];

        $message = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'current-time' => (string) time(),
            'disenrollment' => $disenrollment,
        ];
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll', 'action' => 'TOTP-Disenroll',
            'disenrollment' => (object) $disenrollment,
        ]);
        $message['signature'] = Base64UrlSafe::encodeUnpadded($keypair->sign($messageToSign));

        // Manually set last_time_step to the matching one to simulate replay
        $ts = self::verifyTOTP($totpSecret, $otpCurrent);
        $table->updateLastTimeStep($domain, $ts);

        // Dispatch the request
        $request = new ServerRequest(
            [],
            [],
            '/api/totp/disenroll',
            'POST'
        )
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($message)));
        $response = $this->sendTotpRequest($request, TotpDisenroll::class);

        // Validate the HTTP response: should be 403 Forbidden because OTP already used
        $this->assertSame(403, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertSame('TOTP code already used', $responseBody['message']);
    }
}
