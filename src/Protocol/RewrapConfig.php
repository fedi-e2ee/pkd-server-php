<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Protocol;

use FediE2EE\PKD\Crypto\Exceptions\JsonException;
use FediE2EE\PKDServer\Exceptions\DependencyException;
use JsonSerializable;
use Override;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\{
    Factory,
    HPKE as Ciphersuite,
    HPKEException,
    Interfaces\EncapsKeyInterface,
    KEM\PostQuantumKEM,
    KEM\PQKEM\EncapsKey
};
use function is_object, json_decode, json_last_error_msg, property_exists;

readonly class RewrapConfig implements JsonSerializable
{
    /**
     * @throws HPKEException
     */
    public function __construct(
        public string $cs,
        public string $encapsKey,
    ) {
        $this->getCipherSuite();
    }

    /**
     * @throws DependencyException
     * @throws HPKEException
     */
    public static function from(
        Ciphersuite $cs,
        EncapsKeyInterface $encapsKey
    ): self {
        if (!($encapsKey instanceof EncapsKey)) {
            throw new DependencyException('EncapsKey is not for Post-Quantum KEMs');
        }
        return new RewrapConfig(
            $cs->getSuiteName(),
            Base64UrlSafe::encodeUnpadded($encapsKey->bytes),
        );
    }

    public static function fromJson(string $json): self
    {
        $pieces = json_decode($json);
        if (!is_object($pieces)) {
            throw new JsonException('JSON error: ' . json_last_error_msg());
        }
        if (!property_exists($pieces, 'cs')) {
            throw new JsonException('Ciphersuite (cs) is not defined');
        }
        if (!property_exists($pieces, 'ek')) {
            throw new JsonException('EncapsKey (ek) is not defined');
        }
        return new self($pieces->cs, $pieces->ek);
    }

    /**
     * @return array{cs: string, ek: string}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'cs' => $this->cs,
            'ek' => $this->encapsKey,
        ];
    }

    /**
     * @throws HPKEException
     */
    public function getCipherSuite(): Ciphersuite
    {
        $suite = Factory::init($this->cs);
        if (!$suite->kem instanceof PostQuantumKEM) {
            throw new DependencyException('Replica rewrapping requires a post-quantum KEM');
        }
        return $suite;
    }

    /**
     * @return EncapsKeyInterface
     * @throws DependencyException
     * @throws HPKEException
     */
    public function getEncapsKey(): EncapsKeyInterface
    {
        $cs = $this->getCipherSuite();
        if (!($cs->kem instanceof PostQuantumKEM)) {
            throw new DependencyException('Ciphersuite KEM is not PostQuantumKEM');
        }
        $rawKey = Base64UrlSafe::decodeNoPadding($this->encapsKey);
        return new EncapsKey($cs->kem->algorithm, $rawKey);
    }
}
