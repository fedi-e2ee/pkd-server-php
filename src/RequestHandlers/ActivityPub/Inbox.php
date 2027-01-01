<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\ActivityPub;

use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    HttpSignatureException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    Interfaces\LimitingHandlerInterface,
    Interfaces\RateLimitInterface,
    Meta\Route,
    Tables\ActivityStreamQueue,
    Traits\ActivityStreamsTrait,
    Traits\ReqTrait
};
use FediE2EE\PKDServer\Exceptions\{
    ActivityPubException,
    CacheException,
    DependencyException,
    FetchException,
    TableException
};
use JsonException as BaseJsonException;
use Override;
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use Psr\Http\Message\{
    ServerRequestInterface,
    ResponseInterface
};
use SodiumException;
use function defined, is_null;

class Inbox implements RequestHandlerInterface, LimitingHandlerInterface
{
    use ActivityStreamsTrait;
    use ReqTrait;

    protected ActivityStreamQueue $asq;

    /**
     * @throws TableException
     * @throws DependencyException
     * @throws CacheException
     */
    public function __construct()
    {
        $asq = $this->table('ActivityStreamQueue');
        if (!($asq instanceof ActivityStreamQueue)) {
            throw new DependencyException('table() did not return ActivityStreamQueue');
        }
        $this->asq = $asq;
    }

    /**
     * @throws BaseJsonException
     * @throws CertaintyException
     * @throws CryptoException
     * @throws DependencyException
     * @throws InvalidArgumentException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    #[Route("/users/{user_id}/inbox")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // This endpoint just enqueues the message to be processed by the cron job.
        try {
            $as = $this->getVerifiedStream($request);
            $limit = $request->getAttribute(RateLimitInterface::class);
            $identifiers = [];
            if ($limit instanceof RateLimitInterface) {
                $identifiers['ip'] = $limit->getRequestSubnet($request);
                $identifiers['actor'] = $as->actor;
                $domain = $limit->getRequestDomain($request);
                if (!is_null($domain)) {
                    $identifiers['domain'] = $domain;
                }
            }
            $queueId = $this->asq->insert($as, $identifiers);
            if (is_null($queueId)) {
                return $this->error('Inbox queue is full', 503);
            }
            if (defined('PKD_SERVER_DEBUG')) {
                return $this->json(['queue_id' => $queueId], 202);
            }
            return $this->json([], 202);
        } catch (FetchException $ex) {
            $this->config()->getLogger()->error($ex->getMessage(), $ex->getTrace());
            return $this->error('Failed to verify message origin', 401);
        } catch (HttpSignatureException $ex) {
            $this->config()->getLogger()->error($ex->getMessage(), $ex->getTrace());
            return $this->error('HTTP Signature verification failed', 401);
        } catch (ActivityPubException $ex) {
            return $this->error($ex->getMessage());
        }
    }

    #[Override]
    public function getEnabledRateLimits(): array
    {
        return ['ip', 'actor', 'domain'];
    }
}
