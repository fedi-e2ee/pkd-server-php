<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\Exceptions\NotImplementedException;
use FediE2EE\PKDServer\{
    Interfaces\HttpCacheInterface,
    Meta\Route,
    Protocol\KeyWrapping,
    Tables\MerkleState,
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
use ParagonIE\ConstantTime\Base64UrlSafe;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;
use TypeError;

class HistoryView implements RequestHandlerInterface, HttpCacheInterface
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
        return 'api:history-view';
    }

    /**
     * @throws BaseJsonException
     * @throws DependencyException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     */
    #[Route("/api/history/view/{hash}")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $hash = $request->getAttribute('hash') ?? '';
        if (empty($hash)) {
            return $this->error('No hash provided', 400);
        }
        return $this->snapshot(function () use ($hash) {
            $leaf = $this->merkleState->getLeafByRoot($hash);
            if (!$leaf) {
                if ($hash === $this->config()->getParams()->getEmptyTreeRoot()) {
                    return $this->json([
                        '!pkd-context' => 'fedi-e2ee:v1/api/history/view',
                        'tree-size' => '0',
                        'merkle-root' => $hash,
                        'witnesses' => $this->merkleState->getCosignatures(null),
                    ]);
                }
                return $this->error('Unknown record root', 404);
            }
            // Only the proof is immutable for a given head. Disclosures and witnesses can change.
            $head = $this->merkleState->getLatestRoot();
            $proof = $this->getCache()->cacheJson(
                $head . ':' . $hash,
                fn () => $this->merkleState->proof($hash, $this->merkleState->tree())
            );
            [$message, $rewrappedKeys] = (new KeyWrapping($this->config()))
                ->decryptAndGetRewrapped($hash, $leaf->wrappedKeys);
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/history/view',
                'created' => $leaf->created,
                'dir-publickeyhash' => Base64UrlSafe::encodeUnpadded(sodium_hex2bin($leaf->publicKeyHash)),
                'dir-signature' => $leaf->signature,
                'encrypted-message' => $leaf->contents,
                'message' => $message,
                'rewrapped-keys' => $rewrappedKeys === null ? null : (object) $rewrappedKeys,
                'witnesses' => $this->merkleState->getCosignatures($leaf->primaryKey),
            ] + $proof);
        });
    }
}
