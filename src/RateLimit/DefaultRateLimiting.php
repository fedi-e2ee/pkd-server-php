<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RateLimit;

use DateInterval;
use DateMalformedIntervalStringException;
use DateTimeImmutable;
use DateTime;
use FediE2EE\PKDServer\Exceptions\{
    DependencyException,
    RateLimitException
};
use FediE2EE\PKDServer\Interfaces\{
    AtomicRateLimitStorageInterface,
    LimitingHandlerInterface,
    RateLimitInterface,
    RateLimitStorageInterface
};
use FediE2EE\PKDServer\Traits\NetworkTrait;
use Override;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use function array_key_exists, floor, is_int, is_null;

class DefaultRateLimiting implements RateLimitInterface
{
    use NetworkTrait;

    /**
     * @param RateLimitStorageInterface $storage
     * @param bool $enabled
     * @param int $baseDelay
     * @param array<int, string> $trustedProxies
     * @param int $ipv4MaskBits
     * @param int $ipv6MaskBits
     * @param bool $shouldEnforceDomain
     * @param bool $shouldEnforceActor
     * @param array<string, DateInterval> $maxTimeouts
     */
    public function __construct(
        private RateLimitStorageInterface $storage,
        private bool $enabled = true,
        private int $baseDelay = 100,
        private array $trustedProxies = [],
        private int $ipv4MaskBits = 32,
        private int $ipv6MaskBits = 64,
        private bool $shouldEnforceDomain = true,
        private bool $shouldEnforceActor = true,
        private array $maxTimeouts = [],
    ) {}

