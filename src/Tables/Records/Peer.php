<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tables\Records;

use DateTimeImmutable;
use DateTimeInterface;
use FediE2EE\PKD\Crypto\{
    Exceptions\JsonException,
    Merkle\IncrementalTree,
    PublicKey,
    UtilTrait
};
use FediE2EE\PKDServer\{
    Meta\RecordForTable,
    Protocol\RewrapConfig,
    Tables\Peers,
    Traits\TableRecordTrait
};
use JsonException as BaseJsonException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use function is_null;

#[RecordForTable(Peers::class)]
class Peer
{
    use TableRecordTrait;
    use UtilTrait;

    public function __construct(
        public string $hostname,
        public string $uniqueId,
        public PublicKey $publicKey,
        public IncrementalTree $tree,
        public string $latestRoot,
        public bool $cosign,
        public bool $replicate,
        public DateTimeImmutable $created,
        public DateTimeImmutable $modified,
        public ?RewrapConfig $wrapConfig = null,
        ?int $primaryKey = null,
    ) {
        $this->primaryKey = $primaryKey;
    }

    public function logUrl(): string
    {
        return str_starts_with($this->hostname, 'https://')
            ? $this->hostname
            : 'https://' . $this->hostname;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws BaseJsonException
     * @throws JsonException
     */
    public function toArray(): array
    {
        return [
            'uniqueid' =>
                $this->uniqueId,
            'hostname' =>
                $this->hostname,
            'publickey' =>
                $this->publicKey->toString(),
            'incrementaltreestate' =>
                Base64UrlSafe::encodeUnpadded($this->tree->toJson()),
            'latestroot' =>
                $this->latestRoot,
            'rewrap' =>
                is_null($this->wrapConfig)
                    ? null
                    : self::jsonEncode($this->wrapConfig),
            'cosign' =>
                $this->cosign,
            'replicate' =>
                $this->replicate,
            'created' =>
                $this->created->format(DateTimeInterface::ATOM),
            'modified' =>
                $this->modified->format(DateTimeInterface::ATOM),
        ];
    }
}
