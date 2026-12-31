<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use FediE2EE\PKD\Crypto\{
    HttpSignature,
    Protocol\ProtocolPayload,
    SecretKey
};
use FediE2EE\PKDServer\{
    Interfaces\RateLimitInterface,
    Protocol,
    RateLimit\DefaultRateLimiting,
    RateLimit\Storage\Filesystem,
    Tables\TOTP,
    Tests\HttpTestTrait,
    Traits\ConfigTrait,
    Traits\TOTPTrait
};
use GuzzleHttp\Psr7\ServerRequest;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

#[CoversNothing]
class RateLimitTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;
    use TOTPTrait;

    private RateLimitInterface $original;
    private DefaultRateLimiting $limit;

    protected function setUp(): void
    {
        $this->original = $this->config()->getRateLimit();
        $this->limit = new DefaultRateLimiting(
            new Filesystem(dirname(__DIR__, 2) . '/tmp/test/rate-limiting'),
            baseDelay: 60000
        );
        $this->config()->withRateLimit($this->limit);
    }

    protected function tearDown(): void
    {
        $this->config()->withRateLimit($this->original);
    }

    private function assertSignedError(ResponseInterface $response, string $error): void
    {
        $publicKey = $this->config()->getSigningKeys()->publicKey;
        $signature = new HttpSignature();
        $this->assertTrue($signature->verifyBody($publicKey, $response));

        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame('fedi-e2ee:v1/api/error', $body['!pkd-context']);
        $this->assertSame($error, $body['error']);
    }

    private function assertThrottled(ResponseInterface $response): void
    {
        $this->assertSame(429, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/', $response->getHeaderLine('Retry-After'));
        $this->assertSignedError($response, 'rate_limited');
    }

    public function testIpAdmission(): void
    {
        $this->limit->recordPenalty('ip', '192.0.2.1/32');
        $paths = [
            '/api/revoke',
            '/api/burndown',
            '/api/totp/enroll',
            '/api/totp/disenroll',
            '/api/totp/rotate',
            '/users/pubkeydir/inbox',
        ];
        foreach ($paths as $path) {
            $request = new ServerRequest(
                'POST',
                $path,
                [],
                '',
                '1.1',
                ['REMOTE_ADDR' => '192.0.2.1']
            );
            $this->assertThrottled($this->dispatchRequest($request));
        }
    }

    public function testUnsignedInboxDeliveryDoesNotChargeTheClaimedActor(): void
    {
        $actor = 'https://example.test/users/alice';
        $request = $this->makePostRequest('/users/pubkeydir/inbox', ['actor' => $actor]);
        $response = $this->dispatchRequest($request);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSignedError($response, 'unauthorized');

        $storage = $this->limit->getStorage();
        $this->assertNull($storage->get('actor', $actor));
        $this->assertNull($storage->get('domain', 'example.test'));
        $this->assertThrottled($this->dispatchRequest($request));
    }

    public function testWrongOtpPenalizesOnlyAuthenticatedInstanceAndSource(): void
    {
        $this->truncateTables();
        $domain = 'otp.example.test';
        [, $actor] = $this->makeDummyActor($domain);
        $key = SecretKey::generate();
        $config = $this->config();
        $record = $this->addKeyForActor($actor, $key, new Protocol($config), $config);
        $secret = random_bytes(32);
        $table = new TOTP($config);
        $table->saveSecret($domain, $secret);
        $cache = $this->appCache('webfinger-public-key');
        $cache->set($cache->deriveKey($actor), $key->getPublicKey()->toString());

        $now = $config->now();
        $futureOtp = self::generateTOTP($secret, $now + 60);
        $payload = [
            '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
            'action' => 'TOTP-Disenroll',
            'disenrollment' => (object) [
                'actor-id' => $actor,
                'key-id' => $record->keyID,
                'otp' => $futureOtp,
            ],
        ];
        $input = ProtocolPayload::totpInput((object) $payload);
        $signature = $key->sign($input);
        $payload['signature'] = Base64UrlSafe::encodeUnpadded($signature);
        $payload['current-time'] = (string) $now;

        $body = json_encode($payload);
        $digest = hash('sha256', $body, true);
        $headers = [
            'Content-Type' => 'application/json',
            'Content-Digest' => 'sha-256=:' . base64_encode($digest) . ':',
        ];
        $path = '/api/totp/disenroll';
        $request = new ServerRequest('POST', $path, $headers, $body, '1.1', ['REMOTE_ADDR' => '192.0.2.2']);
        $storage = $this->limit->getStorage();

        $response = $this->dispatchRequest($request);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertNull($storage->get('domain', $domain));
        $this->assertSame(1, $storage->get('ip', '192.0.2.2/32')?->failures);
        $storage->delete('ip', '192.0.2.2/32');

        $signed = (new HttpSignature())->sign(
            $key,
            $request,
            ['@method', '@path', 'content-type', 'content-digest'],
            $actor . '#http'
        );
        $response = $this->dispatchRequest($signed);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame($secret, $table->getSecretByDomain($domain));
        $this->assertSame(1, $storage->get('ip', '192.0.2.2/32')?->failures);
        $this->assertSame(1, $storage->get('domain', $domain)?->failures);
        $this->assertThrottled($this->dispatchRequest($signed));

        // Allow the next attempt without waiting out the penalty or resetting its count.
        foreach (['ip' => '192.0.2.2/32', 'domain' => $domain] as $type => $id) {
            $counter = $storage->get($type, $id);
            $lastFailure = $counter->getLastFailTime()->modify('-61 seconds');
            $storage->set($type, $id, $counter->withLastFailTime($lastFailure));
        }
        $response = $this->dispatchRequest($signed);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(2, $storage->get('ip', '192.0.2.2/32')?->failures);
        $this->assertSame(2, $storage->get('domain', $domain)?->failures);

        $other = new ServerRequest('POST', $path, [], $body, '1.1', ['REMOTE_ADDR' => '192.0.2.3']);
        $this->assertThrottled($this->dispatchRequest($other));

        $unrelated = $this->makePostRequest($path, [
            'actor' => $actor,
            'disenrollment' => ['actor-id' => 'https://other.example.test/users/other'],
        ]);
        $response = $this->dispatchRequest($unrelated);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertNull($storage->get('domain', 'other.example.test'));
        $this->assertSame(2, $storage->get('domain', $domain)?->failures);
    }
}
