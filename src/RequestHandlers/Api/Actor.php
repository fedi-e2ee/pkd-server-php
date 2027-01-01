<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\Exceptions\NotImplementedException;
use FediE2EE\PKDServer\{
    Interfaces\HttpCacheInterface,
    Meta\Route,
    Redirect,
    Tables\Actors,
    Traits\HttpCacheTrait,
    Traits\SnapshotTrait
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    TableException
};
use JsonException as BaseJsonException;
use Override;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;
use Throwable;
use TypeError;

class Actor implements RequestHandlerInterface, HttpCacheInterface
{
    use HttpCacheTrait;
    use SnapshotTrait;

    protected Actors $actorsTable;

    /**
     * @throws CacheException
     * @throws DependencyException
     * @throws TableException
     */
    public function __construct()
    {
        $actorsTable = $this->table('Actors');
        if (!($actorsTable instanceof Actors)) {
            throw new TypeError('Could not load Actors table at runtime');
        }
        $this->actorsTable = $actorsTable;
    }

    #[Override]
    public function getPrimaryCacheKey(): string
    {
        return 'api:actor';
    }

    /**
     * @api
     *
     * @throws BaseJsonException
     * @throws DependencyException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     */
    #[Route("api/actor/{actor_id}")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // If no Actor ID is given, redirect.
        $actorID = $request->getAttribute('actor_id') ?? '';
        if (empty($actorID)) {
            return (new Redirect('/api'))->respond();
        }

        // Resolve canonical Actor ID
        try {
            $actorID = $this->webfinger()->canonicalize($actorID);
        } catch (Throwable $ex) {
            return $this->error('A WebFinger error occurred: ' . $ex->getMessage());
        }

        return $this->snapshot(function () use ($actorID) {
            $actor = $this->actorsTable->searchForActor($actorID);
            if ($actor === null) {
                return $this->error('Actor not found', 404);
            }
            $root = $this->merkleStateTable()->getLatestRoot();
            $counts = $this->getCache()->cacheJson(
                $root . ':' . $actorID,
                fn () => $this->actorsTable->getCounts($actor->getPrimaryKey())
            );
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/actor/info',
                'actor-id' => $actorID,
                'count-aux' => $counts['count-aux'],
                'count-keys' => $counts['count-keys'],
            ]);
        });
    }
}
