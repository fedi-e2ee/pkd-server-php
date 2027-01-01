<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use DateMalformedStringException;
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    Meta\Route,
    Redirect,
    Scheduled\Witness,
    Traits\SnapshotTrait
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    TableException
};
use FediE2EE\PKDServer\Tables\{
    AuxData,
    Peers,
    Records\Peer,
    ReplicaHistory
};
use JsonException as BaseJsonException;
use Override;
use Random\RandomException;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use ParagonIE\PQCrypto\Exception\PQCryptoCompatException;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;
use Throwable;
use TypeError;
use function urlencode;

class ReplicaInfo implements RequestHandlerInterface
{
    use SnapshotTrait;

    /**
     * @throws CacheException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws SodiumException
     * @throws TableException
     */
    protected function getPeer(ServerRequestInterface $request): Peer
    {
        $peersTable = $this->table('Peers');
        if (!($peersTable instanceof Peers)) {
            throw new TypeError('peers table is not the right type');
        }
        $uniqueId = $request->getAttribute('replica_id');
        if (empty($uniqueId)) {
            throw new TableException('replica_id is missing');
        }
        $peer = $peersTable->getPeerByUniqueId((string) $uniqueId);
        if (!$peer->replicate) {
            throw new TableException('replication not enabled for peer');
        }
        return $peer;
    }

