<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Config;

use FediE2EE\PKDServer\{
    Dependency\HPKE,
    Exceptions\DependencyException
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\{
    Factory,
    HPKEException,
    KEM\PostQuantumKEM
};
use ParagonIE\HPKE\KEM\PQKEM\{
    DecapsKey,
    EncapsKey
};

/* Defer to local config (if applicable) */
if (file_exists(__DIR__ . '/local/hpke.php')) {
    return require_once __DIR__ . '/local/hpke.php';
}
$defaultCipherSuite = 'X-Wing, HKDF-SHA256, ChaCha20Poly1305';
if (file_exists(__DIR__ . '/hpke.json')) {
    $file = file_get_contents(__DIR__ . '/hpke.json');
    if (!is_string($file)) {
        throw new DependencyException('Cannot read HPKE keys');
    }
    $json = json_decode($file, true);
    if (!is_array($json)) {
        throw new DependencyException('Cannot read HPKE json');
    }
    /**
     * @throws DependencyException
     * @throws HPKEException
     */
    $loadPair = static function (array $pair) use ($defaultCipherSuite): array {
        $suite = Factory::init($pair['ciphersuite'] ?? $defaultCipherSuite);
        if (!$suite->kem instanceof PostQuantumKEM) {
            throw new DependencyException('PKD requires a post-quantum HPKE KEM');
        }
        return [
            $suite,
            new DecapsKey($suite->kem->algorithm, Base64UrlSafe::decodeNoPadding($pair['decaps-key'])),
            new EncapsKey($suite->kem->algorithm, Base64UrlSafe::decodeNoPadding($pair['encaps-key'])),
        ];
    };
    [$hpke, $decapsKey, $encapsKey] = $loadPair($json);
    $retained = [];
    foreach ($json['retained'] ?? [] as $pair) {
        $retained[] = new HPKE(...$loadPair($pair));
    }
} else {
    // No keys? No problem.
    $hpke = Factory::init($defaultCipherSuite);
    [$decapsKey, $encapsKey] = $hpke->kem->generateKeys();

    // Save to disk:
    file_put_contents(__DIR__ . '/hpke.json', json_encode([
        'ciphersuite' =>
            $defaultCipherSuite,
        'decaps-key' =>
            Base64UrlSafe::encodeUnpadded($decapsKey->bytes),
        'encaps-key' =>
            Base64UrlSafe::encodeUnpadded($encapsKey->bytes),
    ], JSON_PRETTY_PRINT));
    chmod(__DIR__ . '/hpke.json', 0600);
}
return new HPKE($hpke, $decapsKey, $encapsKey, $retained ?? []);
