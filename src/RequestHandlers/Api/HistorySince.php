<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\Exceptions\NotImplementedException;
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    TableException
};
use FediE2EE\PKDServer\{
    Interfaces\HttpCacheInterface,
    Meta\Route,
    Tables\MerkleState,
    Traits\HttpCacheTrait,
    Traits\SnapshotTrait
};
use JsonException;
use Override;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;
use TypeError;

class HistorySince implements RequestHandlerInterface, HttpCacheInterface
{
    use HttpCacheTrait;
    use SnapshotTrait;

    protected MerkleState $merkleState;

    /**
     * @throws DependencyException
     * @throws TableException
     * @throws CacheException
     */
    public function __construct()
    {
        $merkleState = $this->table('MerkleState');
        if (!($merkleState instanceof MerkleState)) {
            throw new TypeError('Could not load MerkleState table at runtime');
        }
        $this->merkleState = $merkleState;
    }

    #[Override]
    public function getPrimaryCacheKey(): string
    {
        return 'api:history-since';
    }

    /**
     * @throws DependencyException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     */
    #[Route("/api/history/since/{hash}")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $lastHash = $request->getAttribute('hash') ?? '';
        if (empty($lastHash)) {
            return $this->error('No hash provided');
        }
        return $this->snapshot(function () use ($lastHash) {
            // Cache only known cursor positions. Read the current disclosures in this snapshot.
            $cache = $this->getCache();
            $key = $cache->deriveKey('cursor:' . $lastHash);
            $cursor = $cache->get($key);
            if ($cursor === null) {
                $cursor = $this->merkleState->historyCursor($lastHash);
                if ($cursor === null) {
                    return $this->error('Unknown history cursor', 404);
                }
                $cache->set($key, $cursor);
            }
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/history/since',
                'current-time' => $this->time(),
                'records' => $this->merkleState->getHashesAfter((int) $cursor, 100),
            ]);
        });
    }
}
