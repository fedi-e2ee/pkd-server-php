<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Protocol;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\AttributeKeyMap,
    Exceptions\BundleException,
    Exceptions\InputException,
    PublicKey};
use FediE2EE\PKD\Crypto\Protocol\{
    CanonicalJson,
    EncryptedProtocolMessageInterface,
    ProtocolMessageInterface,
    ProtocolPayload
};
use FediE2EE\PKDServer\{
    Exceptions\ProtocolException,
    Traits\JsonTrait
};
use JsonException;

class Payload
{
    use JsonTrait;
    public ?string $acceptedRoot = null;

    public function __construct(
        public readonly ProtocolMessageInterface $message,
        public readonly AttributeKeyMap $keyMap,
        public readonly string $rawJson,
    ) {}

    public static function sameOrigin(string $first, string $second): bool
    {
        $a = parse_url($first);
        $b = parse_url($second);
        return ($a['scheme'] ?? '') === 'https' && ($b['scheme'] ?? '') === 'https'
            && isset($a['host'], $b['host']) && strcasecmp($a['host'], $b['host']) === 0
            && ($a['port'] ?? 443) === ($b['port'] ?? 443);
    }

    /**
     * @param array<string, mixed> $message
     * @return list<string>
     */
    public static function encryptedFields(string $action, array $message): array
    {
        return match ($action) {
            'AddKey', 'RevokeKey' =>
                ['actor', 'public-key'],
            'AddAuxData' =>
                ['actor', 'aux-data'],
            'RevokeAuxData' =>
                isset($message['aux-data']) ? ['actor', 'aux-data'] : ['actor'],
            'MoveIdentity' =>
                ['old-actor', 'new-actor'],
            'BurnDown' =>
                ['operator', 'actor'],
            'Fireproof', 'UndoFireproof' =>
                ['actor'],
            default => [],
        };
    }

    public static function wireKey(PublicKey $key): string
    {
        return str_replace('ml-dsa-44:', 'mldsa44:', $key->toString());
    }

    /**
     * @param string $json
     * @return string
     * @throws JsonException
     * @throws BundleException
     */
    public static function signatureInput(string $json): string
    {
        $record = CanonicalJson::object($json);
        return ProtocolPayload::ordinaryInput(
            $record->action,
            $record->message,
            $record->{'recent-merkle-root'} ?? ''
        );
    }

    public function decrypt(string $recentMerkleRoot): ProtocolMessageInterface
    {
        if ($this->message instanceof EncryptedProtocolMessageInterface) {
            return $this->message->decrypt($this->keyMap, $recentMerkleRoot);
        }
        return $this->message;
    }

    /**
     * @return array<string, mixed>
     * @throws JsonException
     */
    public function decode(): array
    {
        return self::jsonDecode($this->rawJson);
    }

    /**
     * @throws BundleException
     * @throws InputException
     * @throws JsonException
     * @throws ProtocolException
     */
    public function getMerkleTreePayload(): string
    {
        $committed = ProtocolPayload::canonicalRecord($this->rawJson);
        $record = CanonicalJson::object($committed);
        if (isset($record->message) && property_exists($record->message, 'otp')) {
            throw new ProtocolException('OTP must be outside the committed record');
        }
        return $committed;
    }
}
