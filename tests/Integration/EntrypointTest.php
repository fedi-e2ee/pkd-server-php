<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Integration;

use PHPUnit\Framework\Attributes\{
    CoversNothing,
    TestWith
};
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class EntrypointTest extends TestCase
{
    #[TestWith(['GET', '/api/info', 'info', null])]
    #[TestWith(['GET', '/api/missing', 'error', 'not_found'])]
    #[TestWith(['PUT', '/api/info', 'error', 'method_not_allowed'])]
    #[TestWith(['GET', '/api/info', 'info', null, 'LOCALHOST:443'])]
    #[TestWith(['GET', '/api/info', 'error', 'invalid_request', 'other.example.test'])]
    #[TestWith(['GET', '/api/info', 'error', 'invalid_request', '127.0.0.1'])]
    #[TestWith(['GET', '/api/info', 'error', 'invalid_request', '[::1]'])]
    #[TestWith(['GET', '/api/info', 'error', 'invalid_request', 'localhost:8443'])]
    #[TestWith(['GET', '/api/info', 'error', 'invalid_request', 'localhost:'])]
    #[TestWith(['GET', '/api/info', 'error', 'invalid_request', 'localhost@other.example.test'])]
    #[TestWith(['GET', '/api/info', 'error', 'invalid_request', ''])]
    public function testFreshProcess(
        string $method,
        string $path,
        string $context,
        ?string $error,
        string $host = 'localhost'
    ): void {
        $env = getenv();
        $env['REQUEST_METHOD'] = $method;
        $env['REQUEST_URI'] = $path;
        $env['HTTP_HOST'] = $host;
        $env['HTTP_X_FORWARDED_HOST'] = 'localhost';

        $process = proc_open(
            [PHP_BINARY, 'public/index.php'],
            [1 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $env
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $this->assertSame(0, proc_close($process));
        $body = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('fedi-e2ee:v1/api/' . $context, $body['!pkd-context']);
        $this->assertSame($error, $body['error'] ?? null);
    }
}
