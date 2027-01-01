<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tables;

use DateMalformedStringException;
use DateTimeImmutable;
use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Exceptions\CryptoException,
    HttpSignature,
    Protocol\HPKEAdapter,
    PublicKey
};
use FediE2EE\PKD\Crypto\Merkle\{
    IncrementalTree,
    Tree
};
use FediE2EE\PKDServer\{
    Dependency\WrappedEncryptedRow,
    Protocol\RewrapConfig,
    Table,
    Tables\Records\Peer
};
use FediE2EE\PKDServer\Exceptions\{
    DependencyException,
    ProtocolException,
    TableException
};
use JsonException;
use Override;
use ParagonIE\ConstantTime\{
    Base32,
    Base64UrlSafe
};
use ParagonIE\HPKE\HPKEException;
use Random\RandomException;
use SodiumException;
use Throwable;
use function is_null, random_bytes;

class Peers extends Table
{
    #[Override]
    public function getCipher(): WrappedEncryptedRow
    {
        return new WrappedEncryptedRow($this->engine, 'pkd_peers');
    }

    #[Override]
    protected function convertKeyMap(AttributeKeyMap $inputMap): array
    {
        return [];
    }

    public function getNextPeerId(): int
    {
        $maxId = $this->db->cell('SELECT MAX(peerid) FROM pkd_peers');
        if (empty($maxId)) {
            return 1;
        }
        return (int) $maxId + 1;
    }

    /**
     * @api
     *
     * @throws TableException
     * @throws RandomException
     */
    public function create(
        PublicKey $publicKey,
        string $hostname,
        bool $cosign = false,
        bool $replicate = false,
        ?RewrapConfig $rewrapConfig = null,
    ): Peer {
        // Get an unused unique id
        do {
            $newUniqueId = Base32::encodeUnpadded(random_bytes(20));
        } while (
            $this->db->exists(
                "SELECT count(peerid) FROM pkd_peers WHERE uniqueid = ?",
                $newUniqueId
            )
        );

        $peer = new Peer(
            $hostname,
            $newUniqueId,
            $publicKey,
            new IncrementalTree(),
            new Tree()->getEncodedRoot(),
            $cosign,
            $replicate,
            new DateTimeImmutable('NOW'),
            new DateTimeImmutable('NOW'),
            $rewrapConfig,
        );
        if (!$this->save($peer)) {
            throw new TableException('Failed to save peer');
        }
        return $peer;
    }

    /**
     * @api
     *
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws SodiumException
     * @throws TableException
     */
    public function getPeerByUniqueId(string $uniqueId): Peer
    {
        $peer = $this->db->row("SELECT * FROM pkd_peers WHERE uniqueid = ?", $uniqueId);
        if (empty($peer)) {
            throw new TableException('Peer not found: ' . $uniqueId);
        }
        $peerArray = self::assertArray($peer);
        if (is_null($peerArray['publickey'] ?? null)) {
            throw new TableException('Peer has no public key');
        }
        return $this->tableRowToPeer($peerArray);
    }

    /**
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws SodiumException
     * @throws TableException
     */
    public function getPeerByLogUrl(string $url): Peer
    {
        // Existing configurations store the bare hostname for a log at the HTTPS origin.
        if (!str_starts_with($url, 'https://')) {
            throw new TableException('Expected an HTTPS peer log URL');
        }
        $host = parse_url($url, PHP_URL_HOST);
        $origin = $host && $url === 'https://' . $host ? $host : $url;
        $row = $this->db->row('SELECT * FROM pkd_peers WHERE hostname = ? OR hostname = ?', $url, $origin);
        if (!$row) {
            throw new TableException('Unknown peer log URL');
        }
        $peer = $this->tableRowToPeer(self::assertArray($row));
        if ($peer->logUrl() !== $url) {
            throw new TableException('Peer log URL mismatch');
        }
        return $peer;
    }

    /**
     * @throws ProtocolException
     */
    public function assertCurrentCheckpointKey(Peer $peer, PublicKey $signer): void
    {
        try {
            $response = $this->config()->getGuzzle()->get($peer->logUrl() . '/api/info', [
                'allow_redirects' => false,
                'timeout' => 5,
            ]);
            $info = self::jsonDecode((string) $response->getBody());
            if ($response->getStatusCode() !== 200) {
                throw new ProtocolException('Peer key differs from checkpoint signer');
            }
            if (($info['!pkd-context'] ?? '') !== 'fedi-e2ee:v1/api/info') {
                throw new ProtocolException('Peer key differs from checkpoint signer');
            }
            if (!(new HttpSignature())->verifyBody($signer, $response, ['@status', 'content-type'])) {
                throw new ProtocolException('Peer key differs from checkpoint signer');
            }
            if (!hash_equals($signer->toString(), PublicKey::fromString($info['public-key'])->toString())) {
                throw new ProtocolException('Peer key differs from checkpoint signer');
            }
        } catch (Throwable $e) {
            throw new ProtocolException('Could not authenticate current checkpoint key', 0, $e);
        }
    }

