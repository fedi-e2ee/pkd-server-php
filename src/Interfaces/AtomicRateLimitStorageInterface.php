<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Interfaces;

use FediE2EE\PKDServer\RateLimit\RateLimitData;

interface AtomicRateLimitStorageInterface extends RateLimitStorageInterface
{
    /**
     * Apply a read-modify-write operation to a single counter.
     *
     * @param callable(?RateLimitData): ?RateLimitData $update
     */
    public function update(string $type, string $identifier, callable $update): void;
}
