<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Fuzzing;

use Exception;
use FediE2EE\PKD\Crypto\Merkle\{
    InclusionProof,
    IncrementalTree
};
use ParagonIE\ConstantTime\Base64UrlSafe;
use PhpFuzzer\Config;
use RangeException;
use TypeError;

/** @var Config $config */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$config->setTarget(function (string $input): void {
    // Test raw JSON decoding patterns
    $decoded = json_decode($input, true);
    if (is_array($decoded)) {
        // Pattern: InclusionProof from JSON (Tables/MerkleState.php:308)
        try {
           $inclusion = new InclusionProof(
                $decoded['index'] ?? 0,
                $decoded['proof'] ?? []
            );
            assert($inclusion instanceof InclusionProof);
        } catch (TypeError) {
            // Expected for invalid types
        }

        // Pattern: key-id extraction (Protocol/Payload.php:43-48)
        if (array_key_exists('key-id', $decoded)) {
            unset($decoded['key-id']);
        }
        if (array_key_exists('symmetric-keys', $decoded)) {
            unset($decoded['symmetric-keys']);
        }
        json_encode($decoded, JSON_UNESCAPED_SLASHES);
    }

    // A JSON object may be only a partial WebFinger or actor document.
    $object = json_decode($input);
    if (is_object($object)) {
        $encoded = json_encode($object, JSON_THROW_ON_ERROR);
        $roundTrip = json_decode($encoded, false, 512, JSON_THROW_ON_ERROR);
        assert(is_object($roundTrip));
        assert(json_encode($roundTrip, JSON_THROW_ON_ERROR) === $encoded);
    }

    // Test IncrementalTree JSON round-trip (Tables/MerkleState.php:438)
    try {
        $base64Input = Base64UrlSafe::encodeUnpadded($input);
        $tree = IncrementalTree::fromJson(Base64UrlSafe::decodeNoPadding($base64Input));
        assert(is_string($tree->toJson()));
        assert(is_string($tree->getEncodedRoot()));
    } catch (RangeException|TypeError|Exception) {
        // Expected for malformed tree data
    }

    // Test deeply nested JSON (recursion safety)
    $nested = json_decode($input, true, 32); // Limit depth
    if (is_array($nested)) {
        assert(is_string(json_encode($nested, JSON_THROW_ON_ERROR)));
    }
});
