<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tables\Records;

use FediE2EE\PKD\Crypto\{
    Merkle\InclusionProof,
    Merkle\IncrementalTree,
    Protocol\LogEntry,
    Protocol\ProtocolPayload,
    SecretKey
};
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    InputException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    Dependency\SigningKeys,
    Meta\RecordForTable,
    Protocol\Payload,
    Tables\MerkleState,
    Traits\TableRecordTrait
};
use JsonException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Random\RandomException;
use SodiumException;
use function json_decode, sodium_hex2bin, time;

/**
 * Abstraction for a row in the MerkleState table
 */
#[RecordForTable(MerkleState::class)]
class MerkleLeaf
{
    use TableRecordTrait;

    public function __construct(
        public readonly string $contents,
        public readonly string $contentHash,
        public readonly string $signature,
        public readonly string $publicKeyHash,
        public ?InclusionProof $inclusionProof = null,
        public readonly string $created = '',
        public ?string $wrappedKeys = null,
        ?int $primaryKey = null
    ) {
        $this->primaryKey = $primaryKey;
    }

    /**
     * @throws BundleException
     * @throws CryptoException
     * @throws InputException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    public static function from(
        string $contents,
        SecretKey|SigningKeys $sk,
        ?string $rewrappedKeys = null,
    ): self {
        $contents = ProtocolPayload::canonicalRecord($contents);
        $entry = $sk instanceof SigningKeys
            ? $sk->signRecord($contents)
            : LogEntry::sign($contents, $sk);
        return new self(
            $contents,
            bin2hex($entry->recordHash),
            Base64UrlSafe::encodeUnpadded($entry->signature),
            bin2hex($entry->keyHash),
            null,
            (string) time(),
            $rewrappedKeys,
        );
    }

    /**
     * @api
     *
     * @throws BundleException
     * @throws CryptoException
     * @throws InputException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     * @throws JsonException
     */
    public static function fromPayload(
        Payload $payload,
        SecretKey|SigningKeys $sk,
        ?string $rewrappedKeys = null
    ): self {
        return self::from(
            $payload->getMerkleTreePayload(),
            $sk,
            $rewrappedKeys
        );
    }

    public function setPrimaryKey(?int $primary): static
    {
        $this->primaryKey = $primary;
        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContents(): array
    {
        return json_decode($this->contents, true);
    }

    /**
     * @api
     */
    public function getInclusionProof(): ?InclusionProof
    {
        return $this->inclusionProof;
    }

    public function getSignature(): string
    {
        return $this->signature;
    }

    /**
     * @throws CryptoException
     * @throws SodiumException
     * @return array<string, mixed>
     */
    public static function proofFields(string $entry, string $recordRoot, IncrementalTree $tree): array
    {
        $proof = $tree->getInclusionProof($entry);
        return [
            'record-root' => $recordRoot,
            'entry' => Base64UrlSafe::encodeUnpadded($entry),
            'leaf-index' => (string) $proof->index,
            'tree-size' => (string) $tree->getSize(),
            'merkle-root' => $tree->getEncodedRoot(),
            'inclusion-proof' => $proof->jsonSerialize()['proof'],
        ];
    }

    /**
     * @throws CryptoException
     * @throws SodiumException
     */
    public function serializeForMerkle(): string
    {
        return (new LogEntry(
            sodium_hex2bin($this->contentHash),
            Base64UrlSafe::decodeNoPadding($this->signature),
            sodium_hex2bin($this->publicKeyHash),
        ))->encode();
    }
}
