<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Dependency;

use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use ParagonIE\PQCrypto\Exception\PQCryptoCompatException;
use FediE2EE\PKD\Crypto\{
    Exceptions\CryptoException,
    Exceptions\NotImplementedException,
    Protocol\LogEntry,
    PublicKey,
    SecretKey
};
use Random\RandomException;
use SodiumException;

class SigningKeys
{
    public function __construct(
        public readonly SecretKey $secretKey,
        public readonly PublicKey $publicKey,
    ) {}

    /**
     * @throws CryptoException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    public function signRecord(string $record): LogEntry
    {
        return LogEntry::sign($record, $this->secretKey);
    }
}
