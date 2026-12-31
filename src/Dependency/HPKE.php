<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Dependency;

use FediE2EE\PKD\Crypto\Protocol\HPKEAdapter;
use FediE2EE\PKDServer\Exceptions\{
    DependencyException,
    ProtocolException
};
use ParagonIE\HPKE\{
    HPKE as Ciphersuite,
    HPKEException
};
use ParagonIE\HPKE\Interfaces\{
    DecapsKeyInterface,
    EncapsKeyInterface
};
use ParagonIE\HPKE\KEM\{
    PostQuantumKEM,
    PQKEM\DecapsKey,
    PQKEM\EncapsKey
};
use ParagonIE\PQCrypto\Exception\{
    MLKemInternalException,
    PQCryptoCompatException
};
use SodiumException;

readonly class HPKE
{
    /**
     * @throws DependencyException
     * @throws HPKEException
     * @throws MLKemInternalException
     * @throws PQCryptoCompatException
     * @throws SodiumException
     */
    public function __construct(
        public CipherSuite        $cs,
        public DecapsKeyInterface $decapsKey,
        public EncapsKeyInterface $encapsKey,
        /** @var list<self> */
        public array $retained = [],
    ) {
        foreach ($retained as $key) {
            if (!$key instanceof self) {
                throw new DependencyException('Expected a retained PKD key pair');
            }
        }
        $error = 'PKD requires a matching post-quantum HPKE key pair';
        if (!$cs->kem instanceof PostQuantumKEM) {
            throw new DependencyException($error);
        }
        if (!$decapsKey instanceof DecapsKey) {
            throw new DependencyException($error);
        }
        if (!$encapsKey instanceof EncapsKey) {
            throw new DependencyException($error);
        }
        if ($encapsKey->algorithm !== $cs->kem->algorithm) {
            throw new DependencyException($error);
        }
        if ($decapsKey->algorithm !== $cs->kem->algorithm) {
            throw new DependencyException($error);
        }
        if (!hash_equals($decapsKey->getEncapsKey()->bytes, $encapsKey->bytes)) {
            throw new DependencyException($error);
        }
    }

    /**
     * @throws HPKEException
     */
    public function suite(): string
    {
        return (new HPKEAdapter($this->cs))->suite();
    }

    /**
     * @throws HPKEException
     */
    public function keyId(): string
    {
        return (new HPKEAdapter($this->cs))->encodedKeyId($this->encapsKey);
    }

    /**
     * @throws ProtocolException
     */
    public function select(string $suite, string $keyId): self
    {
        foreach ([$this, ...$this->retained] as $key) {
            if ($key->suite() === $suite && hash_equals($key->keyId(), $keyId)) {
                return $key;
            }
        }
        throw new ProtocolException('Unknown HPKE key or cipher suite');
    }

    /**
     * @api
     */
    public function getCipherSuite(): CipherSuite
    {
        return $this->cs;
    }

    /**
     * @api
     */
    public function getDecapsKey(): DecapsKeyInterface
    {
        return $this->decapsKey;
    }

    /**
     * @api
     */
    public function getEncapsKey(): EncapsKeyInterface
    {
        return $this->encapsKey;
    }
}
