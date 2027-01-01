<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    JsonException,
    NotImplementedException
};
use DateMalformedStringException;
use FediE2EE\PKDServer\{
    Exceptions\CacheException,
    Exceptions\DependencyException,
    Exceptions\TableException,
    Meta\Route,
    Protocol\Payload,
    Redirect,
    Traits\SnapshotTrait
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    MerkleState,
    PublicKeys
};
use JsonException as BaseJsonException;
use Override;
use ParagonIE\CipherSweet\Exception\{
    ArrayKeyException,
    BlindIndexNotFoundException,
    CipherSweetException,
    CryptoOperationException,
    InvalidCiphertextException
};
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;
use Throwable;
use TypeError;
use function is_null;

class ListKeys implements RequestHandlerInterface
{
    use SnapshotTrait;

    protected Actors $actorsTable;
    protected PublicKeys $publicKeysTable;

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

        $keysTable = $this->table('PublicKeys');
        if (!($keysTable instanceof PublicKeys)) {
            throw new TypeError('Could not load PublicKeys table at runtime');
        }
        $this->publicKeysTable = $keysTable;
    }

    /**
     * @api
     *
     * @throws ArrayKeyException
     * @throws BlindIndexNotFoundException
     * @throws CacheException
     * @throws CipherSweetException
     * @throws CryptoOperationException
     * @throws DependencyException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     * @throws DateMalformedStringException
     * @throws CryptoException
     * @throws BaseJsonException
     */
    #[Route("api/actor/{actor_id}/keys")]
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
            /** @var MerkleState $log */
            $log = $this->table('MerkleState');
            $tree = $log->tree();
            // Ensure actor exists
            $actor = $this->actorsTable->searchForActor($actorID);
            if (is_null($actor)) {
                return $this->error('Actor not found', 404);
            }

            $publicKeys = $this->publicKeysTable->getPublicKeysFor($actorID);
            foreach ($publicKeys as &$row) {
                $row = $log->proof($row['merkle-root'], $tree) + $row;
                $row['public-key'] = Payload::wireKey($row['public-key']);
                unset($row['actorpublickeyid']);
            }
            unset($row);
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/actor/get-keys',
                'merkle-root' => $tree->getEncodedRoot(),
                'tree-size' => (string) $tree->getSize(),
                'actor-id' => $actorID,
                'public-keys' => $publicKeys,
            ]);
        });
    }
}
