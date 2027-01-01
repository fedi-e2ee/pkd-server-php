<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use FediE2EE\PKD\Crypto\{
    HttpSignature,
    Protocol\CanonicalJson
};
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    InputException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    Interfaces\LimitingHandlerInterface,
    Interfaces\RateLimitInterface,
    Meta\Route,
    Protocol,
    Traits\ReqTrait
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
};
use JsonException as BaseJsonException;
use Laminas\Diactoros\Response;
use Override;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Psr\SimpleCache\InvalidArgumentException;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use Random\RandomException;
use SodiumException;
use Throwable;
use function hash;

class Revoke implements RequestHandlerInterface, LimitingHandlerInterface
{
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
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws InvalidArgumentException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    #[Route("/api/revoke")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return $this->error('Expected a POST request', 405);
        }
        try {
            $body = CanonicalJson::object((string) $request->getBody());
        } catch (Throwable) {
            return $this->error('Invalid revocation request');
        }
        try {
            if (($body->{'!pkd-context'} ?? null) !== 'fedi-e2ee:v1/api/revoke') {
                return $this->error('Invalid revocation request');
            }
            if (!is_string($body->{'current-time'} ?? null)) {
                return $this->error('Invalid revocation request');
            }
            if ((string) (int) $body->{'current-time'} !== $body->{'current-time'}) {
                return $this->error('Invalid revocation request');
            }
            if (!is_string($body->{'revocation-token'} ?? null)) {
                return $this->error('Invalid revocation request');
            }
            if ($request->hasHeader('Signature') || $request->hasHeader('Signature-Input')) {
                // A revocation can be submitted by anyone. Resolve the optional HTTP signer independently.
                $input = $request->getHeaderLine('Signature-Input');
                if (preg_match_all('~;keyid="(https://[^"\\\\\s]+)"~', $input, $matches) !== 1) {
                    return $this->error('Expected one HTTPS signing key identifier', 401);
                }
                try {
                    $actor = explode('#', $matches[1][0], 2)[0];
                    $key = $this->webfinger()->getPublicKey($actor);
                    if (!(new HttpSignature())->verifyBody($key, $request)) {
                        return $this->error('Invalid HTTP signature', 401);
                    }
                } catch (Exception) {
                    return $this->error('Invalid HTTP signature', 401);
                }
            }
            $this->protocol->revokeKeyThirdParty(self::jsonEncode([
                'action' => 'RevokeKeyThirdParty',
                'revocation-token' => $body->{'revocation-token'},
            ]));
        } catch (BundleException|ProtocolException|InputException) {
            $limit = $request->getAttribute(RateLimitInterface::class);
            if ($limit instanceof RateLimitInterface) {
                $limit->recordPenalty('ip', $limit->getRequestSubnet($request));
            }
            return $this->signResponse(
                new Response(
                    'php://memory',
                    204,
                    ['Content-Type' => 'application/json']
                )
            );
        }
        return $this->json([
            '!pkd-context' => 'fedi-e2ee:v1/api/revoke',
            'time' => $this->time(),
            'revocation-token-hash' => Base64UrlSafe::encodeUnpadded(
                hash('sha256', $body->{'revocation-token'}, true)
            ),
        ]);
    }

    #[Override]
    public function getEnabledRateLimits(): array
    {
        return ['ip'];
    }
}
