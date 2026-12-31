<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tables;

use DateMalformedStringException;
use DateTimeImmutable;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Protocol\Cosignature,
    PublicKey
};
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    InputException,
    JsonException,
    NotImplementedException
};
use FediE2EE\PKD\Crypto\Merkle\{
    InclusionProof,
    IncrementalTree,
    Tree
};
use FediE2EE\PKDServer\{
    Dependency\WrappedEncryptedRow,
    Table,
    Tables\Records\MerkleLeaf
};
use FediE2EE\PKDServer\Exceptions\{
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
};
use FediE2EE\PKDServer\Protocol\{
    KeyWrapping,
    Payload
};
use JsonException as BaseJsonException;
use Override;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\HPKEException;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use PDOException;
use Random\RandomException;
use SodiumException;
use Throwable;
use function hash_equals, in_array, is_null, random_int, usleep;

/**
 * Merkle State management
 *
 * Insert new leaves
 */
class MerkleState extends Table
{
    #[Override]
    public function getCipher(): WrappedEncryptedRow
    {
        return new WrappedEncryptedRow(
            $this->engine,
            'pkd_merkle_leaves',
            false,
            'merkleleafid'
        );
    }

    /**
     * MerkleState has no encrypted fields.
     */
    #[Override]
    protected function convertKeyMap(AttributeKeyMap $inputMap): array
    {
        return [];
    }

    /**
     * Return the witness data (including public key) for a given origin
     *
     * @param string $origin
     * @return array<string, mixed>
     * @throws TableException
     */
    public function getWitnessByOrigin(string $origin): array
    {
        /** @var array<string, mixed> $witness */
        $witness = $this->db->row(
            "SELECT * FROM pkd_merkle_witnesses WHERE origin = ?",
            $origin
        );
        if (!$witness) {
            throw new TableException('Witness not found for ' . $origin);
        }
        return $witness;
    }

