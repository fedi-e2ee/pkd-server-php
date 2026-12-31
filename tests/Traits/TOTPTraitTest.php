<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\Traits;

use FediE2EE\PKDServer\Exceptions\ProtocolException;
use FediE2EE\PKDServer\Traits\{
    ConfigTrait,
    TOTPTrait
};
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class TOTPTraitTest extends TestCase
{
    public function getDummyClass(): object
    {
        return new class() {
            use ConfigTrait;
            use TOTPTrait;

            public function __construct()
            {
                $this->config = $GLOBALS['pkdConfig'];
            }
        };
    }

    public function testOrd(): void
    {
        $class = $this->getDummyClass();
        for ($i = 0; $i < 256; ++$i) {
            $c = chr($i);
            $x = ord($c);
            $this->assertSame($i, $x);
            $this->assertSame($x, $class::ord($c));
        }
    }

    public function testThrowIFOutsideWindow(): void
    {
        $maxLife = $GLOBALS['pkdConfig']->getParams()->otpMaxLife;
        $class = $this->getDummyClass();

        // Should not throw:
        for ($i = 0; $i < $maxLife; ++$i) {
            $class->throwIfTimeOutsideWindow(time() - $i);
        }
        $class->throwIfTimeOutsideWindow(time() - $maxLife + 1);
        $this->expectException(ProtocolException::class);
        $class->throwIfTimeOutsideWindow(time() - $maxLife - 1);
    }

    public function testVerificationWindow(): void
    {
        $class = $this->getDummyClass();
        $secret = str_repeat('A', 32);
        $now = 1765761080;
        $window = $class::TOTP_WINDOW_TIME;
        $currentStep = intdiv($now, $window);

        $current = $class::generateTOTP($secret, $now);
        $this->assertSame($currentStep, $class::verifyTOTP($secret, $current, time: $now));

        $previous = $class::generateTOTP($secret, $now - $window);
        $this->assertSame($currentStep - 1, $class::verifyTOTP($secret, $previous, time: $now));

        $twoWindowsAgo = $class::generateTOTP($secret, $now - 2 * $window);
        $this->assertSame($currentStep - 2, $class::verifyTOTP($secret, $twoWindowsAgo, time: $now));

        $expired = $class::generateTOTP($secret, $now - 3 * $window);
        $this->assertNull($class::verifyTOTP($secret, $expired, time: $now));
        $this->assertNull($class::verifyTOTP($secret, $expired, windows: 3, time: $now));

        $next = $class::generateTOTP($secret, $now + $window);
        $this->assertNull($class::verifyTOTP($secret, $next, time: $now));

        $twoWindowsAhead = $class::generateTOTP($secret, $now + 2 * $window);
        $this->assertNull($class::verifyTOTP($secret, $twoWindowsAhead, time: $now));
    }

    public function testGenerateTotp(): void
    {
        $class = $this->getDummyClass();
        $this->assertSame('83564927', $class::generateTOTP(str_repeat('A', 20), 1765761080));
        $this->assertSame('92908804', $class::generateTOTP(str_repeat('A', 20), 1765761140));
        $this->assertSame('58640969', $class::generateTOTP(str_repeat('B', 20), 1765761080));
        $this->assertSame('86765410', $class::generateTOTP(str_repeat('B', 20), 1765761140));
    }
}
