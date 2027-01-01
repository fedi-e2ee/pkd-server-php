<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers;

use FediE2EE\PKD\Crypto\Exceptions\HttpSignatureException;
use FediE2EE\PKDServer\{
    Exceptions\RateLimitException,
    ServerConfig,
    Traits\ReqTrait
};
use League\Route\Http\Exception\HttpExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use function ceil, is_null, max, microtime;

class ErrorResponse
{
    use ReqTrait;

    public function __construct(ServerConfig $config)
    {
        $this->injectConfig($config);
    }

    public function fromException(Throwable $ex): ResponseInterface
    {
        if ($ex instanceof RateLimitException) {
            $seconds = 1;
            if (!is_null($ex->rateLimitedUntil)) {
                $until = (float) $ex->rateLimitedUntil->format('U.u');
                $remaining = $until - microtime(true);
                $seconds = max(1, (int) ceil($remaining));
            }
            return $this->error('Too many requests', 429)
                ->withHeader('Retry-After', (string) $seconds);
        }
        if ($ex instanceof HttpSignatureException) {
            return $this->error('HTTP Signature verification failed', 401);
        }
        if ($ex instanceof HttpExceptionInterface) {
            $response = $this->error($ex->getMessage(), $ex->getStatusCode());
            foreach ($ex->getHeaders() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
            return $response;
        }
        return $this->error('Internal server error', 500);
    }
}