    #[Override]
    public function getStorage(): RateLimitStorageInterface
    {
        return $this->storage;
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    #[Override]
    public function getBaseDelay(): int
    {
        return $this->baseDelay;
    }

    public function withBaseDelay(int $baseDelay): static
    {
        $self = clone $this;
        $self->baseDelay = $baseDelay;
        return $self;
    }

    public function withMaxTimeout(string $key, ?DateInterval $interval = null): static
    {
        $self = clone $this;
        if (!is_null($interval)) {
            // We're adding it to the array:
            $self->maxTimeouts[$key] = $interval;
        } elseif (array_key_exists($key, $self->maxTimeouts)) {
            // We're deleting it from the array:
            unset($self->maxTimeouts[$key]);
        }
        return $self;
    }

    #[Override]
    public function getRequestSubnet(ServerRequestInterface $request): string
    {
        // Defer to trait method
        return $this->getRequestIPSubnet(
            $request,
            $this->trustedProxies,
            $this->ipv4MaskBits,
            $this->ipv6MaskBits
        );
    }

    /**
     * @throws DependencyException
     */
    #[Override]
    public function shouldEnforce(string $type): bool
    {
        return match ($type) {
            'ip' => true,
            'actor' => $this->shouldEnforceActor,
            'domain' => $this->shouldEnforceDomain,
            default => throw new DependencyException('Unknown type: ' . $type),
        };
    }

    /**
     * @throws RateLimitException
     * @throws DateMalformedIntervalStringException
     */
    #[Override]
    public function enforceRateLimit(
        ServerRequestInterface $request,
        RequestHandlerInterface & LimitingHandlerInterface $handler
    ): void {
        $now = new DateTimeImmutable('NOW');
        foreach ($handler->getEnabledRateLimits() as $target) {
            if (!$this->shouldEnforce($target)) {
                continue;
            }
            // Check the IP before reading the request body.
            $lookup = match ($target) {
                'ip' => $this->getRequestSubnet($request),
                'actor' => $this->getRequestActor($request),
                'domain' => $this->getRequestDomain($request),
                default => null,
            };
            if (is_null($lookup)) {
                // No identifier for this target type (e.g., no actor header)
                continue;
            }
            $this->update($target, $lookup, function (?RateLimitData $penalty) use ($target, $now) {
                if (is_null($penalty) || $penalty->failures < 1) {
                    return null;
                }
                $expires = $this->getPenaltyTime($penalty, $target);
                if (!is_null($expires)) {
                    $ex = new RateLimitException('Please calm down. You are rate-limited.');
                    $ex->rateLimitedUntil = $expires;
                    throw $ex;
                }
                if ($now < $penalty->getCooldownStart()) {
                    return $penalty;
                }
                $cooled = $this->getCooledDown($penalty);
                if ($cooled->failures < 1) {
                    return null;
                }
                return $cooled;
            });
        }
        // If you're here, you waited long enough. Good job.
    }

    /**
     * Reduce the cooldown until zero or the cooldown window is in the future:
     *
     * @throws DateMalformedIntervalStringException
     */
    #[Override]
    public function getCooledDown(RateLimitData $data): RateLimitData
    {
        $now = (new DateTimeImmutable('NOW'));
        $start = $data->getCooldownStart();
        $failures = $data->failures;
        do {
            // Decrease and get step size:
            $step = $this->getIntervalFromFailureCount(--$failures);
            $start = $start->add($step)->add($step)->add($step);
            // 3 windows = (1 window (penalty)) + (2 windows (cooldown before reduction))
            if ($start < $now) {
                // We've landed in a window with a reduced cooldown.
                break;
            }

        } while ($failures > 0);
        // Either way, return the updated rate-limit info:
        return $data->withFailures($failures)->withCooldownStart($start);
    }

    /**
     * Collapse multiple types into a number of seconds.
     *
     * @param DateInterval|int|null $ttl
     * @return int
     */
    public function processTTL(DateInterval|int|null $ttl): int
    {
        if (is_null($ttl)) {
            return $this->baseDelay;
        }
        if (is_int($ttl)) {
            return $ttl;
        }

        // Add interval from zero, cast to unix timestamp to get number of seconds.
        $start = new DateTime('@0');
        $end = $start->add($ttl);
        return (int) $end->format('U');
    }

    /**
     * @throws DateMalformedIntervalStringException
     */
    public function getPenaltyTime(?RateLimitData $data, string $target): ?DateTimeImmutable
    {
        $now = (new DateTimeImmutable('NOW'));
        if (is_null($data)) {
            return null;
        }

        $lastFailTime = $data->getLastFailTime();
        $penalty = $this->getIntervalFromFailureCount($data->failures);

        // Maximum penalty support:
        if (array_key_exists($target, $this->maxTimeouts)) {
            $max = $this->maxTimeouts[$target];
            $penaltySeconds = $this->processTTL($penalty);
            $maxSeconds = $this->processTTL($max);
            if ($penaltySeconds > $maxSeconds) {
                $penalty = $max;
            }
        }

        $expires = $lastFailTime->add($penalty);
        if ($expires >= $now) {
            return $expires;
        }
        return null;
    }

    /**
     * @throws DateMalformedIntervalStringException
     */
    public function getIntervalFromFailureCount(int $failures): DateInterval
    {
        if ($failures < 1) {
            return new DateInterval('PT0S');
        }
        $shift = min($failures - 1, 60);
        $milliseconds = $this->baseDelay << $shift;
        $seconds = (int) floor($milliseconds / 1000);
        $us = ($milliseconds % 1000) * 1000;
        return DateInterval::createFromDateString($seconds . ' seconds + ' . $us . ' microseconds');
    }

    /**
     * @throws DateMalformedIntervalStringException
     */
    #[Override]
    public function recordPenalty(string $type, string $lookup): void
    {
        $this->update(
            $type,
            $lookup,
            fn (?RateLimitData $current) => $this->increaseFailures($current)
        );
    }

    /**
     * @param callable(?RateLimitData): ?RateLimitData $update
     */
    private function update(string $type, string $lookup, callable $update): void
    {
        if ($this->storage instanceof AtomicRateLimitStorageInterface) {
            $this->storage->update($type, $lookup, $update);
            return;
        }

        $current = $this->storage->get($type, $lookup);
        $next = $update($current);
        if ($next === $current) {
            return;
        }
        if (is_null($next)) {
            $this->storage->delete($type, $lookup);
            return;
        }
        $this->storage->set($type, $lookup, $next);
    }

    /**
     * @throws DateMalformedIntervalStringException
     */
    public function increaseFailures(?RateLimitData $existingLimit = null): RateLimitData
    {
        if (is_null($existingLimit)) {
            $existingLimit = new RateLimitData(0);
        }
        $now = new DateTimeImmutable('NOW');
        $increasedFailures = $existingLimit->failures + 1;
        $penalty = $this->getIntervalFromFailureCount($increasedFailures);
        // 3 windows = (1 window (penalty)) + (2 windows (cooldown before reduction))
        $cooldownStart = $now->add($penalty)->add($penalty)->add($penalty);
        return $existingLimit
            ->withFailures($increasedFailures)
            ->withLastFailTime($now)
            ->withCooldownStart($cooldownStart);
    }
}
