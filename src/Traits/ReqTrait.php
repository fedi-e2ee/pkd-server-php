<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Traits;

use FediE2EE\PKD\Crypto\HttpSignature;
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    NetworkException,
    NotImplementedException
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException
};
use FediE2EE\PKDServer\Interfaces\RateLimitInterface;
use GuzzleHttp\Exception\GuzzleException;
use JsonException as BaseJsonException;
use Laminas\Diactoros\{
    Response,
    Stream
};
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\ConstantTime\Base64;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use SodiumException;
use Twig\Error\{
    LoaderError,
    RuntimeError,
    SyntaxError
};
use TypeError;
use function array_key_exists;

/**
 * Request Handler trait
 */
trait ReqTrait
{
    use ConfigTrait;

    public function time(): string
    {
        return (string) $this->config()->now();
    }

    /**
     * @throws CacheException
     * @throws CertaintyException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws InvalidArgumentException
     * @throws NetworkException
     * @throws SodiumException
     */
    public function canonicalizeActor(string $actor): string
    {
        return $this->appCache('activitypub:actor')->cache(
            sodium_bin2hex($actor),
            function () use ($actor) {
                return $this->webfinger()->canonicalize($actor);
            }
        );
    }

    /**
     * @return ResponseInterface
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws DependencyException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    public function error(string $message, int $code = 400): ResponseInterface
    {
        return $this->json([
            '!pkd-context' => 'fedi-e2ee:v1/api/error',
            'error' => match ($code) {
                401 => 'unauthorized',
                404 => 'not_found',
                405 => 'method_not_allowed',
                409 => 'duplicate_message',
                429 => 'rate_limited',
                503 => 'unavailable',
                500 => 'internal_error',
                default => 'invalid_request',
            },
            'message' => $message,
        ], $code);
    }

    /**
     * @return ResponseInterface
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws DependencyException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    protected function totpError(
        ServerRequestInterface $request,
        string $domain,
        string $message,
        int $code = 403
    ): ResponseInterface {
        $limit = $request->getAttribute(RateLimitInterface::class);
        if ($limit instanceof RateLimitInterface && $limit->shouldEnforce('domain')) {
            $limit->recordPenalty('domain', $domain);
        }
        return $this->error($message, $code);
    }

    /**
     * Implements an RFC 9421 HTTP Message Signature with Ed25519 or ML-DSA-44.
     *
     * @link https://www.rfc-editor.org/rfc/rfc9421.html#name-eddsa-using-curve-edwards25
     *
     * @throws CryptoException
     * @throws DependencyException
     * @throws MLDSAInternalException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    public function signResponse(ResponseInterface $response): ResponseInterface
    {
        $body = (string) $response->getBody();
        $response->getBody()->rewind();
        $response = $response->withHeader(
            'Content-Digest',
            'sha-256=:' . Base64::encode(hash('sha256', $body, true)) . ':'
        );
        $params = $this->config()->getParams();
        $keyId = 'https://' . $params->hostname . '/users/' . $params->actorUsername . '#main-key';

        $signer = new HttpSignature();
        $response = $signer->sign(
            $this->config()->getSigningKeys()->secretKey,
            $response,
            ['@status', 'content-type', 'content-digest'],
            $keyId
        );
        if (!($response instanceof ResponseInterface)) {
            throw new TypeError('PKD Crypto did not return a response');
        }
        return $response;
    }

    /**
     * Return a JSON response with HTTP Message Signature (from signResponse())
     *
     * @param array<string, mixed>|object $data
     * @param array<string, string> $headers
     * @throws DependencyException
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    public function json(
        array|object $data,
        int $status = 200,
        array $headers = []
    ): ResponseInterface {
        if (!array_key_exists('Content-Type', $headers)) {
            $headers['Content-Type'] = 'application/json';
        }
        $json = self::jsonEncode($data);
        $stream = new Stream('php://temp', 'wb');
        $stream->write($json);
        $stream->rewind();
        return $this->signResponse(
            new Response(
                $stream,
                $status,
                $headers
            )
        );
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<string, string> $headers
     * @throws DependencyException
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public function twig(
        string $template,
        array $vars = [],
        array $headers = [],
        int $status = 200
    ): ResponseInterface {
        if (!array_key_exists('Content-Type', $headers)) {
            $headers['Content-Type'] = 'text/html; charset=UTF-8';
        }
        $stream = new Stream('php://temp', 'wb');
        $stream->write($this->config()->getTwig()->render($template, $vars));
        $stream->rewind();
        return new Response(
            $stream,
            $status,
            $headers
        );
    }
}
