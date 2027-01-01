<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Scheduled;

use FediE2EE\PKDServer\ActivityPub\{
    ActivityStream,
    WebFinger
};
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    HttpSignatureException,
    NetworkException,
    NotImplementedException
};
use FediE2EE\PKD\Crypto\HttpSignature;
use FediE2EE\PKDServer\Exceptions\{
    ActivityPubException,
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException};
use JsonException;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use FediE2EE\PKDServer\{
    Protocol,
    ServerConfig
};
use FediE2EE\PKDServer\Traits\ConfigTrait;
use GuzzleHttp\{
    Client,
    Exception\GuzzleException,
    Psr7\Request
};
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\ConstantTime\Base64;
use ParagonIE\EasyDB\EasyDB;
use ParagonIE\HPKE\HPKEException;
use PDOException;
use Psr\Http\Message\RequestInterface;
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use RangeException;
use SodiumException;
use Throwable;
use TypeError;
use function defined, hash, is_null, time;

class ASQueue
{
    use ConfigTrait;
    private const int CLAIM_SECONDS = 300;
    private EasyDB $db;
    private Client $http;
    protected ?WebFinger $webFinger = null;

    /**
     * @throws CertaintyException
     * @throws DependencyException
     * @throws SodiumException
     */
    public function __construct(?ServerConfig $config = null)
    {
        if (is_null($config)) {
            $config = $GLOBALS['pkdConfig'];
        }
        $this->config = $config;
        $this->db = $config->getDB();
        $this->http = $config->getGuzzle();
        $this->webFinger = new WebFinger($config, $this->http, $config->getCaCertFetch());
    }

    public function run(): void
    {
        $workload = $this->db->run(
            "SELECT * FROM pkd_activitystream_queue
            WHERE NOT processed AND claimed_until <= ?
            ORDER BY queueid ASC LIMIT 100",
            time()
        );
        $protocol = new Protocol($this->config);
        foreach ($workload as $queue) {
            // Another worker may have claimed this row since the SELECT.
            $until = time() + self::CLAIM_SECONDS;
            $claimed = $this->db->update(
                'pkd_activitystream_queue',
                ['claimed_until' => $until],
                ['queueid' => $queue['queueid'], 'processed' => false, 'claimed_until' => $queue['claimed_until']]
            );
            if (!$claimed) {
                continue;
            }
            try {
                $this->process($protocol, $queue, $until);
            } catch (Throwable $ex) {
                $this->config()->getLogger()->error($ex->getMessage());
                fwrite(STDERR, $ex->getMessage() . PHP_EOL);
            }
        }
    }

