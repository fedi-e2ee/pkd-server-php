<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use FediE2EE\PKDServer\{
    AppCache,
    Meta\Params,
    Protocol\Payload,
    RequestHandlers\Api\Info,
    ServerConfig,
    Tests\HttpTestTrait,
    Traits\ConfigTrait
};
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(Info::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(Params::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Payload::class)]
class InfoTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    /**
     * @throws Throwable
     */
    public function testHandle(): void
    {
        $config = $this->getConfig();
        $this->clearOldTransaction($config);
        $request = $this->makeGetRequest('/api/info');
        $handler = new Info();
        $handler->injectConfig($config);
        $response = $handler->handle($request);

        $contents = $response->getBody()->getContents();
        $decoded = json_decode($contents, true);

        // Verify the response has exactly the expected keys (catches ArrayItem mutations)
        $this->assertArrayHasKey('!pkd-context', $decoded);
        $this->assertArrayHasKey('current-time', $decoded);
        $this->assertArrayHasKey('actor', $decoded);
        $this->assertArrayHasKey('burndown-enabled', $decoded);
        $this->assertArrayHasKey('public-key', $decoded);
        $this->assertCount(5, $decoded, 'Response should have exactly 5 keys');

        // Verify values
        $this->assertLessThanOrEqual(time(), (int) $decoded['current-time']);
        $this->assertIsNumeric($decoded['current-time']);
        $this->assertSame(Payload::wireKey($config->getSigningKeys()->publicKey), $decoded['public-key']);
        $this->assertSame('fedi-e2ee:v1/api/info', $decoded['!pkd-context']);
        $params = $config->getParams();
        $expectedActor = $params->actorUsername . '@' . $params->hostname;
        $this->assertSame($expectedActor, $decoded['actor']);
        $this->assertSame($params->serverAllowsBurnDown, $decoded['burndown-enabled']);
        $this->assertNotInTransaction();
    }
}
