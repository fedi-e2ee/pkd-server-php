<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    TableException
};
use FediE2EE\PKDServer\Tables\MerkleState;
use TypeError;
use FediE2EE\PKDServer\Meta\Route;
use FediE2EE\PKDServer\Traits\SnapshotTrait;
use Override;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;

class History implements RequestHandlerInterface
{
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

    /**
     * @throws DependencyException
     * @throws TableException
     */
    #[Route("/api/history")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->snapshot(function () {
            $latest = $this->merkleState->getLatestRoot();
            $leaf = $this->merkleState->getLeafByRoot($latest);
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/history',
                'current-time' => $this->time(),
                'witnesses' => $this->merkleState->getCosignatures($leaf?->primaryKey),
                'tree-size' => (string) $this->merkleState->tree()->getSize(),
                'created' => $leaf ? $leaf->created : '0',
                'merkle-root' => $latest,
            ]);
        });
    }
}
