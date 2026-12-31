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
    public function testFreshProcess(string $method, string $path, string $context, ?string $error): void
    {
        $env = getenv();
        $env['REQUEST_METHOD'] = $method;
        $env['REQUEST_URI'] = $path;
        $env['HTTP_HOST'] = 'localhost';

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