    /**
     * @param array<string, mixed> $queue
     *
     * @throws ActivityPubException
     * @throws CacheException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HPKEException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    private function process(Protocol $protocol, array $queue, int $until): void
    {
        $results = null;
        $rejection = null;
        $decoded = self::jsonDecodeObject($queue['message']);
        $enqueued = ActivityStream::fromDecoded($decoded);
        try {
            $results = $protocol->process($enqueued);
        } catch (ProtocolException|CryptoException|HPKEException|MLDSAInternalException|RangeException $ex) {
            if ($ex instanceof NetworkException || $ex instanceof NotImplementedException) {
                throw $ex;
            }
            if ($ex->getPrevious() instanceof PDOException || $ex->getPrevious() instanceof GuzzleException) {
                throw $ex;
            }
            $rejection = $ex;
        } finally {
            // Only the owner of this claim can finish the row, charge the sender or send a reply.
            $finished = $this->db->update(
                'pkd_activitystream_queue',
                ['processed' => true, 'successful' => !is_null($results), 'rate_limits' => null],
                ['queueid' => $queue['queueid'], 'claimed_until' => $until, 'processed' => false]
            );
        }
        if (!$finished) {
            return;
        }
        if (!is_null($results)) {
            $this->replySuccess($enqueued, $results);
            return;
        }
        if (!is_null($queue['rate_limits'])) {
            $this->recordPenalties($queue['rate_limits']);
        }
        if ($rejection instanceof ProtocolException) {
            $this->replyFailure($enqueued, $rejection);
        }
    }

    private function recordPenalties(string $identifiers): void
    {
        $limit = $this->config()->getRateLimit();
        if (!$limit->isEnabled()) {
            return;
        }
        foreach (self::jsonDecode($identifiers) as $type => $identifier) {
            if ($limit->shouldEnforce($type)) {
                $limit->recordPenalty($type, $identifier);
            }
        }
    }

    /**
     * @param array<string, mixed> $results
     *
     * @throws CacheException
     * @throws GuzzleException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws NetworkException
     * @throws SodiumException
     */
    protected function replySuccess(ActivityStream $enqueued, array $results): void
    {
        // TODO: Let this be customized.
        $message = match ($results['action']) {
            'AddKey' => 'Key added successfully.',
            'AddAuxData' => 'Auxiliary data added successfully.',
            'Checkpoint' => 'Checkpoint acknowledged.',
            'Fireproof' => 'You are now immune from BurnDown.',
            'RevokeKey' => 'Key revoked successfully.',
            'RevokeAuxData' => 'Auxiliary data revoked successfully.',
            'UndoFireproof' => 'You are no longer immune from BurnDown.',
            default => '',
        };
        if (empty($message)) {
            return;
        }

        // Append latest Merkle root
        $message .= "\nLatest Merkle Root: {$results['latest-root']}";

        $this->sendDM($enqueued->actor, $enqueued->id, [
            'content' => $message
        ]);
    }

    /**
     * @throws CacheException
     * @throws GuzzleException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws NetworkException
     * @throws SodiumException
     */
    protected function replyFailure(ActivityStream $enqueued, Throwable $ex): void
    {
        $this->sendDM($enqueued->actor, $enqueued->id, [
            'content' => defined('PKD_SERVER_DEBUG')
                ? $ex->getMessage()
                : 'An unexpected error has occurred.',
        ]);
    }

    /**
     * @param string $actor
     * @param string $inReplyTo
     * @param array<string, mixed> $object
     *
     * @throws CacheException
     * @throws CryptoException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws HttpSignatureException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    protected function sendDM(string $actor, string $inReplyTo, array $object): void
    {
        $params = $this->config()->getParams();
        // Format the object:
        $data = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'Create',
            'actor' => 'https://' . $params->hostname . '/users/' . $params->actorUsername,
            'inReplyTo' => $inReplyTo,
            'to' => [$actor],
            'object' => $object,
        ];
        $data['object']['type'] = 'Note';
        $encoded = self::jsonEncode($data);

        // Get the actor's inbox URL:
        if (is_null($this->webFinger)) {
            throw new NetworkException('WebFinger not initialized');
        }
        $actorInbox = $this->webFinger->getInboxUrl($actor);

        $request = $this->buildSignedPost($actorInbox, $encoded);
        $this->http->send($request, WebFinger::requestOptions());
    }

    /**
     * @throws CryptoException
     * @throws DependencyException
     * @throws HttpSignatureException
     * @throws MLDSAInternalException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    protected function buildSignedPost(string $inboxUrl, string $body): RequestInterface
    {
        $params = $this->config()->getParams();
        $keyId = 'https://' . $params->hostname . '/users/' . $params->actorUsername . '#main-key';

        $digest = 'sha-512=:' . Base64::encode(hash('sha512', $body, true)) . ':';
        $request = new Request(
            'POST',
            $inboxUrl,
            [
                'Accept' => 'application/activity+json',
                'Content-Type' => 'application/activity+json',
                'Content-Digest' => $digest,
            ],
            $body
        );

        $signed = (new HttpSignature())->sign(
            $this->config()->getSigningKeys()->secretKey,
            $request,
            ['@method', '@path', 'content-type', 'content-digest'],
            $keyId
        );
        if (!($signed instanceof RequestInterface)) {
            throw new TypeError('incorrect return type');
        }
        return $signed;
    }
}
