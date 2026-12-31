<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Protocol;

use DateMalformedStringException;
use Exception;
use FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap;
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    InputException,
    JsonException,
    NotImplementedException
};
use FediE2EE\PKD\Crypto\Protocol\HPKEAdapter;
use FediE2EE\PKD\Crypto\{
    SymmetricKey,
    UtilTrait
};
use FediE2EE\PKDServer\Dependency\HPKE;
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    TableException
};
use FediE2EE\PKDServer\ServerConfig;
use FediE2EE\PKDServer\Tables\Peers;
use FediE2EE\PKDServer\Traits\ConfigTrait;
use JsonException as BaseJsonException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\EasyDB\EasyDB;
use ParagonIE\HPKE\HPKEException;
use SensitiveParameter;
use SodiumException;
use function array_key_exists, is_int, is_null, is_string, json_decode, json_last_error_msg;

class KeyWrapping
{
    use ConfigTrait;
    use UtilTrait;

    private EasyDB $db;
    private HPKE $hpke;

    /**
     * @throws DependencyException
     */
    public function __construct(?ServerConfig $config = null)
    {
        $config = $config ?? $GLOBALS['pkdConfig'];
        $this->config = $config;
        $this->db = $config->getDb();
        $this->hpke = $config->getHPKE();
    }

    /**
     * Initiate a rewrapping of the symmetric keys associated with a record.
     *
     * @throws CacheException
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws HPKEException
     * @throws JsonException
     * @throws SodiumException
     * @throws TableException
     */
    public function rewrapSymmetricKeys(string $merkleRoot, ?AttributeKeyMap $keyMap = null): void
    {
        $peersTable = $this->table('Peers');
        if (!($peersTable instanceof Peers)) {
            throw new TableException('Could not load table: Peers');
        }

        $merkleLeafId = $this->db->cell(
            "SELECT merkleleafid FROM pkd_merkle_leaves WHERE root = ?",
            $merkleRoot
        );
        if (!is_int($merkleLeafId)) {
            throw new TableException('Merkle leaf not found for root');
        }

        // Do we need to fetch it from the pkd_merkle_leaves table?
        if (is_null($keyMap)) {
            $keyMap = $this->retrieveLocalWrappedKeys($merkleRoot);
        }

        // Okay, let's find the peers who are allowed to receive a copy:
        $candidates = $peersTable->getRewrapCandidates();
        if (empty($candidates)) {
            return;
        }

        // Rewrap the symmetric keys for our trusted replica peers (if any):
        foreach ($candidates as $peer) {
            $peersTable->rewrapKeyMap($peer, $keyMap, $merkleLeafId);
        }
    }

    /**
     * @throws CryptoException
     * @throws HPKEException
     * @throws JsonException
     * @throws TableException
     */
    public function retrieveLocalWrappedKeys(string $merkleRoot): AttributeKeyMap
    {
        $cipher = $this->db->cell(
            "SELECT wrappedkeys FROM pkd_merkle_leaves WHERE root = ?",
            $merkleRoot
        );
        if (!is_string($cipher)) {
            throw new TableException('Wrapped keys not stored on merkle leaf');
        }
        $plaintext = $this->hpkeUnwrap($cipher);
        return $this->deserializeKeyMap($plaintext);
    }

    /**
     * @throws BaseJsonException
     * @throws HPKEException
     */
    public function hpkeWrapSymmetricKeys(AttributeKeyMap $keyMap): string
    {
        return (new HPKEAdapter($this->hpke->cs))->seal(
            $this->hpke->encapsKey,
            $this->serializeKeyMap($keyMap)
        );
    }

    /**
     * @throws HPKEException
     */
    public function hpkeUnwrap(string $ciphertext): string
    {
        foreach ([$this->hpke, ...$this->hpke->retained] as $key) {
            try {
                return (new HPKEAdapter($key->cs))->open($key->decapsKey, $key->encapsKey, $ciphertext);
            } catch (Exception $e) {
                $lastError = $e;
            }
        }
        throw new HPKEException(
            'No local key could open the stored attributes',
            0,
            $lastError
        );
    }

    /**
     * @throws BaseJsonException
     */
    public function serializeKeyMap(AttributeKeyMap $keyMap): string
    {
        if ($keyMap->isEmpty()) {
            return '[]';
        }
        $collected = [];
        foreach ($keyMap->getAttributes() as $name) {
            $key = $keyMap->getKey($name);
            if (is_null($key)) {
                continue; // Should not happen since we're iterating over known attributes
            }
            $collected[$name] = Base64UrlSafe::encodeUnpadded($key->getBytes());
        }
        return self::jsonEncode($collected);
    }

