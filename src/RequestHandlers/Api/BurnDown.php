<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    HttpSignatureException,
    NotImplementedException
};
use FediE2EE\PKDServer\Exceptions\{
    ActivityPubException,
    CacheException,
    ConcurrentException,
    DependencyException,
    FetchException,
    InvalidTotpException,
    ProtocolException,
    TableException
};
use DateMalformedStringException;
use FediE2EE\PKD\Crypto\HttpSignature;
use FediE2EE\PKD\Crypto\Protocol\CanonicalJson;
use FediE2EE\PKDServer\{
    Interfaces\LimitingHandlerInterface,
    Meta\Route,
    Protocol
};
use FediE2EE\PKDServer\Traits\{
    ActivityStreamsTrait,
    ReqTrait
};
use JsonException as BaseJsonException;
use Override;
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\HPKE\HPKEException;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;

class BurnDown implements RequestHandlerInterface, LimitingHandlerInterface
{
    use ActivityStreamsTrait;
    use ReqTrait;

    protected Protocol $protocol;

    /**
     * @throws DependencyException
     */
    public function __construct()
    {
        $this->protocol = new Protocol($this->config());
    }

    /**
     * @throws BaseJsonException
     * @throws CacheException
     * @throws CertaintyException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws HPKEException
     * @throws InvalidArgumentException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    #[Route("/api/burndown")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->config()->getParams()->getBurnDownEnabled()) {
            return $this->error('BurnDown is not enabled');
        }
        try {
            $wrapper = CanonicalJson::object((string) $request->getBody());
            if (($wrapper->{'!pkd-context'} ?? '') !== 'fedi-e2ee:v1-plaintext-message') {
                return $this->error('Expected a plaintext reset wrapper');
            }
            if (!is_string($wrapper->actor ?? null)) {
                return $this->error('Expected a plaintext reset wrapper');
            }
            if (!is_string($wrapper->message ?? null)) {
                return $this->error('Expected a plaintext reset wrapper');
            }
            if (!$request->hasHeader('Signature') || !$request->hasHeader('Signature-Input')) {
                return $this->error('Invalid operator HTTP signature', 401);
            }
            $key = $this->webfinger()->getPublicKey($wrapper->actor);
            if (!(new HttpSignature())->verifyBody($key, $request)) {
                return $this->error('Invalid operator HTTP signature', 401);
            }
            $status = $this->protocol->burnDown($wrapper->message, $wrapper->actor);
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/burndown',
                'time' => $this->time(),
                'status' => $status,
            ]);
        } catch (FetchException|HttpSignatureException) {
            return $this->error('Invalid operator HTTP signature', 401);
        } catch (InvalidTotpException $ex) {
            return $this->totpError($request, $ex->domain, $ex->getMessage());
        } catch (ActivityPubException|ProtocolException|BundleException|CryptoException $e) {
            $this->config()->getLogger()->error(
                $e->getMessage(),
                $e->getTrace(),
            );
            return $this->error('Invalid BurnDown request');
        }
    }

    #[Override]
    public function getEnabledRateLimits(): array
    {
        return ['ip', 'actor', 'domain'];
    }
}
