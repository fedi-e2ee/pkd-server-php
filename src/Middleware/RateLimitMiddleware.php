<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Middleware;

use FediE2EE\PKDServer\Exceptions\{
    ActivityPubException,
    DependencyException,
    FetchException,
    ProtocolException,
    RateLimitException
};
use FediE2EE\PKD\Crypto\Exceptions\HttpSignatureException;
use FediE2EE\PKDServer\Interfaces\{
    LimitingHandlerInterface,
    RateLimitInterface
};
use FediE2EE\PKDServer\RequestHandlers\ErrorResponse;
use FediE2EE\PKDServer\ServerConfig;
use Override;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\{
    MiddlewareInterface,
    RequestHandlerInterface
};
use function in_array, is_null;

class RateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(private ?ServerConfig $config = null)
    {
        if (is_null($this->config)) {
            $this->config = $GLOBALS['pkdConfig'];
        }
    }

    public function getConfig(): ServerConfig
    {
        if (is_null($this->config)) {
            $this->config = $GLOBALS['pkdConfig'];
        }
        return $this->config;
    }

    #[Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        try {
            $rateLimit = $this->getConfig()->getRateLimit();
        } catch (DependencyException) {
            // No rate-limiting -> just handle it
            return $handler->handle($request);
        }
        if (!$rateLimit->isEnabled()) {
            // Rate-limiting disabled -> just handle it
            return $handler->handle($request);
        }
        if (!($handler instanceof LimitingHandlerInterface)) {
            // Only handlers that implement LimitingHandlerInterface are rate-limited.
            return $handler->handle($request);
        }

        try {
            $rateLimit->enforceRateLimit($request, $handler);
        } catch (RateLimitException $ex) {
            return (new ErrorResponse($this->getConfig()))->fromException($ex);
        }

        $subnet = $rateLimit->getRequestSubnet($request);
        try {
            $request = $request->withAttribute(RateLimitInterface::class, $rateLimit);
            $response = $handler->handle($request);
        } catch (HttpSignatureException | ActivityPubException | FetchException | ProtocolException $ex) {
            $rateLimit->recordPenalty('ip', $subnet);
            throw $ex;
        }

        if (in_array($response->getStatusCode(), [400, 401, 403, 406], true)) {
            $rateLimit->recordPenalty('ip', $subnet);
        }
        return $response;
    }
}
