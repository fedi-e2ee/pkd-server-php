<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tables;

use DateMalformedStringException;
use DateTimeImmutable;
use FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap;
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    InputException,
    NetworkException,
    NotImplementedException
};
use FediE2EE\PKD\Crypto\Protocol\Actions\{
    AddAuxData,
    RevokeAuxData
};
use FediE2EE\PKD\Crypto\Protocol\Bundle;
use FediE2EE\PKD\Extensions\ExtensionException;
use FediE2EE\PKDServer\Dependency\WrappedEncryptedRow;
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
};
use FediE2EE\PKDServer\Protocol\Payload;
use FediE2EE\PKDServer\Table;
use FediE2EE\PKDServer\Tables\Records\MerkleLeaf;
use FediE2EE\PKDServer\Traits\{
    AuxDataIdTrait,
    ProtocolMethodTrait
};
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Override;
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\CipherSweet\BlindIndex;
use ParagonIE\CipherSweet\Exception\{
    ArrayKeyException,
    BlindIndexNotFoundException,
    CipherSweetException,
    CryptoOperationException,
    InvalidCiphertextException
};
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use SodiumException;
use function hash_equals, is_null, is_string, json_decode;

class AuxData extends Table
{
    use AuxDataIdTrait;
    use ProtocolMethodTrait;

    #[Override]
    public function getCipher(): WrappedEncryptedRow
    {
        return new WrappedEncryptedRow(
            $this->engine,
            'pkd_actors_auxdata',
            false,
            'actorauxdataid'
        )
            ->addTextField('auxdata')
            ->addBlindIndex('auxdata', new BlindIndex('auxdata_idx', [], 16, true))
        ;
    }