    /**
     * @api
     *
     * @param string $origin
     * @param string $merkleRoot
     * @param string $cosignature
     * @return bool
     *
     * @throws BaseJsonException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     * @throws TableException
     * @throws Throwable
     */
    public function addWitnessCosignature(string $origin, string $merkleRoot, string $cosignature): bool
    {
        // Throw if witness is not in allow-list:
        $witness = $this->getWitnessByOrigin($origin);

        // Ensure we're dealing with a valid cosignature
        $pk = PublicKey::fromString($witness['publickey']);

        // This will throw if the signature is invalid:
        $tmp = Cosignature::verifyCosignature($pk, $cosignature);
        if (!hash_equals($tmp['merkle-root'], $merkleRoot)) {
            throw new ProtocolException('Cosignature Merkle root mismatch');
        }

        if ($tmp['log-url'] !== $this->config()->getParams()->logUrl) {
            throw new ProtocolException('Cosignature log URL mismatch');
        }
        $empty = $merkleRoot === $this->config()->getParams()->getEmptyTreeRoot();
        $leaf = $empty ? null : $this->getLeafByRoot($merkleRoot);
        if (!$empty && !$leaf) {
            throw new ProtocolException('Unknown cosigned root');
        }
        $size = $empty ? 0 : (int) $this->db->cell(
            'SELECT COUNT(*) FROM pkd_merkle_leaves WHERE merkleleafid <= ?',
            $leaf->primaryKey
        );
        if ((string) $size !== $tmp['tree-size']) {
            throw new ProtocolException('Cosignature tree size mismatch');
        }
        $this->db->beginTransaction();
        try {
            $this->lockPosition();
            // Keep one verified token per witness and head, including the leafless empty head.
            $where = ['witness' => $witness['witnessid'], 'leaf' => $leaf?->primaryKey];
            $existing = $this->db->row(
                'SELECT cosignatureid, cosignature FROM pkd_merkle_witness_cosignatures WHERE witness = ? AND ' .
                    ($empty ? 'leaf IS NULL' : 'leaf = ?'),
                $witness['witnessid'],
                ...($empty ? [] : [$leaf->primaryKey])
            );
            if (!$existing) {
                $this->db->insert(
                    'pkd_merkle_witness_cosignatures',
                    $where + ['cosignature' => $cosignature]
                );
            } else {
                $existing = self::assertArray($existing);
                $previous = self::jsonDecode($existing['cosignature']);
                if ((int) $tmp['current-time'] > (int) $previous['current-time']) {
                    $this->db->update(
                        'pkd_merkle_witness_cosignatures',
                        ['cosignature' => $cosignature],
                        ['cosignatureid' => $existing['cosignatureid']]
                    );
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCosignatures(?int $leafId): array
    {
        $cosigs = $this->db->run(
            "SELECT
                    w.origin AS witness,
                    w.publickey,
                    c.cosignature,
                    c.created
                FROM pkd_merkle_witness_cosignatures c 
                JOIN pkd_merkle_witnesses w ON c.witness = w.witnessid
                WHERE " . ($leafId === null ? "c.leaf IS NULL" : "c.leaf = ?") . " ORDER BY c.cosignatureid",
            ...($leafId === null ? [] : [$leafId])
        );
        if (empty($cosigs)) {
            return [];
        }
        return $cosigs;
    }

    public function countCosignatures(int $leafId): int
    {
        $count = $this->db->cell(
            "SELECT count(*) FROM pkd_merkle_witness_cosignatures WHERE leaf = ?",
            $leafId
        );
        if (!$count) {
            return 0;
        }
        return (int) $count;
    }

    /**
     * @api
     *
     * @throws DependencyException
     * @throws SodiumException
     */
    public function getLatestRoot(): string
    {
        $result = $this->db->cell(
            "SELECT root FROM pkd_merkle_leaves ORDER BY merkleleafid DESC LIMIT 1"
        );
        if (empty($result)) {
            return new Tree([], $this->config()->getParams()->hashAlgo)->getEncodedRoot();
        }
        return (string) $result;
    }

    private static function isRetryable(PDOException $e): bool
    {
        if (in_array($e->getCode(), ['40001', '40P01'], true)) {
            return true;
        }
        return in_array($e->errorInfo[1] ?? null, [5, 6, 1205, 1213], true);
    }

    /**
     * Insert leaf with retry logic for deadlocks
     *
     * @param MerkleLeaf $leaf        Record to be added
     * @param callable $inTransaction Function to call if Merkle Tree successfully updated
     * @param int $maxRetries         Maximum number of retries if Merkle Tree is locked
     * @return bool
     *
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws NotImplementedException
     * @throws RandomException
     * @throws SodiumException
     *
     * @api
     */
    public function insertLeaf(MerkleLeaf $leaf, callable $inTransaction, int $maxRetries = 20): bool
    {
        if ($this->db->inTransaction()) {
            throw new ConcurrentException('Append requires its own transaction');
        }
        for ($attempt = 1; ; ++$attempt) {
            $this->db->beginTransaction();
            try {
                $this->insertLeafInternal($leaf, $inTransaction);
                return $this->db->commit();
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                if (!$e instanceof PDOException) {
                    throw $e;
                }
                if (!self::isRetryable($e)) {
                    throw $e;
                }
                if ($attempt >= $maxRetries) {
                    throw $e;
                }
                usleep(random_int(10000, 100000));
            }
        }
    }

    /**
     * @api
     */
    public function getLeafByRoot(string $root): ?MerkleLeaf
    {
        $data = $this->db->row(
            "SELECT
                    merkleleafid, root, contents, contenthash, signature, publickeyhash, inclusionproof, wrappedkeys, created
                FROM pkd_merkle_leaves
                WHERE root = ?",
            $root
        );
        if (empty($data)) {
            return null;
        }
        return $this->cacheLeaf(self::assertArray($data));
    }

    /**
     * @api
     */
    public function getLeafByID(int $primaryKey): ?MerkleLeaf
    {
        $data = $this->db->row(
            "SELECT
                    merkleleafid, root, contents, contenthash, signature, publickeyhash, inclusionproof, wrappedkeys, created
                FROM pkd_merkle_leaves
                WHERE merkleleafid = ?",
            $primaryKey
        );
        if (empty($data)) {
            return null;
        }
        return $this->cacheLeaf(self::assertArray($data));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws DateMalformedStringException
     * @throws JsonException
     */
    protected function cacheLeaf(array $data): MerkleLeaf
    {
        $leaf = new MerkleLeaf(
            $data['contents'],
            $data['contenthash'],
            $data['signature'],
            $data['publickeyhash'],
            is_null($data['inclusionproof'])
                ? null
                : InclusionProof::fromString($data['inclusionproof']),
            (new DateTimeImmutable($data['created']))->format('U'),
            $data['wrappedkeys'],
            $data['merkleleafid']
        );
        return $leaf;
    }

    /**
     * @api
     * @return array<int, array<string, mixed>>
     *
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws HPKEException
     * @throws InputException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     */
    public function getHashesSince(string $oldRoot, int $limit, int $offset = 0): array
    {
        $cursor = $this->historyCursor($oldRoot);
        if ($cursor === null) {
            return [];
        }
        return $this->getHashesAfter($cursor, $limit, $offset);
    }

    /**
     * @throws DependencyException
     */
    public function historyCursor(string $root): ?int
    {
        if ($root === $this->config()->getParams()->getEmptyTreeRoot()) {
            return 0;
        }
        $id = $this->db->cell('SELECT merkleleafid FROM pkd_merkle_leaves WHERE root = ?', $root);
        if (!$id) {
            return null;
        }
        return (int) $id;
    }

    /**
     * @return list<array<string, mixed>>
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws HPKEException
     * @throws InputException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     */
    public function getHashesAfter(int $oldRootID, int $limit, int $offset = 0): array
    {
        $oldRecords = $this->db->run(
            "SELECT publickeyhash, contents, contenthash, wrappedkeys, root, created, signature
            FROM pkd_merkle_leaves
            WHERE merkleleafid > ?
            ORDER BY merkleleafid
            LIMIT ? OFFSET ?",
            $oldRootID,
            $limit,
            $offset
        );
        $return = [];
        $keyWrapping = new KeyWrapping($this->config());
        foreach ($oldRecords as $row) {
            [$message, $rewrappedKeys] = $keyWrapping->decryptAndGetRewrapped(
                $row['root'],
                $row['wrappedkeys'] ?? null
            );
            $return[] = [
                'created' => (new DateTimeImmutable($row['created']))->format('U'),
                'encrypted-message' => $row['contents'],
                'dir-publickeyhash' => Base64UrlSafe::encodeUnpadded(sodium_hex2bin($row['publickeyhash'])),
                'dir-signature' => $row['signature'],
                'message' => $message,
                'merkle-root' => $row['root'],
                'rewrapped-keys' => $rewrappedKeys === null ? null : (object) $rewrappedKeys,
            ];
        }
        return $return;
    }

    /**
     * Internal processing for insertLeaf() above.
     *
     * @throws BaseJsonException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws PDOException
     * @throws SodiumException
     */
    public function lockPosition(): void
    {
        if (!$this->db->inTransaction()) {
            throw new ConcurrentException('Directory write lock requires a transaction');
        }
        // The first write serializes concurrent initialization, including on SQLite.
        $sql = 'INSERT INTO pkd_merkle_state (singleton) VALUES (1) ';
        $this->db->exec($sql . ($this->db->getDriver() === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE singleton = 1'
            : 'ON CONFLICT (singleton) DO UPDATE SET singleton = 1'));
    }

    /**
     * @throws BaseJsonException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     * @throws TableException
     */
    protected function insertLeafInternal(MerkleLeaf $leaf, callable $inTransaction): void
    {
        $this->lockPosition();
        $tree = $this->tree();
        $prevRoot = $tree->getEncodedRoot();
        $record = $leaf->getContents();
        $replay = null;
        if ($record['action'] !== 'RevokeKeyThirdParty') {
            $replay = hash('sha256', Payload::signatureInput($leaf->contents));
            $time = $record['message']['time'] ?? null;
            if (!is_string($time)) {
                throw new ProtocolException('Invalid or stale message timestamp');
            }
            if ((string) (int) $time !== $time) {
                throw new ProtocolException('Invalid or stale message timestamp');
            }
            if (abs($this->config()->now() - (int) $time) > 2592000) {
                throw new ProtocolException('Invalid or stale message timestamp');
            }
            if ($this->db->exists('SELECT 1 FROM pkd_merkle_leaves WHERE replay_id = ?', $replay)) {
                throw new ProtocolException('Message has already been processed');
            }
            if ($record['action'] !== 'Checkpoint') {
                $this->assertRecentMerkleRoot($record['recent-merkle-root']);
            } elseif ($tree->getSize() === 0) {
                if (!hash_equals($prevRoot, $record['message']['to-validated-root'])) {
                    throw new ProtocolException('Invalid empty checkpoint head');
                }
            } else {
                $this->assertRecentMerkleRoot($record['message']['to-validated-root']);
            }
        }
        $entry = $leaf->serializeForMerkle();
        $tree->addLeaf($entry);
        $root = $tree->getEncodedRoot();
        $proof = $tree->getInclusionProof($entry);
        $id = $this->db->insertReturnId(
            'pkd_merkle_leaves',
            [
                'publickeyhash' => $leaf->publicKeyHash,
                'contenthash' => $leaf->contentHash,
                'signature' => $leaf->signature,
                'contents' => $leaf->contents,
                'inclusionproof' => self::jsonEncode($proof),
                'wrappedkeys' => $leaf->wrappedKeys,
                'root' => $root,
                'prev_root' => $prevRoot,
                'replay_id' => $replay,
            ],
            $this->db->getDriver() === 'pgsql'
                ? 'pkd_merkle_leaves_merkleleafid_seq'
                : ''
        );
        $leaf->setPrimaryKey((int) $id);
        $inTransaction($root);
        $this->db->update(
            'pkd_merkle_state',
            [
                'merkle_state' => Base64UrlSafe::encodeUnpadded($tree->toJson()),
            ],
            ['singleton' => 1]
        );
    }

    /**
     * @throws CryptoException
     * @throws SodiumException
     * @throws TableException
     * @return array<string, mixed>
     */
    public function proof(string $recordRoot, IncrementalTree $tree): array
    {
        $leaf = $this->getLeafByRoot($recordRoot);
        if (!$leaf) {
            throw new TableException('Missing enrollment leaf');
        }
        return MerkleLeaf::proofFields($leaf->serializeForMerkle(), $recordRoot, $tree);
    }

    /**
     * @return IncrementalTree
     * @throws CryptoException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws SodiumException
     * @throws TableException
     */
    public function tree(): IncrementalTree
    {
        $state = $this->db->cell('SELECT merkle_state FROM pkd_merkle_state WHERE singleton = 1');
        if (!$state) {
            if ($this->db->exists('SELECT 1 FROM pkd_merkle_leaves LIMIT 1')) {
                throw new TableException('Missing tree state for existing entries');
            }
            return new IncrementalTree([], $this->config()->getParams()->hashAlgo);
        }
        if (!is_string($state)) {
            throw new TableException('Invalid stored tree state');
        }
        return IncrementalTree::fromJson(Base64UrlSafe::decodeNoPadding($state));
    }
}
