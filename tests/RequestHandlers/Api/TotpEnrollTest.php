<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    SecretKey,
    SymmetricKey,
    UtilTrait
};
use FediE2EE\PKD\Crypto\Protocol\{
    Actions\AddKey,
    Handler,
    HPKEAdapter,
    ProtocolPayload
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    Math,
    Meta\Params,
    Middleware\RateLimitMiddleware,
    Protocol,
    RateLimit\DefaultRateLimiting,
    RequestHandlers\Api\TotpEnroll,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait
};
use FediE2EE\PKDServer\Dependency\{
    EasyDBHandler,
    HPKE,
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
use PHPUnit\Framework\Attributes\{
    CoversClass,
    DataProvider,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(TotpEnroll::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(EasyDBHandler::class)]
#[UsesClass(HPKE::class)]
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
class TotpEnrollTest extends TestCase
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
            TotpEnroll::class,
            'enroll',
            'enrollment',
            [
                'otp-current' => 'example',
                'otp-previous' => 'example',
                'totp-secret' => 'example',
            ]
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
        [, $canonical] = $this->makeDummyActor('enroll-example.com');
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
        $keyId = $result->keyID;

        // Generate TOTP secret and codes
        $totpSecret = random_bytes(32);
        $otpCurrent = self::generateTOTP($totpSecret);
        $otpPrevious = self::generateTOTP($totpSecret, time() - 30);

        // Encrypt the TOTP secret for the server
        $hpke = $this->config->getHPKE();
        $encryptedSecret = new HPKEAdapter($hpke->cs)->seal(
            $hpke->getEncapsKey(),
            $totpSecret
        );
        $encodedSecret = $encryptedSecret;

        // Prepare enrollment request
        $enrollment = [
            'actor-id' => $canonical,
            'key-id' => $keyId,
            'current-time' => (string) time(),
            'otp-current' => $otpCurrent,
            'otp-previous' => $otpPrevious,
            'totp-secret' => $encodedSecret,
        ];
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll', 'action' => 'TOTP-Enroll',
            'enrollment' => (object) $enrollment,
        ]);
        $signature = $keypair->sign($messageToSign);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => $enrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($signature)
        ];

        // Dispatch the request
        $request = new ServerRequest(
            [],
            [],
            '/api/totp/enroll',
            'POST'
        )
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        // Assertions
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertTrue($responseBody['success']);
        // Verify response format includes !pkd-context
        $this->assertSame('fedi-e2ee:v1/api/totp/enroll', $responseBody['!pkd-context']);
        $this->assertArrayHasKey('time', $responseBody);
        $this->assertIsString($responseBody['time']);

        // Verify secret was stored correctly
        /** @var TOTP $totpTable */
        $totpTable = $this->table('TOTP');
        // $domain = parse_url($canonical)['host'];
        $domain = 'enroll-example.com';
        $storedSecret = $totpTable->getSecretByDomain($domain);

        $this->assertNotNull($storedSecret);
        $this->assertSame($totpSecret, $storedSecret);
        $this->assertNotInTransaction();
    }

    /**
     * Test that missing actor-id returns error.
     *
     * @throws Throwable
     */
    public function testMissingActorId(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => [
                // actor-id is missing
                'key-id' => 'some-key-id',
                'otp-current' => '12345678',
                'otp-previous' => '87654321',
                'totp-secret' => 'ABCDEFGH',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $responseBody);
    }

    /**
     * Test that missing key-id returns error.
     *
     * @throws Throwable
     */
    public function testMissingKeyId(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => [
                'actor-id' => 'https://example.com/users/test',
                // key-id is missing
                'otp-current' => '12345678',
                'otp-previous' => '87654321',
                'totp-secret' => 'ABCDEFGH',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing otp-current returns error.
     *
     * @throws Throwable
     */
    public function testMissingOtpCurrent(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                // otp-current is missing
                'otp-previous' => '87654321',
                'totp-secret' => 'ABCDEFGH',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing otp-previous returns error.
     *
     * @throws Throwable
     */
    public function testMissingOtpPrevious(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp-current' => '12345678',
                // otp-previous is missing
                'totp-secret' => 'ABCDEFGH',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing totp-secret returns error.
     *
     * @throws Throwable
     */
    public function testMissingTotpSecret(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp-current' => '12345678',
                'otp-previous' => '87654321',
                // totp-secret is missing
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing action returns error.
     *
     * @throws Throwable
     */
    public function testMissingAction(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            // action is missing
            'current-time' => (string) time(),
            'enrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp-current' => '12345678',
                'otp-previous' => '87654321',
                'totp-secret' => 'ABCDEFGH',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing current-time returns error.
     *
     * @throws Throwable
     */
    public function testMissingCurrentTime(): void
    {
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            // current-time is missing
            'enrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp-current' => '12345678',
                'otp-previous' => '87654321',
                'totp-secret' => 'ABCDEFGH',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that missing !pkd-context returns error.
     *
     * @throws Throwable
     */
    public function testMissingPkdContext(): void
    {
        $body = [
            // !pkd-context is missing
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => [
                'actor-id' => 'https://example.com/users/test',
                'key-id' => 'some-key-id',
                'otp-current' => '12345678',
                'otp-previous' => '87654321',
                'totp-secret' => 'ABCDEFGH',
            ],
            'signature' => 'fake-signature'
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * Test that invalid JSON returns error.
     *
     * @throws Throwable
     */
    public function testInvalidJson(): void
    {
        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream('not valid json'));
        $this->clearOldTransaction($this->config);
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $responseBody);
    }

    /**
     * Test that stale timestamp returns error.
     *
     * @throws Throwable
     */
    public function testStaleTimestamp(): void
    {
        [, $canonical] = $this->makeDummyActor('stale-enroll.com');
        $keypair = SecretKey::generate();

        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);

        $result = $this->addKeyForActor($canonical, $keypair, $protocol, $config);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $keyId = $result->keyID;

        $totpSecret = random_bytes(32);
        $otpCurrent = self::generateTOTP($totpSecret);
        $otpPrevious = self::generateTOTP($totpSecret, time() - 30);

        $hpke = $this->config->getHPKE();
        $encryptedSecret = new HPKEAdapter($hpke->cs)->seal(
            $hpke->getEncapsKey(),
            $totpSecret
        );
        $encodedSecret = $encryptedSecret;

        // Use a stale timestamp (1 hour ago)
        $staleTime = (string) (time() - 3600);

        $enrollment = [
            'actor-id' => $canonical,
            'key-id' => $keyId,
            'current-time' => $staleTime,
            'otp-current' => $otpCurrent,
            'otp-previous' => $otpPrevious,
            'totp-secret' => $encodedSecret,
        ];
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll', 'action' => 'TOTP-Enroll',
            'enrollment' => (object) $enrollment,
        ]);
        $signature = $keypair->sign($messageToSign);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => $staleTime,
            'enrollment' => $enrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($signature)
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(400, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $responseBody);
        $this->assertStringContainsString('stale', strtolower($responseBody['message']));
    }

    /**
     * Test that invalid signature returns error.
     *
     * @throws Throwable
     */
    public function testInvalidSignature(): void
    {
        [, $canonical] = $this->makeDummyActor('invalid-sig-enroll.com');
        $keypair = SecretKey::generate();

        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);

        $this->assertNotInTransaction();
        $result = $this->addKeyForActor($canonical, $keypair, $protocol, $config);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $keyId = $result->keyID;

        $totpSecret = random_bytes(32);
        $otpCurrent = self::generateTOTP($totpSecret);
        $otpPrevious = self::generateTOTP($totpSecret, time() - 30);

        $hpke = $this->config->getHPKE();
        $encryptedSecret = new HPKEAdapter($hpke->cs)->seal(
            $hpke->getEncapsKey(),
            $totpSecret
        );
        $encodedSecret = $encryptedSecret;

        $enrollment = [
            'actor-id' => $canonical,
            'key-id' => $keyId,
            'current-time' => (string) time(),
            'otp-current' => $otpCurrent,
            'otp-previous' => $otpPrevious,
            'totp-secret' => $encodedSecret,
        ];

        // Use a different key to create an invalid signature
        $wrongKey = SecretKey::generate();
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll', 'action' => 'TOTP-Enroll',
            'enrollment' => (object) $enrollment,
        ]);
        $invalidSignature = $wrongKey->sign($messageToSign);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => $enrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($invalidSignature)
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));

        $response = $this->sendTotpRequest($request, TotpEnroll::class);
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertArrayHasKey('error', $body);
        $this->assertSame('Invalid signature', $body['message']);
    }

    /**
     * Test that invalid TOTP codes return 406 error.
     *
     * @throws Throwable
     */
    public function testInvalidTotpCodes(): void
    {
        [, $canonical] = $this->makeDummyActor('invalid-totp-enroll.com');
        $keypair = SecretKey::generate();

        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);

        $result = $this->addKeyForActor($canonical, $keypair, $protocol, $config);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $keyId = $result->keyID;

        $totpSecret = random_bytes(32);
        // Use wrong OTP codes
        $wrongOtpCurrent = '00000000';
        $wrongOtpPrevious = '00000000';

        $hpke = $this->config->getHPKE();
        $encryptedSecret = new HPKEAdapter($hpke->cs)->seal(
            $hpke->getEncapsKey(),
            $totpSecret
        );
        $encodedSecret = $encryptedSecret;

        $enrollment = [
            'actor-id' => $canonical,
            'key-id' => $keyId,
            'current-time' => (string) time(),
            'otp-current' => $wrongOtpCurrent,
            'otp-previous' => $wrongOtpPrevious,
            'totp-secret' => $encodedSecret,
        ];
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll', 'action' => 'TOTP-Enroll',
            'enrollment' => (object) $enrollment,
        ]);
        $signature = $keypair->sign($messageToSign);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => (string) time(),
            'enrollment' => $enrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($signature)
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame(406, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertArrayHasKey('error', $responseBody);
    }

    /**
     * @throws Throwable
     */
    public function testInvalidTotpCodesIndividually(): void
    {
        [, $canonical] = $this->makeDummyActor('invalid-totp-enroll-2.com');
        $keypair = SecretKey::generate();

        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);

        $this->assertNotInTransaction();
        $result = $this->addKeyForActor($canonical, $keypair, $protocol, $config);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $keyId = $result->keyID;

        $totpSecret = random_bytes(32);
        $otpCurrent = self::generateTOTP($totpSecret);
        $otpPrevious = self::generateTOTP($totpSecret, time() - 30);

        $hpke = $this->config->getHPKE();
        $encryptedSecret = new HPKEAdapter($hpke->cs)->seal(
            $hpke->getEncapsKey(),
            $totpSecret
        );
        $encodedSecret = $encryptedSecret;

        // Case 1: otp-current is invalid
        $enrollment = [
            'actor-id' => $canonical,
            'key-id' => $keyId,
            'current-time' => (string) time(),
            'otp-current' => '00000000', // INVALID
            'otp-previous' => $otpPrevious,
            'totp-secret' => $encodedSecret,
        ];
        $this->executeEnrollAndAssertError(
            $keypair,
            $enrollment,
            406,
            'Invalid TOTP codes'
        );

        // Case 2: otp-previous is invalid
        $enrollment = [
            'actor-id' => $canonical,
            'key-id' => $keyId,
            'current-time' => (string) time(),
            'otp-current' => $otpCurrent,
            'otp-previous' => '00000000', // INVALID
            'totp-secret' => $encodedSecret,
        ];
        $this->executeEnrollAndAssertError(
            $keypair,
            $enrollment,
            406,
            'Invalid TOTP codes'
        );
    }

    /**
     * @throws Throwable
     */
    private function executeEnrollAndAssertError(
        SecretKey $sk,
        array $enrollment,
        int $expectedStatus,
        string $expectedError
    ): void {
        $messageToSign = ProtocolPayload::totpInput((object) [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll', 'action' => 'TOTP-Enroll',
            'enrollment' => (object) $enrollment,
        ]);
        $signature = $sk->sign($messageToSign);

        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
            'action' => 'TOTP-Enroll',
            'current-time' => $enrollment['current-time'],
            'enrollment' => $enrollment,
            'signature' => Base64UrlSafe::encodeUnpadded($signature)
        ];

        $request = new ServerRequest([], [], '/api/totp/enroll', 'POST')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(new StreamFactory()->createStream(json_encode($body)));
        $response = $this->sendTotpRequest($request, TotpEnroll::class);

        $this->assertSame($expectedStatus, $response->getStatusCode());
        $responseBody = json_decode((string) $response->getBody(), true);
        $this->assertSame($expectedError, $responseBody['message']);
    }

    public static function deletedKeysProvider(): array
    {
        return [
            [[
                '!pkd-context' => '',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Enroll',
                'enrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp-current' => '12345678',
                    'otp-previous' => '00000000',
                    'totp-secret' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'current-time' => '',
                'action' => 'TOTP-Enroll',
                'enrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp-current' => '12345678',
                    'otp-previous' => '00000000',
                    'totp-secret' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'current-time' => (string)(time()),
                'action' => '',
                'enrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp-current' => '12345678',
                    'otp-previous' => '00000000',
                    'totp-secret' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Enroll',
                'enrollment' => [
                    'actor-id' => '',
                    'key-id' => 'test',
                    'otp-current' => '12345678',
                    'otp-previous' => '00000000',
                    'totp-secret' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Enroll',
                'enrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => '',
                    'otp-current' => '12345678',
                    'otp-previous' => '00000000',
                    'totp-secret' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Enroll',
                'enrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp-current' => '',
                    'otp-previous' => '00000000',
                    'totp-secret' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Enroll',
                'enrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp-current' => '12345678',
                    'otp-previous' => '',
                    'totp-secret' => '12345678',
                ]
            ]], [[
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'current-time' => (string)(time()),
                'action' => 'TOTP-Enroll',
                'enrollment' => [
                    'actor-id' => 'https://example.com/users/alice',
                    'key-id' => 'test',
                    'otp-current' => '12345678',
                    'otp-previous' => '00000000',
                    'totp-secret' => '',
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
        $request = $this->makePostRequest('/api/totp/enroll', $data);
        $response = $this->sendTotpRequest($request, TotpEnroll::class);
        $this->assertSame(400, $response->getStatusCode());
        $body = $response->getBody()->getContents();
        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('error', $decoded);
        $this->assertSame('Missing required fields', $decoded['message']);
    }

    /**
     * @throws Throwable
     */
    public function testEnrollNonIncreasingCodes(): void
    {
        [, $canonical] = $this->makeDummyActor('non-increasing-enroll.com');
        $keypair = SecretKey::generate();

        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $protocol = new Protocol($config);

        $result = $this->addKeyForActor($canonical, $keypair, $protocol, $config);
        $this->assertNotInTransaction();
        $this->ensureMerkleStateUnlocked();
        $keyId = $result->keyID;

        $totpSecret = random_bytes(32);
        $otpCurrent = self::generateTOTP($totpSecret);
        // Use SAME code for both
        $otpPrevious = $otpCurrent;

        $hpke = $this->config->getHPKE();
        $encryptedSecret = (new HPKEAdapter($hpke->cs))->seal(
            $hpke->getEncapsKey(),
            $totpSecret
        );
        $encodedSecret = $encryptedSecret;

        $enrollment = [
            'actor-id' => $canonical,
            'key-id' => $keyId,
            'current-time' => (string) time(),
            'otp-current' => $otpCurrent,
            'otp-previous' => $otpPrevious,
            'totp-secret' => $encodedSecret,
        ];

        $this->executeEnrollAndAssertError(
            $keypair,
            $enrollment,
            406,
            'TOTP codes must be increasing'
        );
    }
}