    /**
     * @throws TableException
     */
    #[Override]
    protected function convertKeyMap(AttributeKeyMap $inputMap): array
    {
        $key = $inputMap->getKey('aux-data');
        if (is_null($key)) {
            throw new TableException('Missing required key: aux-data');
        }
        return [
            'auxdata' => $this->convertKey($key),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     * @throws DateMalformedStringException
     */
    public function getAuxDataForActor(int $actorId): array
    {
        $results = [];
        $query = $this->db->run(
            "SELECT
                ad.actorauxdataid,
                ad.auxdatatype,
                ad.auxdata,
                ad.auxdataid,
                ad.wrap_auxdata,
                mli.root AS recordroot,
                mli.created AS inserttime
            FROM pkd_actors_auxdata ad
            LEFT JOIN pkd_merkle_leaves mli ON mli.merkleleafid = ad.insertleaf
            WHERE
                ad.actorid = ? AND ad.trusted",
            $actorId
        );
        foreach ($query as $row) {
            $insertTime = new DateTimeImmutable((string) $row['inserttime'])->getTimestamp();
            $results[] = [
                'record-root' => $row['recordroot'],
                'aux-id' => $row['auxdataid'],
                'aux-type' => $row['auxdatatype'],
                'created' => (string) $insertTime,
            ];
        }
        return $results;
    }

    /**
     * @api
     * @return array<string, mixed>
     *
     * @throws CipherSweetException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws SodiumException
     */
    public function getAuxDataById(int $actorId, string $auxId): array
    {
        $row = $this->db->row(
            "SELECT
                ad.actorauxdataid,
                ad.auxdata,
                ad.auxdataid,
                ad.wrap_auxdata,
                ad.auxdatatype,
                ad.trusted,
                mli.root AS insertmerkleroot,
                mli.inclusionproof,
                mlr.root AS revokemerkleroot,
                mli.created AS inserttime,
                mlr.created AS revoketime
            FROM pkd_actors_auxdata ad
            LEFT JOIN pkd_merkle_leaves mli ON mli.merkleleafid = ad.insertleaf
            LEFT JOIN pkd_merkle_leaves mlr ON mlr.merkleleafid = ad.revokeleaf
            WHERE
                ad.actorid = ? AND ad.auxdataid = ? AND ad.trusted",
            $actorId,
            $auxId
        );
        if (!$row) {
            return [];
        }
        $row = self::assertArray($row);
        $decrypted = $this->getCipher()->decryptRow(self::rowToStringArray($row));
        $insertTime = (string) new DateTimeImmutable(
            self::decryptedString($decrypted, 'inserttime')
        )->getTimestamp();
        $revokeTime = is_string($row['revoketime'])
            ? (string) new DateTimeImmutable($row['revoketime'])->getTimestamp()
            : null;
        $inclusionProof = null;
        if (is_string($decrypted['inclusionproof'])) {
            $inclusionProof =  self::jsonDecode($decrypted['inclusionproof']);
        }
        return [
            'aux-data' => $decrypted['auxdata'],
            'aux-id' => $auxId,
            'aux-type' => $decrypted['auxdatatype'],
            'created' => $insertTime,
            'inclusion-proof' => $inclusionProof,
            'merkle-root' => $decrypted['insertmerkleroot'],
            'revoked' => $revokeTime,
            'revoke-root' => $row['revokemerkleroot'],
        ];
    }

    /**
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function addAuxData(Payload $payload, string $outerActor): bool
    {
        return $this->protocolMethod(
            $payload,
            'AddAuxData',
            fn (MerkleLeaf $leaf, Payload $payload) =>
                $this->addAuxDataCallback($leaf, $payload, $outerActor)
        );
    }

    /**
     * @throws ArrayKeyException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws ExtensionException
     * @throws GuzzleException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    protected function addAuxDataCallback(MerkleLeaf $leaf, Payload $payload, string $outerActor): bool
    {
        $publicKeyTable = $this->table('PublicKeys');
        if (!($publicKeyTable instanceof PublicKeys)) {
            throw new TableException('Public Keys table could not be loaded');
        }

        $rawJson = $payload->rawJson;
        $decoded = json_decode($rawJson, true);


        $decrypted = $payload->decrypt($decoded['recent-merkle-root']);
        if (!($decrypted instanceof AddAuxData)) {
            throw new ProtocolException('Invalid message type');
        }
        $actionData = $decrypted->toArray();

        // Explicit check that the outer actor (from ActivityPub) matches the protocol message
        $this->explicitOuterActorCheck($outerActor, $actionData['actor']);

        $sm = Bundle::fromJson($rawJson)->toSignedMessage();

        /** @var Actors $actorTable */
        $actorTable = $this->table('Actors');
        $actor = $actorTable->searchForActor($actionData['actor']);
        if (is_null($actor)) {
            throw new ProtocolException('Actor not found');
        }

        $candidatePublicKeys = $publicKeyTable->getPublicKeysFor(
            actorName: $actor->actorID,
            keyId: $decoded['key-id'] ?? ''
        );

        $signatureIsValid = false;
        foreach ($candidatePublicKeys as $row) {
            if ($sm->verify($row['public-key'])) {
                $signatureIsValid = true;
                break;
            }
        }
        if (!$signatureIsValid) {
            throw new ProtocolException('Invalid signature');
        }
        $type = $actionData['aux-type'];
        $data = $actionData['aux-data'];
        $allowed = $this->config()->getAuxDataTypeAllowList();
        $registry = $this->config()->getAuxDataRegistry();

        // If the registry isn't allow-listed, this will throw:
        $ext = $registry->get($type, $allowed);

        // Make sure the data is valid for this aux-data type:
        if (!$ext->isValid($data)) {
            throw new ProtocolException('Invalid aux-data: ' . $ext->getRejectionReason());
        }

        // We are now positive the data is acceptable:
        $encryptor = $this->getCipher();
        $maxId = (int) $this->db->cell("SELECT MAX(actorauxdataid) FROM pkd_actors_auxdata");
        $nextId = $maxId + 1;
        $auxDataId = self::getAuxDataId($type, $data);
        if (isset($actionData['aux-id']) && !hash_equals($actionData['aux-id'], $auxDataId)) {
            throw new ProtocolException('Auxiliary data identifier mismatch');
        }
        if ($this->db->exists(
            'SELECT 1 FROM pkd_actors_auxdata WHERE actorid = ? AND auxdataid = ? AND trusted',
            $actor->getPrimaryKey(),
            $auxDataId
        )) {
            throw new ProtocolException('Auxiliary data already active');
        }
        $plaintextRow = $encryptor->wrapBeforeEncrypt(
            [
                'actorauxdataid' => $nextId,
                'actorid' => $actor->getPrimaryKey(),
                'auxdatatype' => $type,
                'auxdata' => $data,
                'auxdataid' => $auxDataId,
                'insertleaf' => $leaf->getPrimaryKey(),
                'trusted' => 1
            ],
            $this->convertKeyMap($payload->keyMap)
        );
        [$rowToInsert, $blindIndexes] = $encryptor->prepareRowForStorage($plaintextRow);
        $rowToInsert['auxdata_idx'] = self::blindIndexValue($blindIndexes['auxdata_idx'] ?? '');
        $this->db->insert(
            'pkd_actors_auxdata',
            $rowToInsert
        );
        return true;
    }

    /**
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    public function revokeAuxData(Payload $payload, string $outerActor): bool
    {
        return $this->protocolMethod(
            $payload,
            'RevokeAuxData',
            fn (MerkleLeaf $leaf, Payload $payload) =>
                $this->revokeAuxDataCallback($leaf, $payload, $outerActor)
        );
    }

    /**
     * @throws ArrayKeyException
     * @throws BlindIndexNotFoundException
     * @throws BundleException
     * @throws CacheException
     * @throws CertaintyException
     * @throws CipherSweetException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws GuzzleException
     * @throws InputException
     * @throws InvalidArgumentException
     * @throws InvalidCiphertextException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NetworkException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    protected function revokeAuxDataCallback(MerkleLeaf $leaf, Payload $payload, string $outerActor): bool
    {
        $publicKeyTable = $this->table('PublicKeys');
        if (!($publicKeyTable instanceof PublicKeys)) {
            throw new TableException('Public Keys table could not be loaded');
        }

        $rawJson = $payload->rawJson;
        $decoded = json_decode($rawJson, true);

        $decrypted = $payload->decrypt($decoded['recent-merkle-root']);
        if (!($decrypted instanceof RevokeAuxData)) {
            throw new ProtocolException('Invalid message type');
        }
        $actionData = $decrypted->toArray();

        // Explicit check that the outer actor (from ActivityPub) matches the protocol message
        $this->explicitOuterActorCheck($outerActor, $actionData['actor']);

        $sm = Bundle::fromJson($rawJson)->toSignedMessage();

        /** @var Actors $actorTable */
        $actorTable = $this->table('Actors');
        $actor = $actorTable->searchForActor($actionData['actor']);
        if (is_null($actor)) {
            throw new ProtocolException('Actor not found');
        }

        $candidatePublicKeys = $publicKeyTable->getPublicKeysFor(
            actorName: $actor->actorID,
            keyId: $decoded['key-id'] ?? ''
        );

        $signatureIsValid = false;
        foreach ($candidatePublicKeys as $row) {
            if ($sm->verify($row['public-key'])) {
                $signatureIsValid = true;
                break;
            }
        }
        if (!$signatureIsValid) {
            throw new ProtocolException('Invalid signature');
        }

        $id = $actionData['aux-id'] ?? null;
        if (isset($actionData['aux-data'])) {
            $computed = self::getAuxDataId($actionData['aux-type'], $actionData['aux-data']);
            if ($id !== null && $computed !== $id) {
                throw new ProtocolException('Auxiliary data identifier mismatch');
            }
            $id = $computed;
        }
        return $this->db->update(
            'pkd_actors_auxdata',
            ['trusted' => false, 'revokeleaf' => $leaf->getPrimaryKey()],
            [
                'actorid' => $actor->getPrimaryKey(),
                'auxdatatype' => $actionData['aux-type'],
                'auxdataid' => $id,
                'trusted' => true
            ]
        ) > 0;
    }
}