    /**
     * @throws BaseJsonException
     * @throws CacheException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    #[Route("/api/replica/{replica_id}")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $peer = $this->getPeer($request);
        } catch (TableException) {
            return (new Redirect('/api/replicas'))->respond();
        }
        $encoded = urlencode($peer->uniqueId);
        return $this->json([
            '!pkd-context' => 'fedi-e2ee:v1/api/replica-info',
            'time' => $this->time(),
            'replica-urls' => [
                '/api/replica/' . $encoded . '/actor/:actor_id',
                '/api/replica/' . $encoded . '/actor/:actor_id/keys',
                '/api/replica/' . $encoded . '/actor/:actor_id/key/:key_id',
                '/api/replica/' . $encoded . '/actor/:actor_id/auxiliary',
                '/api/replica/' . $encoded . '/actor/:actor_id/auxiliary/:aux_data_id',
                '/api/replica/' . $encoded . '/history',
                '/api/replica/' . $encoded . '/history/since/:last_hash',
                '/api/replica/' . $encoded . '/history/view/:hash',
            ]
        ]);
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function actor(ServerRequestInterface $request): ResponseInterface
    {
        return $this->lookup($request, 'info');
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function actorKeys(ServerRequestInterface $request): ResponseInterface
    {
        return $this->lookup($request, 'get-keys');
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function actorKey(ServerRequestInterface $request): ResponseInterface
    {
        return $this->lookup($request, 'key-info');
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function actorAuxiliary(ServerRequestInterface $request): ResponseInterface
    {
        return $this->lookup($request, 'aux-info');
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function actorAuxiliaryItem(ServerRequestInterface $request): ResponseInterface
    {
        return $this->lookup($request, 'get-aux');
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    private function lookup(ServerRequestInterface $request, string $operation): ResponseInterface
    {
        return $this->snapshot(function () use ($request, $operation) {
            try {
                $peer = $this->getPeer($request);
            } catch (TableException $e) {
                return $this->error($e->getMessage(), 404);
            }
            try {
                $witness = new Witness($this->config());
                $state = $witness->replay($peer);
            } catch (Throwable) {
                return $this->error('Replica state cannot be verified through this head', 503);
            }
            $actorId = (string) $request->getAttribute('actor_id');
            $actor = $state->actor($actorId);
            if ($actor === null) {
                return $this->error('Actor not found', 404);
            }
            $result = ['!pkd-context' => 'fedi-e2ee:v1/api/actor/' . $operation, 'actor-id' => $actorId];
            if ($operation === 'info') {
                return $this->json(
                    $result + [
                        'count-keys' => count($actor['keys']),
                        'count-aux' => count($actor['aux'])
                    ]
                );
            }
            $keys = in_array($operation, ['get-keys', 'key-info'], true);
            $list = in_array($operation, ['get-keys', 'aux-info'], true);
            if ($keys) {
                $records = $actor['keys'];
                $field = 'public-keys';
                $id = (string) $request->getAttribute('key_id');
            } else {
                $records = $actor['aux'];
                $field = 'auxiliary';
                $id = (string) $request->getAttribute('aux_data_id');
            }

            $hints = [];
            if ($keys && !empty($records)) {
                try {
                    $hints = $witness->keyHints($peer, $actorId);
                } catch (Throwable) {
                    return $this->error('Source key identifiers unavailable', 503);
                }
            }
            $storageId = null;
            if ($operation === 'get-aux') {
                $storageId = AuxData::normalizeAuxDataId($id);
            }

            $rows = [];
            $history = new ReplicaHistory($this->config());
            foreach ($records as $identity => $row) {
                $row += $history->evidence($peer, $row['record-root']);
                if ($keys) {
                    if (!isset($hints[$row['entry']])) {
                        return $this->error('Source key identifier unavailable for this enrollment', 503);
                    }
                    $row['key-id'] = $hints[$row['entry']];
                    if ($operation === 'key-info' && $row['key-id'] !== $id) {
                        continue;
                    }
                } elseif ($operation === 'get-aux') {
                    if ($identity !== $storageId) {
                        continue;
                    }
                    $row['aux-id'] = $id;
                }
                if ($list) {
                    unset($row['aux-data']);
                    $rows[] = $row;
                    continue;
                }
                return $this->json($result + $row + ['revoked' => null, 'revoke-root' => null]);
            }
            if (!$list) {
                return $this->error('Record not found', 404);
            }
            return $this->json($result + [
                'merkle-root' => $peer->latestRoot, 'tree-size' => (string) $peer->tree->getSize(),
                $field => $rows,
            ]);
        });
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function history(ServerRequestInterface $request): ResponseInterface
    {
        return $this->snapshot(function () use ($request) {
            try {
                $peer = $this->getPeer($request);
            } catch (TableException $e) {
                return $this->error($e->getMessage(), 404);
            }
            $history = new ReplicaHistory($this->config());
            $last = $history->getHistory($peer->getPrimaryKey(), 1);
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/history', 'current-time' => $this->time(),
                'witnesses' => $history->witnesses($peer, $peer->latestRoot),
                'created' => $last[0]['created'] ?? '0', 'merkle-root' => $peer->latestRoot,
                'tree-size' => (string) $peer->tree->getSize(),
            ]);
        });
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function historySince(ServerRequestInterface $request): ResponseInterface
    {
        return $this->snapshot(function () use ($request) {
            try {
                $peer = $this->getPeer($request);
            } catch (TableException $e) {
                return $this->error($e->getMessage(), 404);
            }
            $cursor = (string) $request->getAttribute('hash');
            $history = new ReplicaHistory($this->config());
            if ($cursor !== $this->config()->getParams()->getEmptyTreeRoot()) {
                try {
                    $history->record($peer, $cursor);
                } catch (TableException) {
                    return $this->error('Unknown history cursor', 404);
                }
            }
            $rows = $history->getHistorySince($peer->getPrimaryKey(), $cursor);
            $witness = new Witness($this->config());
            foreach ($rows as &$row) {
                try {
                    $row['message'] = $witness->disclose($peer, $row);
                } catch (Throwable) {
                    $row['message'] = null;
                }
                $row['rewrapped-keys'] = null;
            }
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/history/since',
                'current-time' => $this->time(),
                'records' => $rows,
            ]);
        });
    }

    /**
     * @throws DependencyException
     * @throws TableException
     */
    public function historyView(ServerRequestInterface $request): ResponseInterface
    {
        return $this->snapshot(function () use ($request) {
            try {
                $peer = $this->getPeer($request);
                $root = (string) $request->getAttribute('hash');
                $history = new ReplicaHistory($this->config());
                if ($root === $this->config()->getParams()->getEmptyTreeRoot()) {
                    return $this->json([
                        '!pkd-context' => 'fedi-e2ee:v1/api/history/view',
                        'tree-size' => '0',
                        'merkle-root' => $root,
                        'witnesses' => $history->witnesses($peer, $root)
                    ]);
                }
                $proof = $history->evidence($peer, $root);
                $record = $history->record($peer, $root);
            } catch (TableException $e) {
                return $this->error($e->getMessage(), 404);
            }
            try {
                $message = (new Witness($this->config()))->disclose($peer, $record);
            } catch (Throwable) {
                $message = null;
            }
            return $this->json(
                [
                    '!pkd-context' => 'fedi-e2ee:v1/api/history/view',
                    'message' => $message,
                    'witnesses' => $history->witnesses($peer, $root),
                    'rewrapped-keys' => null
                ] + $proof + $record
            );
        });
    }
}
