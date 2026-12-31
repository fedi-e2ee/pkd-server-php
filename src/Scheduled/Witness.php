<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Scheduled;

use DateMalformedStringException;
use FediE2EE\PKD\Crypto\{
    Enums\ProtocolVersion,
    Exceptions\BundleException,
    Exceptions\CryptoException,
    Exceptions\HttpSignatureException,
    Exceptions\InputException,
    Exceptions\JsonException,
    Exceptions\NotImplementedException,
    HttpSignature,
    Merkle\Tree,
    Protocol\Cosignature,
    PublicKey
};
use FediE2EE\PKDServer\{
    Exceptions\CacheException,
    Exceptions\DependencyException,
    Exceptions\ProtocolException,
    Exceptions\TableException,
    Protocol\ReplayState,
    ServerConfig,
    Tables\Records\Peer,
    Tables\ReplicaHistory,
    Traits\ConfigTrait
};
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use JsonException as BaseJsonException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Random\RandomException;
use SodiumException;
use SplTempFileObject;
use Throwable;

class Witness
{
    use ConfigTrait;

    private readonly Client $http;

    public function __construct(ServerConfig $config, ?Client $http = null)
    {
        $this->config = $config;
        $this->http = $http ?? $config->getGuzzle();
    }

    /**
     * A single path component cannot change the configured peer's origin.
     *
     * @psalm-taint-escape ssrf
     */
    private static function pathSegment(string $value): string
    {
        return rawurlencode($value);
    }

    /**
     * @throws CacheException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws SodiumException
     * @throws TableException
     */
    public function run(): void
    {
        foreach ($this->peersTable()->listAll() as $peer) {
            if ($peer->cosign || $peer->replicate) {
                try {
                    $this->witnessFor($peer);
                } catch (Throwable $e) {
                    $this->config()->getLogger()->error($e->getMessage());
                }
            }
        }
    }

    /**
     * @param array<string, mixed>|null $post
     * @return array<string, mixed>
     *
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws GuzzleException
     * @throws HttpSignatureException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     */
    private function request(Peer $peer, string $path, string $context, ?array $post = null): array
    {
        $options = ['allow_redirects' => false, 'connect_timeout' => 5, 'timeout' => 15];
        if ($post !== null) {
            $options['json'] = $post;
        }
        $response = $this->http->request(
            $post === null ? 'GET' : 'POST',
            $peer->logUrl() . $path,
            $options
        );
        if ($response->getStatusCode() !== 200) {
            throw new ProtocolException('Unauthenticated peer response');
        }
        if (!(new HttpSignature())->verifyBody($peer->publicKey, $response, ['@status', 'content-type'])) {
            throw new ProtocolException('Unauthenticated peer response');
        }
        $data = self::jsonDecode((string) $response->getBody());
        if (($data['!pkd-context'] ?? '') !== 'fedi-e2ee:v1/api/' . $context) {
            throw new ProtocolException('Invalid peer response context');
        }
        return $data;
    }