    /**
     * @throws CryptoException
     * @throws JsonException
     */
    public function deserializeKeyMap(
        #[SensitiveParameter]
        string $plaintextJsonString
    ): AttributeKeyMap {
        $jsonObject = json_decode($plaintextJsonString, true);
        if (!is_array($jsonObject)) {
            throw new JsonException('Invalid json:' . json_last_error_msg());
        }
        $keyMap = new AttributeKeyMap();
        foreach ($jsonObject as $name => $value) {
            $key = new SymmetricKey(Base64UrlSafe::decodeNoPadding($value));
            $keyMap->addKey($name, $key);
        }
        return $keyMap;
    }

    /**
     * Usage:
     *
     * [$message, $rewrappedKeys] = $keyWrapping->decryptAndRewrapp
     *
     * @return array{array<string, mixed>|null, array<string, array<string, string>>|null}
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws HPKEException
     * @throws InputException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws TableException
     */
    public function decryptAndGetRewrapped(string $merkleRoot, ?string $wrappedKeys = null): array
    {
        $record = $this->db->cell('SELECT contents FROM pkd_merkle_leaves WHERE root = ?', $merkleRoot);
        if (!is_string($record)) {
            throw new TableException('Missing committed record');
        }
        $message = $this->unwrapLocalMessage($record, $wrappedKeys);
        if ($message === null) {
            return [$message, null];
        }
        if (in_array($message['action'], ['Checkpoint', 'RevokeKeyThirdParty'], true)) {
            return [$message, null];
        }
        return [$message, $this->getRewrappedFor($merkleRoot)];
    }

    /**
     * @return array<string, mixed>|null
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws HPKEException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws TableException
     */
    public function unwrapLocalMessage(string $encryptedMessage, ?string $wrappedKeys): ?array
    {
        $record = self::jsonDecode($encryptedMessage);
        if (in_array($record['action'], ['Checkpoint', 'RevokeKeyThirdParty'], true)) {
            return $record;
        }
        if ($wrappedKeys === null) {
            return null;
        }
        $keyMap = $this->deserializeKeyMap($this->hpkeUnwrap($wrappedKeys));
        foreach ($keyMap->getAttributes() as $field) {
            // Older bundles could include keys for absent fields.
            if (!isset($record['message'][$field])) {
                continue;
            }
            if ($field === 'time') {
                continue;
            }
            $key = $keyMap->getKey($field);
            if ($key === null) {
                throw new TableException('Missing attribute key for ' . $field);
            }
            $record['message'][$field] = $keyMap->getVersion()->getAttributeEncryption()->decryptAttribute(
                $field,
                Base64UrlSafe::decodeNoPadding($record['message'][$field]),
                $key,
                $record['recent-merkle-root']
            );
        }
        foreach (Payload::encryptedFields($record['action'], $record['message'] ?? []) as $field) {
            if (!in_array($field, $keyMap->getAttributes(), true)) {
                unset($record['message'][$field]);
            }
        }
        return $record;
    }

    /**
     * @return array<string, array<string, string>>
     * @throws InputException
     */
    public function getRewrappedFor(string $merkleRoot): array
    {
        $rewrappedFlat = $this->db->run(
            "SELECT
                    p.uniqueid,
                    rw.pkdattrname,
                    rw.rewrapped
                FROM pkd_merkle_leaf_rewrapped_keys rw
                JOIN pkd_merkle_leaves ml ON rw.leaf = ml.merkleleafid
                JOIN pkd_peers p ON rw.peer = p.peerid 
                WHERE ml.root = ?
                ORDER BY p.uniqueid ASC",
            $merkleRoot
        );
        $rewrappedShaped = [];
        foreach ($rewrappedFlat as $row) {
            self::assertAllArrayKeysExist(
                $row,
                'uniqueid',
                'pkdattrname',
                'rewrapped'
            );
            $uniqueid = $row['uniqueid'];
            $attr = $row['pkdattrname'];
            $rewrapped = $row['rewrapped'];
            if (!array_key_exists($uniqueid, $rewrappedShaped)) {
                $rewrappedShaped[$uniqueid] = [];
            }
            $rewrappedShaped[$row['uniqueid']][$attr] = $rewrapped;
        }
        return $rewrappedShaped;
    }
}
