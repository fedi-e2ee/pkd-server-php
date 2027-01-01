<?php
declare(strict_types=1);

namespace Laminas\Diactoros;

use LogicException;
use Override;
use Psr\Http\Message\{
    ResponseInterface,
    StreamInterface
};

/**
 * Psalm stub for the Diactoros response API. Accept string keys for headers.
 *
 * @noinspection PhpUnused The application calls the vendor implementation.
 */
class Response implements ResponseInterface
{
    use MessageTrait;

    /**
     * @param string|resource|StreamInterface $body
     * @param array<string, string|string[]> $headers
     */
    public function __construct(
        mixed $body = 'php://memory',
        int $status = 200,
        array $headers = []
    ) {}

    #[Override]
    public function getStatusCode(): int
    {
        throw new LogicException('Psalm stub');
    }

    #[Override]
    public function getReasonPhrase(): string
    {
        throw new LogicException('Psalm stub');
    }

    #[Override]
    public function withStatus(int $code, string $reasonPhrase = ''): Response
    {
        throw new LogicException('Psalm stub');
    }
}
