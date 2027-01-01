<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tables;

use DateMalformedStringException;
use DateTimeImmutable;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Exceptions\CryptoException,
    Exceptions\JsonException,
    Exceptions\NotImplementedException,
    Merkle\InclusionProof,
    PublicKey
};
use FediE2EE\PKD\Crypto\Protocol\{
    Cosignature,
    HistoricalRecord,
    LogEntry
};
use FediE2EE\PKDServer\{
    Dependency\WrappedEncryptedRow,
    Exceptions\DependencyException,
    Exceptions\TableException,
    Protocol\Payload,
    Table
};
use FediE2EE\PKDServer\Tables\Records\{
    MerkleLeaf,
    Peer,
    ReplicaLeaf
};
use JsonException as BaseJsonException;
use Override;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use SodiumException;
use function date;

class ReplicaHistory extends Table
{
    #[Override]
    public function getCipher(): WrappedEncryptedRow
    {
        return new WrappedEncryptedRow($this->engine, 'pkd_replica_history');
    }

    #[Override]
    protected function convertKeyMap(AttributeKeyMap $inputMap): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $apiResponseRecord
     *
     * @throws DateMalformedStringException
     */
    public function createLeaf(
        array $apiResponseRecord,
        string $cosignature,
        InclusionProof $proof,
    ): ReplicaLeaf {
        return new ReplicaLeaf(
            $apiResponseRecord['merkle-root'],
            bin2hex(Base64UrlSafe::decodeNoPadding($apiResponseRecord['dir-publickeyhash'])),
            bin2hex(LogEntry::recordHash($apiResponseRecord['encrypted-message'])),
            $apiResponseRecord['dir-signature'],
            $apiResponseRecord['encrypted-message'],
            $cosignature,
            $proof,
            (new DateTimeImmutable('@' . $apiResponseRecord['created']))->format('Y-m-d H:i:s'),
            $apiResponseRecord['replicated'] ?? date('Y-m-d H:i:s'),
        );
    }

    /**
     * @throws BaseJsonException
     * @throws TableException
     */
    public function save(Peer $peer, ReplicaLeaf $leaf): void
    {
        $this->saveRow($peer, $leaf->toArray());
    }

    /**
     * @param Peer $peer
     * @param array<string, mixed> $params
     * @return void
     * @throws TableException
     */
    public function saveRow(Peer $peer, array $params): void
    {
        $params['peer'] = $peer->getPrimaryKey();
        $this->db->insert(
            'pkd_replica_history',
            $params
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     * @throws TableException
     */
    public function witnesses(Peer $peer, string $root): array
    {
        return $this->db->run(
            'SELECT witness, publickey, cosignature 
                FROM pkd_replica_witnesses
                WHERE peer = ? AND root = ? ORDER BY witness',
            $peer->getPrimaryKey(),
            $root
        );
    }

    /**
     * @throws CryptoException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     */
    public function saveWitness(Peer $peer, string $origin, PublicKey $key, string $token): void
    {
        $head = Cosignature::verifyCosignature($key, $token);
        if ($head['log-url'] !== $peer->logUrl()) {
            throw new TableException('Replica witness head mismatch');
        }
        if ($head['merkle-root'] !== $peer->latestRoot) {
            throw new TableException('Replica witness head mismatch');
        }
        if ($head['tree-size'] !== (string) $peer->tree->getSize()) {
            throw new TableException('Replica witness head mismatch');
        }
        $where = ['peer' => $peer->getPrimaryKey(), 'root' => $peer->latestRoot, 'witness' => $origin];
        $this->db->delete('pkd_replica_witnesses', $where);
        $this->db->insert('pkd_replica_witnesses', $where + [
            'publickey' => Payload::wireKey($key), 'cosignature' => $token,
        ]);
    }

    /**
     * @return array<string, string>
     *
     * @throws DateMalformedStringException
     * @throws SodiumException
     * @throws TableException
     */
    public function record(Peer $peer, string $root): array
    {
        $row = $this->db->row(
            'SELECT * FROM pkd_replica_history WHERE peer = ? AND root = ?',
            $peer->getPrimaryKey(),
            $root
        );
        if (!is_array($row)) {
            throw new TableException('Missing replicated entry');
        }
        return $this->formatHistory([$row])[0];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws JsonException
     * @throws SodiumException
     * @throws TableException
     */
    public function evidence(Peer $peer, string $root): array
    {
        $row = $this->db->row(
            'SELECT * FROM pkd_replica_history WHERE peer = ? AND root = ?',
            $peer->getPrimaryKey(),
            $root
        );
        if (!is_array($row)) {
            throw new TableException('Missing replicated entry');
        }
        $record = $this->formatHistory([$row])[0];
        $entry = HistoricalRecord::fromArray($record)->serializeForMerkle();
        return MerkleLeaf::proofFields($entry, $root, $peer->tree);
    }

    /**
     * @return list<array<string, string>>
     *
     * @throws DateMalformedStringException
     * @throws SodiumException
     */
    public function getHistory(int $peerID, int $limit = 100, int $offset = 0): array
    {
        $results = $this->db->run(
            "SELECT *
                FROM pkd_replica_history
                WHERE peer = ?
                ORDER BY replicahistoryid DESC
                LIMIT ? OFFSET ?",
            $peerID,
            $limit,
            $offset
        );
        return $this->formatHistory($results);
    }

    /**
     * @return list<array<string, string>>

     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws SodiumException
     */
    public function getHistorySince(int $peerID, string $hash, int $limit = 100, int $offset = 0): array
    {
        $afterId = $this->db->cell(
            "SELECT replicahistoryid FROM pkd_replica_history WHERE peer = ? AND root = ?",
            $peerID,
            $hash
        );
        if ($hash === $this->config()->getParams()->getEmptyTreeRoot()) {
            $afterId = 0;
        } elseif (empty($afterId)) {
            return [];
        }
        $results = $this->db->run(
            "SELECT *
                FROM pkd_replica_history
                WHERE peer = ? AND replicahistoryid > ?
                ORDER BY replicahistoryid
                LIMIT {$limit} OFFSET {$offset}",
            $peerID,
            $afterId
        );
        return $this->formatHistory($results);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, string>>
     * @throws SodiumException
     * @throws DateMalformedStringException
     */
    protected function formatHistory(array $rows): array
    {
        $return = [];
        foreach ($rows as $row) {
            $return[] = [
                'created' => (new DateTimeImmutable($row['created']))->format('U'),
                'dir-publickeyhash' => Base64UrlSafe::encodeUnpadded(sodium_hex2bin($row['publickeyhash'])),
                'dir-signature' => $row['signature'],
                'encrypted-message' => $row['contents'],
                'merkle-root' => $row['root'],
            ];
        }
        return $return;
    }
}
