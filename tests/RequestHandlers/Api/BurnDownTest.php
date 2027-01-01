<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use DateTimeImmutable;
use FediE2EE\PKD\Crypto\{
    ActivityPub\WebFinger as CryptoWebFinger,
    AttributeEncryption\AttributeKeyMap,
    HttpSignature,
    Protocol\Handler,
    SecretKey,
    SymmetricKey
};
use FediE2EE\PKD\Crypto\Protocol\Actions\{
    AddKey,
    BurnDown as BurnDownAction
};
use FediE2EE\PKDServer\{
    AppCache,
    Math,
    Meta\Params,
    Protocol,
    RequestHandlers\Api\BurnDown,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait
};
use FediE2EE\PKDServer\ActivityPub\{
    ActivityStream,
    WebFinger
};
use FediE2EE\PKDServer\Dependency\{
    EasyDBHandler,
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
use GuzzleHttp\Psr7\{
    Response,
    ServerRequest
};
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use Throwable;

#[CoversClass(BurnDown::class)]
#[UsesClass(ActivityStream::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(EasyDBHandler::class)]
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
#[UsesClass(TOTP::class)]
#[UsesClass(Actor::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(Peer::class)]
#[UsesClass(Params::class)]
#[UsesClass(SigningKeys::class)]
class BurnDownTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;
    use TOTPTrait;

    /**
     * @throws Throwable
     */
    public function testHandle(): void
    {
        $this->assertSuccessfulBurnDownRequest(
            SecretKey::generate(),
            SecretKey::generate()
        );
    }

    /**
     * @throws Throwable
     */
    public function testHandleAllowsEd25519HttpSignature(): void
    {
        $this->assertSuccessfulBurnDownRequest(
            SecretKey::generate(),
            SecretKey::generate('ed25519')
        );
    }

    /**
     * @throws Throwable
     */
    private function assertSuccessfulBurnDownRequest(
        SecretKey $operatorProtocolKey,
        SecretKey $httpSignatureKey
    ): void {
        // Create two actors on the SAME domain: one to burn down, one as operator
        // Per spec, BurnDown must be from an operator on the same instance as the target
        [$actorHandle, $canonActor] = $this->makeDummyActor('text-burndown.example.com');
        [$operatorHandle, $canonOperator] = $this->makeDummyActor('text-burndown.example.com');

        $actorKey = SecretKey::generate();

        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $this->truncateTables();

        $protocol = new Protocol($config);

        /** @var MerkleState $merkleState */
        $merkleState = $this->table('MerkleState');
        $serverHpke = $config->getHPKE();
        /** @var EncapsKey $encapsKey */
        $encapsKey = $serverHpke->encapsKey;
        $handler = new Handler();

        $this->assertNotInTransaction();
        // 1. Add key for the actor (victim)
        $latestRoot1 = $this->recentRoot($merkleState);
        $addKey1 = new AddKey($canonActor, $actorKey->getPublicKey());
        $akm1 = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle1 = $handler->handle($addKey1->encrypt($akm1, $latestRoot1), $actorKey, $akm1, $latestRoot1);
        $encrypted1 = $handler->hpkeEncrypt($bundle1, $encapsKey, $serverHpke->cs);
        $protocol->addKey($encrypted1, $canonActor);
        $this->assertNotInTransaction();

        // 2. Add key for the operator
        $latestRoot2 = $merkleState->getLatestRoot();
        $addKey2 = new AddKey($canonOperator, $operatorProtocolKey->getPublicKey());
        $akm2 = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('public-key', SymmetricKey::generate());
        $bundle2 = $handler->handle(
            $addKey2->encrypt($akm2, $latestRoot2),
            $operatorProtocolKey,
            $akm2,
            $latestRoot2
        );
        $encrypted2 = $handler->hpkeEncrypt($bundle2, $encapsKey, $serverHpke->cs);
        $protocol->addKey($encrypted2, $canonOperator);
        $this->assertNotInTransaction();

        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonActor));
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonOperator));

        // 3. Create BurnDown message (plaintext, not HPKE encrypted)
        // Note: BurnDownAction expects actor handles (with @), not canonical URLs
        // Set up mock WebFinger for the pkd-crypto Handler to resolve actor handles
        Handler::setWebFinger(
            new CryptoWebFinger($this->getMockClient([
                new Response(200, ['Content-Type' => 'application/jrd+json'], json_encode([
                    'subject' => "acct:{$actorHandle}",
                    'links' => [[
                        'rel' => 'self',
                        'type' => 'application/activity+json',
                        'href' => $canonActor
                    ]]
                ])),
                new Response(200, ['Content-Type' => 'application/jrd+json'], json_encode([
                    'subject' => "acct:{$operatorHandle}",
                    'links' => [[
                        'rel' => 'self',
                        'type' => 'application/activity+json',
                        'href' => $canonOperator
                    ]]
                ]))
            ]))
        );

        $totpSecret = random_bytes(20);
        /** @var TOTP $totpTable */
        $totpTable = $this->table('TOTP');
        $totpTable->saveSecret('text-burndown.example.com', $totpSecret);

        $latestRoot3 = $merkleState->getLatestRoot();
        // Note: BurnDownAction canonicalizes actor but NOT operator, so operator must be canonical URL
        $otp = self::generateTOTP($totpSecret);
        $now = (new DateTimeImmutable('NOW'));
        $burnDown = new BurnDownAction($actorHandle, $canonOperator, $now, $otp);
        $akm3 = (new AttributeKeyMap())
            ->addKey('actor', SymmetricKey::generate())
            ->addKey('operator', SymmetricKey::generate());
        $bundle3 = $handler->handle(
            $burnDown->encrypt($akm3, $latestRoot3),
            $operatorProtocolKey,
            $akm3,
            $latestRoot3
        );

        // OTP is a top-level Bundle field (not part of the signed/encrypted message)
        $bundleData = json_decode($bundle3->toJson(), true);
        $otp = self::generateTOTP($totpSecret);
        $bundleData['otp'] = $otp;
        $bundleJson = json_encode($bundleData, JSON_UNESCAPED_SLASHES);

        // 4. Create ActivityStream wrapper (direct message format)
        $activityStream = $this->createActivityStream($canonOperator, $bundleJson);

        // 5. Create and sign the HTTP request
        $request = $this->createSignedRequest(
            '/api/burndown',
            $activityStream,
            $httpSignatureKey,
            $canonOperator . '#main-key'
        );

        // 6. Create WebFinger mock for HTTP signature verification (JRD + Actor fetch)
        // Note: explicitOuterActorCheck doesn't need WebFinger since operator is already canonical
        $webFinger = new WebFinger($config, $this->getMockClient([
            // HTTP signature verification: JRD lookup for operator
            // HTTP signature verification: Actor fetch with public key
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => $canonOperator,
                'type' => 'Person',
                'publicKey' => [
                    'id' => $canonOperator . '#main-key',
                    'owner' => $canonOperator,
                    'publicKeyPem' => $httpSignatureKey->getPublicKey()->encodePem()
                ]
            ]))
        ]));

        // 7. Instantiate handler and inject dependencies
        $reflector = new ReflectionClass(BurnDown::class);
        $burnDownHandler = $reflector->newInstanceWithoutConstructor();
        $burnDownHandler->injectConfig($config);
        $burnDownHandler->setWebFinger($webFinger);
        $constructor = $reflector->getConstructor();
        if ($constructor) {
            $constructor->invoke($burnDownHandler);
        }

        // Also set WebFinger on the Protocol and PublicKeys table (they share the same mock)
        $protocolProp = $reflector->getProperty('protocol');
        $protocol = $protocolProp->getValue($burnDownHandler);
        $protocol->setWebFinger($webFinger);
        $pkTable->setWebFinger($webFinger);

        // 8. Handle request and verify response
        $response = $burnDownHandler->handle($request);
        $this->assertSame(200, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('fedi-e2ee:v1/api/burndown', $body['!pkd-context']);
        // Verify time field is present and is a string
        $this->assertArrayHasKey('time', $body);
        $this->assertIsString($body['time']);
        $this->assertTrue($body['status']);

        // 9. Verify actor's keys were burned
        $this->assertCount(0, $pkTable->getPublicKeysFor($canonActor));
        $this->assertCount(1, $pkTable->getPublicKeysFor($canonOperator));
        $this->assertNotInTransaction();

        // Clean up for test isolation
        $this->clearMerkleStateLock();
        Handler::setWebFinger(new CryptoWebFinger($this->getMockClient()));
    }

    /**
     * Test that invalid HTTP signature returns false status.
     *
     * @throws Throwable
     */
    public function testHandleInvalidSignature(): void
    {
        [, $canonOperator] = $this->makeDummyActor('operator.example.com');
        $operatorKey = SecretKey::generate();
        $wrongKey = SecretKey::generate(); // Different key to invalidate signature

        $config = $this->getConfig();
        $this->clearOldTransaction($config);

        // Create a minimal ActivityStream message
        $activityStream = $this->createActivityStream($canonOperator, '{"test": "data"}');

        // Sign with the wrong key (signature will be invalid)
        $request = $this->createSignedRequest(
            '/api/burndown',
            $activityStream,
            $wrongKey, // Wrong key!
            $canonOperator . '#main-key'
        );

        // Mock WebFinger to return the CORRECT public key (which won't match the signature)
        $webFinger = new WebFinger($config, $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => $canonOperator,
                'type' => 'Person',
                'publicKey' => [
                    'id' => $canonOperator . '#main-key',
                    'owner' => $canonOperator,
                    'publicKeyPem' => $operatorKey->getPublicKey()->encodePem() // Correct key
                ]
            ]))
        ]));

        // Instantiate handler
        $burnDownHandler = $this->instantiateHandler(BurnDown::class, $config, $webFinger);

        // Handle request - should fail signature verification
        $this->clearOldTransaction($config);
        $response = $burnDownHandler->handle($request);
        $this->assertSame(401, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertSame('unauthorized', $body['error']);

        $this->clearMerkleStateLock();
    }

    /**
     * Create an ActivityStream direct message containing protocol content.
     *
     * @throws Throwable
     */
    private function createActivityStream(string $actor, string $protocolContent): string
    {
        return json_encode([
            '!pkd-context' => 'fedi-e2ee:v1-plaintext-message',
            'actor' => $actor,
            'message' => $protocolContent,
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Create an HTTP request with valid RFC 9421 signature.
     *
     * @throws Throwable
     */
    private function createSignedRequest(
        string $uri,
        string $body,
        SecretKey $signingKey,
        string $keyId
    ): ServerRequestInterface {
        $request = new ServerRequest(
            'POST',
            $uri,
            [
                'Content-Type' => 'application/json',
                'Content-Digest' => 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':',
                'Date' => gmdate('D, d M Y H:i:s') . ' GMT'
            ],
            $body
        );

        $signer = new HttpSignature();
        $signed = $signer->sign(
            $signingKey,
            $request,
            ['@method', '@path', 'content-type', 'date', 'content-digest'],
            $keyId
        );
        assert($signed instanceof ServerRequestInterface);
        return $signed;
    }
}