    /**
     * @return array<string, string>
     *
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws GuzzleException
     * @throws HttpSignatureException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     */
    public function keyHints(Peer $peer, string $actorId): array
    {
        $list = $this->request(
            $peer,
            '/api/actor/' . self::pathSegment($actorId) . '/keys',
            'actor/get-keys'
        );
        if (($list['actor-id'] ?? null) !== $actorId) {
            throw new ProtocolException('Invalid source key list');
        }
        if (!is_array($list['public-keys'] ?? null)) {
            throw new ProtocolException('Invalid source key list');
        }
        $hints = [];
        foreach ($list['public-keys'] as $row) {
            if (!is_string($row['key-id'] ?? null)) {
                throw new ProtocolException('Invalid source key identifier');
            }
            if ($row['key-id'] === '') {
                throw new ProtocolException('Invalid source key identifier');
            }
            if (isset($hints[$row['entry']])) {
                throw new ProtocolException('Invalid source key identifier');
            }
            $hints[$row['entry']] = $row['key-id'];
        }
        return $hints;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProtocolException
     */
    public function getHashesSince(Peer $peer, ?string $cursor = null): array
    {
        return $this->request(
            $peer,
            '/api/history/since/' . self::pathSegment($cursor ?? $peer->latestRoot),
            'history/since'
        );
    }

    /**
     * Recheck source disclosures on every replay. Only encrypted records are durable.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     *
     * @throws BaseJsonException
     * @throws ProtocolException
     * @throws SodiumException
     */
    public function disclose(Peer $peer, array $record): array
    {
        $committed = json_decode($record['encrypted-message'], true, flags: JSON_THROW_ON_ERROR);
        if (in_array($committed['action'], ['Checkpoint', 'RevokeKeyThirdParty'], true)) {
            return $committed;
        }
        $root = $record['merkle-root'];
        $view = $this->request($peer, '/api/history/view/' . self::pathSegment($root), 'history/view');
        foreach (['encrypted-message', 'dir-signature', 'dir-publickeyhash'] as $field) {
            if ($view[$field] !== $record[$field]) {
                throw new ProtocolException('Source view differs from saved entry');
            }
        }
        $message = $view['message'] ?? throw new ProtocolException('Source disclosure unavailable');
        $expected = $committed;
        $expected['message'] = ReplayState::disclosure(
            $committed['action'],
            $committed['message'],
            $message['message'] ?? null,
            $committed['recent-merkle-root'] ?? ''
        );
        return $expected;
    }

    /**
     * @throws BaseJsonException
     * @throws BundleException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     * @throws TableException
     */
    public function replay(Peer $peer): ReplayState
    {
        $state = new ReplayState($this->config(), $peer->publicKey, $peer->logUrl(), $peer->getPrimaryKey());
        $history = new ReplicaHistory($this->config());
        while ($state->tree->getSize() < $peer->tree->getSize()) {
            $page = $history->getHistorySince(
                $peer->getPrimaryKey(),
                $state->tree->getEncodedRoot(),
                min(100, $peer->tree->getSize() - $state->tree->getSize())
            );
            if (!$page) {
                throw new ProtocolException('Missing local replay history');
            }
            foreach ($page as $row) {
                $row['message'] = $this->disclose($peer, $row);
                $state->append($row);
            }
        }
        if ($state->tree->getEncodedRoot() !== $peer->latestRoot) {
            throw new ProtocolException('Saved witness state differs from replay');
        }
        if ($peer->tree->getEncodedRoot() !== $peer->latestRoot) {
            throw new ProtocolException('Saved witness state differs from replay');
        }
        return $state;
    }

    /**
     * @throws BaseJsonException
     * @throws BundleException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     */
    private function fetchExtension(Peer $peer, ReplayState $state, int $size): SplTempFileObject
    {
        // Spill only encrypted replica rows to disk while validating the entire advertised prefix.
        $rows = new SplTempFileObject();
        $history = new ReplicaHistory($this->config());
        while ($state->tree->getSize() < $size) {
            $page = $this->getHashesSince($peer, $state->tree->getEncodedRoot());
            if (empty($page['records'])) {
                throw new ProtocolException('Incomplete peer history');
            }
            if (!array_is_list($page['records'])) {
                throw new ProtocolException('Incomplete peer history');
            }
            foreach ($page['records'] as $row) {
                $row['message'] ??= $this->disclose($peer, $row);
                $entry = $state->append($row);
                $leaf = $history->createLeaf($row, '', $state->tree->getInclusionProof($entry));
                $line = self::jsonEncode($leaf->toArray()) . "\n";
                if ($rows->fwrite($line) !== strlen($line)) {
                    throw new ProtocolException('Could not stage replica history');
                }
                if ($state->tree->getSize() === $size) {
                    break;
                }
            }
        }
        $rows->rewind();
        return $rows;
    }

    /**
     * @throws ProtocolException
     * @throws TableException
     */
    private function assertPeerUnchanged(Peer $peer, Peer $current): void
    {
        $error = 'Peer configuration or validated head changed during replay';
        if ($current->getPrimaryKey() !== $peer->getPrimaryKey()) {
            throw new ProtocolException($error);
        }
        if (!hash_equals($current->latestRoot, $peer->latestRoot)) {
            throw new ProtocolException($error);
        }
        if ($current->tree->getSize() !== $peer->tree->getSize()) {
            throw new ProtocolException($error);
        }
        if (!hash_equals($current->tree->getEncodedRoot(), $peer->latestRoot)) {
            throw new ProtocolException($error);
        }
        if ($current->logUrl() !== $peer->logUrl()) {
            throw new ProtocolException($error);
        }
        if ($current->publicKey->toString() !== $peer->publicKey->toString()) {
            throw new ProtocolException($error);
        }
        if ($current->cosign !== $peer->cosign) {
            throw new ProtocolException($error);
        }
        if ($current->replicate !== $peer->replicate) {
            throw new ProtocolException($error);
        }
    }

    /**
     * @throws BaseJsonException
     * @throws CacheException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     * @throws Throwable
     */
    protected function witnessFor(Peer $peer): void
    {
        $head = $this->request($peer, '/api/history', 'history');
        $size = Tree::decodeCoordinate($head['tree-size']);
        ProtocolVersion::V1->decodeMerkleRoot($head['merkle-root']);
        if ($size < $peer->tree->getSize()) {
            throw new ProtocolException('Peer history rolled back');
        }
        $state = $this->replay($peer);
        $rows = $this->fetchExtension($peer, $state, $size);
        $root = $state->tree->getEncodedRoot();
        if (!hash_equals($root, $head['merkle-root'])) {
            throw new ProtocolException('Replayed head differs from advertised head');
        }
        $encodedTree = Base64UrlSafe::encodeUnpadded($state->tree->toJson());
        $db = $this->config()->getDb();
        $token = null;
        $db->beginTransaction();
        try {
            // Validate the saved starting position again under the write lock.
            $db->run('UPDATE pkd_peers SET latestroot = latestroot WHERE peerid = ?', $peer->getPrimaryKey());
            $current = $this->peersTable()->getPeerByUniqueId($peer->uniqueId);
            $this->assertPeerUnchanged($peer, $current);

            $history = new ReplicaHistory($this->config());
            for ($index = $peer->tree->getSize(); $index < $size; ++$index) {
                $history->saveRow($current, self::jsonDecode($rows->fgets()));
            }
            $current->tree = $state->tree;
            $current->latestRoot = $root;
            $db->update('pkd_peers', [
                'latestroot' => $root,
                'incrementaltreestate' => $encodedTree,
            ], ['peerid' => $current->getPrimaryKey()]);
            foreach ($head['witnesses'] ?? [] as $evidence) {
                $origin = $evidence['witness'];
                $pinned = $db->cell('SELECT publickey FROM pkd_merkle_witnesses WHERE origin = ?', $origin);
                if (is_string($pinned) && $pinned !== '') {
                    $history->saveWitness(
                        $current,
                        $origin,
                        PublicKey::fromString($pinned),
                        $evidence['cosignature']
                    );
                }
            }
            if ($peer->cosign) {
                $keys = $this->config()->getSigningKeys();
                $token = (new Cosignature($state->tree))->cosign($keys->secretKey, $peer->logUrl());
                $history->saveWitness($current, $this->config()->getParams()->hostname, $keys->publicKey, $token);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        $peer->tree = $state->tree;
        $peer->latestRoot = $root;
        if ($token !== null) {
            $reply = $this->request(
                $peer,
                '/api/history/cosign/' . self::pathSegment($peer->latestRoot),
                'history/cosign',
                [
                    'witness' => $this->config()->getParams()->hostname,
                    'cosigned' => $token,
                ]
            );
            if (($reply['success'] ?? null) !== true) {
                throw new ProtocolException('Peer rejected witness cosignature');
            }
        }
    }
}
