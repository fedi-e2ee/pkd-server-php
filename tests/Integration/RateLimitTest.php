<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use FediE2EE\PKD\Crypto\{
    HttpSignature,
    Protocol\ProtocolPayload,
    Revocation,
    SecretKey
};
use FediE2EE\PKDServer\{
    Interfaces\RateLimitInterface,
    Protocol,
    RateLimit\DefaultRateLimiting,
    RateLimit\Storage\Filesystem,
    Scheduled\ASQueue,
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
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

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

    /**
     * @throws Throwable
     */
    private function signedInboxRequest(string $actor, string $content): ServerRequest
    {
        $key = SecretKey::generate();
        $cache = $this->appCache('webfinger-public-key');
        $cache->set($cache->deriveKey($actor), $key->getPublicKey()->toString());

        $body = json_encode([
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'id' => $actor . '/messages/1',
            'actor' => $actor,
            'object' => [
                'type' => 'Note',
                'to' => ['https://localhost/users/pubkeydir'],
                'content' => $content,
            ],
        ]);
        $digest = hash('sha256', $body, true);
        $headers = [
            'Content-Type' => 'application/activity+json',
            'Content-Digest' => 'sha-256=:' . base64_encode($digest) . ':',
        ];
        $request = new ServerRequest('POST', '/users/pubkeydir/inbox', $headers, $body, '1.1', [
            'REMOTE_ADDR' => '192.0.2.5',
        ]);
        $resp = (new HttpSignature())->sign(
            $key,
            $request,
            ['@method', '@path', 'content-type', 'content-digest'],
            $actor . '#http'
        );
        if (!($resp instanceof ServerRequestInterface)) {
            $this->fail('type error');
        }
        return $resp;
    }

    /**
     * @throws Throwable
     */
    public function testRejectedInboxMessagePenalizesVerifiedSenderOnce(): void
    {
        $this->truncateTables();
        $actor = 'https://queue.example.test/users/alice';
        $request = $this->signedInboxRequest($actor, '{');
        $response = $this->dispatchRequest($request);
        $this->assertSame(202, $response->getStatusCode());
        $storage = $this->limit->getStorage();
        $this->assertNull($storage->get('ip', '192.0.2.5/32'));

        $db = $this->config()->getDb();
        $db->run('UPDATE pkd_activitystream_queue SET claimed_until = ?', time() + 60);
        (new ASQueue($this->config()))->run();
        $this->assertNull($storage->get('actor', $actor));

        // A replacement worker can recover an expired claim, but cannot charge it again.
        $db->run('UPDATE pkd_activitystream_queue SET claimed_until = ?', time() - 1);
        (new ASQueue($this->config()))->run();
        (new ASQueue($this->config()))->run();
        $this->assertTrue($db->exists(
            'SELECT 1 FROM pkd_activitystream_queue WHERE processed AND NOT successful AND rate_limits IS NULL'
        ));
        $this->assertSame(1, $storage->get('ip', '192.0.2.5/32')?->failures);
        $this->assertSame(1, $storage->get('actor', $actor)?->failures);
        $this->assertSame(1, $storage->get('domain', 'queue.example.test')?->failures);
        $this->assertThrottled($this->dispatchRequest($request));
        $storage->delete('ip', '192.0.2.5/32');
        $this->assertThrottled($this->dispatchRequest($request));

        $hpke = $this->config()->getHPKE();
        $other = 'https://other.example.test/users/bob';
        $request = $this->signedInboxRequest($other, json_encode([
            '!pkd-context' => 'fedi-e2ee:v1-encrypted-message',
            'actor' => $other,
            'hpke-ciphersuite' => $hpke->suite(),
            'hpke-key-id' => $hpke->keyId(),
            'encrypted-message' => 'hpke:AAAA',
        ]));
        $this->assertSame(202, $this->dispatchRequest($request)->getStatusCode());
        (new ASQueue($this->config()))->run();
        $this->assertSame(1, $storage->get('actor', $other)?->failures);
        $this->assertSame(1, $storage->get('actor', $actor)?->failures);
    }

    /**
     * @throws Throwable
     */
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

    /**
     * @throws Throwable
     */
    public function testInvalidRevocationPenalizesSource(): void
    {
        $this->truncateTables();
        $revocation = new Revocation();
        $token = $revocation->revokeThirdParty(SecretKey::generate());
        [, $signed, $signature] = $revocation->decode($token);
        $signature[0] = $signature[0] ^ "\x01";
        $invalid = Base64UrlSafe::encodeUnpadded($signed . $signature);
        $signature[-1] = "\xff";
        $malformed = Base64UrlSafe::encodeUnpadded($signed . $signature);
        $db = $this->config()->getDb();
        $storage = $this->limit->getStorage();
        $body = [
            '!pkd-context' => 'fedi-e2ee:v1/api/revoke',
            'current-time' => (string) time(),
        ];
        foreach ([$invalid, $malformed, substr($token, 0, -4)] as $badToken) {
            $body['revocation-token'] = $badToken;
            $request = new ServerRequest('POST', '/api/revoke', [], json_encode($body), '1.1', [
                'REMOTE_ADDR' => '192.0.2.4',
            ]);
            $response = $this->dispatchRequest($request);
            $this->assertSame(204, $response->getStatusCode());
            $this->assertSame('', (string) $response->getBody());
            $key = $this->config()->getSigningKeys()->publicKey;
            $this->assertTrue((new HttpSignature())->verifyBody($key, $response));
            $this->assertSame(1, $storage->get('ip', '192.0.2.4/32')?->failures);
            $this->assertThrottled($this->dispatchRequest($request));
            $storage->delete('ip', '192.0.2.4/32');
        }
        $this->assertSame(0, (int) $db->cell('SELECT COUNT(*) FROM pkd_merkle_leaves'));

        $body['revocation-token'] = $token;
        $request = $this->makePostRequest('/api/revoke', $body);
        $this->assertSame(200, $this->dispatchRequest($request)->getStatusCode());
        $this->assertSame(200, $this->dispatchRequest($request)->getStatusCode());
        $this->assertNull($storage->get('ip', $this->limit->getRequestSubnet($request)));
        $this->assertSame(1, (int) $db->cell('SELECT COUNT(*) FROM pkd_merkle_leaves'));
    }

    /**
     * @throws Throwable
     */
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