    public function getPeer(string $hostname): Peer
    {
        $peer = $this->db->row("SELECT * FROM pkd_peers WHERE hostname = ?", $hostname);
        if (empty($peer)) {
            throw new TableException('Peer not found: ' . $hostname);
        }
        $peerArray = self::assertArray($peer);
        if (is_null($peerArray['publickey'] ?? null)) {
            throw new TableException('Peer has no public key');
        }

        return $this->tableRowToPeer($peerArray);
    }

    /**
     * @param array<string, mixed> $peer
     * @throws DateMalformedStringException
     * @throws CryptoException
     * @throws SodiumException
     */
    protected function tableRowToPeer(array $peer): Peer
    {
        // When we first add a peer, we start with an incremental tree:
        if (empty($peer['incrementaltreestate'])) {
            $tree = new IncrementalTree();
        } else {
            $tree = IncrementalTree::fromJson(
                Base64UrlSafe::decodeNoPadding($peer['incrementaltreestate'])
            );
        }

        return new Peer(
            $peer['hostname'],
            $peer['uniqueid'],
            PublicKey::fromString($peer['publickey']),
            $tree,
            $peer['latestroot'],
            (bool) $peer['cosign'],
            (bool) $peer['replicate'],
            new DateTimeImmutable($peer['created']),
            new DateTimeImmutable($peer['modified']),
            is_null($peer['rewrap']) ? null : RewrapConfig::fromJson($peer['rewrap']),
            (int) $peer['peerid'],
        );
    }

    /**
     * @api
     * @return array<int, Peer>
     *
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws SodiumException
     */
    public function listAll(): array
    {
        $peerList = [];
        foreach ($this->db->run("SELECT * FROM pkd_peers") as $peer) {
            if (!is_null($peer['publickey'])) {
                $peerList[] = $this->tableRowToPeer($peer);
            }
        }
        return $peerList;
    }

    /**
     * Lists which peers we replicate.
     *
     * @return Peer[]
     *
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws SodiumException
     */
    public function listReplicatingPeers(): array
    {
        $peerList = [];
        foreach ($this->db->run("SELECT * FROM pkd_peers WHERE replicate") as $peer) {
            if (!is_null($peer['publickey'])) {
                $peerList[] = $this->tableRowToPeer($peer);
            }
        }
        return $peerList;
    }

    /**
     * @throws JsonException
     * @throws TableException
     */
    public function save(Peer $peer): bool
    {
        if ($peer->hasPrimaryKey()) {
            $this->db->update('pkd_peers', $peer->toArray(), ['peerid' => $peer->getPrimaryKey()]);
        } else {
            $peer->primaryKey = $this->getNextPeerId();
            $this->db->insert('pkd_peers', $peer->toArray());
        }
        return true;
    }

    /**
     * @return array<int, Peer>
     *
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws SodiumException
     */
    public function getRewrapCandidates(): array
    {
        $rows = $this->db->run(
            "SELECT
                    *
                FROM 
                    pkd_peers 
                WHERE 
                    replicate 
                    AND rewrap IS NOT NULL"
        );
        $peers = [];
        foreach ($rows as $row) {
            if (!is_null($row['publickey'])) {
                $peers[] = $this->tableRowToPeer($row);
            }
        }
        return $peers;
    }

    /**
     * @throws DependencyException
     * @throws HPKEException
     * @throws TableException
     */
    public function rewrapKeyMap(Peer $peer, AttributeKeyMap $keyMap, int $leafId): void
    {
        if (is_null($peer->wrapConfig)) {
            return;
        }
        $cs = $peer->wrapConfig->getCipherSuite();
        $encapsKey = $peer->wrapConfig->getEncapsKey();
        $adapter = (new HPKEAdapter($cs));
        foreach ($keyMap->getAttributes() as $attr) {
            // Are we replacing or inserting?
            $exists = $this->db->exists(
                "SELECT count(rewrappedkeyid) 
                    FROM pkd_merkle_leaf_rewrapped_keys
                    WHERE peer = ? AND leaf = ? AND pkdattrname = ?",
                $peer->getPrimaryKey(),
                $leafId,
                $attr
            );
            $key = $keyMap->getKey($attr);
            if (is_null($key)) {
                continue; // Should not happen since we're iterating over known attributes
            }
            $ciphertext = $adapter->seal($encapsKey, $key->getBytes());
            if ($exists) {
                $this->db->update(
                    'pkd_merkle_leaf_rewrapped_keys',
                    [
                        'rewrapped' => $ciphertext,
                    ],
                    [
                        'peer' => $peer->getPrimaryKey(),
                        'leaf' => $leafId,
                        'pkdattrname' => $attr,
                    ]
                );
            } else {
                $this->db->insert(
                    'pkd_merkle_leaf_rewrapped_keys',
                    [
                        'peer' => $peer->getPrimaryKey(),
                        'leaf' => $leafId,
                        'pkdattrname' => $attr,
                        'rewrapped' => $ciphertext,
                    ]
                );
            }
        }
    }
}
