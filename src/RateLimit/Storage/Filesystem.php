<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RateLimit\Storage;

use DateMalformedStringException;
use FediE2EE\PKD\Crypto\Exceptions\InputException;
use FediE2EE\PKD\Crypto\UtilTrait;
use FediE2EE\PKDServer\Exceptions\DependencyException;
use FediE2EE\PKDServer\Interfaces\AtomicRateLimitStorageInterface;
use FediE2EE\PKDServer\RateLimit\RateLimitData;
use FediE2EE\PKDServer\Traits\JsonTrait;
use JsonException;
use Override;
use SensitiveParameter;
use SodiumException;
use function array_key_exists,
    dirname,
    fclose,
    file_exists,
    file_get_contents,
    file_put_contents,
    flock,
    fopen,
    implode,
    is_dir,
    is_null,
    mkdir,
    sodium_bin2hex,
    sodium_crypto_generichash,
    sodium_crypto_generichash_keygen,
    substr,
    time,
    unlink;

class Filesystem implements AtomicRateLimitStorageInterface
{
    use JsonTrait;
    use UtilTrait;

    private readonly string $cacheKey;

    /**
     * @throws DependencyException
     */
    public function __construct(
        private string $baseDir,
        #[SensitiveParameter] ?string $cacheKey = null,
        private int $ttl = 86400,
    ) {
        if (is_null($cacheKey)) {
            $cacheKey = sodium_crypto_generichash_keygen();
        }
        $this->cacheKey = $cacheKey;
    }

    /**
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws SodiumException
     */
    #[Override]
    public function update(string $type, string $identifier, callable $update): void
    {
        $file = $this->getFilesystemPath($type, $identifier);
        $shard = dirname($file, 2);
        $this->ensureDirectory($shard);
        $lock = fopen($shard . '/.lock', 'c');
        if (!$lock) {
            throw new DependencyException('Cannot open rate limit lock');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new DependencyException('Cannot lock rate limit storage');
            }
            $current = $this->get($type, $identifier);
            $next = $update($current);
            if ($next === $current) {
                return;
            }
            if (is_null($next)) {
                $saved = $this->delete($type, $identifier);
            } else {
                $saved = $this->set($type, $identifier, $next);
            }
            if (!$saved) {
                throw new DependencyException('Cannot update rate limit storage');
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * @throws DateMalformedStringException
     * @throws InputException
     * @throws JsonException
     * @throws SodiumException
     */
    #[Override]
    public function get(string $type, string $identifier): ?RateLimitData
    {
        $file = $this->getFilesystemPath($type, $identifier);
        if (!file_exists($file)) {
            return null;
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            return null;
        }
        $unwrapped = self::jsonDecode($contents);
        if (!array_key_exists('expires', $unwrapped)) {
            return null;
        }
        if ($unwrapped['expires'] < time()) {
            // Evict from filesystem cache
            $this->delete($type, $identifier);
            return null;
        }
        if (!array_key_exists('data', $unwrapped)) {
            return null;
        }
        return RateLimitData::fromJson($unwrapped['data']);
    }

    /**
     * @throws SodiumException
     * @throws JsonException
     */
    #[Override]
    public function set(string $type, string $identifier, RateLimitData $data): bool
    {
        $file = $this->getFilesystemPath($type, $identifier);
        $this->ensureDirectory(dirname($file));
        $bundled = self::jsonEncode([
            'expires' => time() + $this->ttl,
            'data' => self::jsonEncode($data),
        ]);
        return file_put_contents($file, $bundled, LOCK_EX) !== false;
    }

    /**
     * @throws SodiumException
     */
    #[Override]
    public function delete(string $type, string $identifier): bool
    {
        $file = $this->getFilesystemPath($type, $identifier);
        if (!file_exists($file)) {
            return true;
        }
        // The filepath here is created by concatenating hex-encoded hash function outputs. It's fine.
        // nosemgrep: php.lang.security.unlink-use.unlink-use
        return unlink($file);
    }

    /**
     * @throws DependencyException
     */
    private function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        // Another request may create the directory before mkdir() runs.
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new DependencyException('Cannot create rate limit storage');
        }
    }

    /**
     * @throws SodiumException
     */
    public function getFilesystemPath(string $type, string $identifier): string
    {
        $hash = sodium_bin2hex(
            sodium_crypto_generichash(
                self::preAuthEncode([static::class, $type, $identifier]),
                $this->cacheKey,
                34
            )
        );
        $subdir = implode(DIRECTORY_SEPARATOR, [
            $this->baseDir,
            substr($hash, 0, 2),
            substr($hash, 2, 4),
        ]);
        return implode(DIRECTORY_SEPARATOR, [
            $subdir,
            substr($hash, 4) . '.json',
        ]);
    }
}
