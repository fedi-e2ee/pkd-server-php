<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Traits;

use FediE2EE\PKD\Crypto\UtilTrait;
use FediE2EE\PKDServer\Exceptions\ProtocolException;
use ParagonIE\ConstantTime\{
    Base32,
    Base64UrlSafe
};
use RangeException;
use function hash_equals, hash_hmac, is_null, strlen;

trait AuxDataIdTrait
{
    use UtilTrait;

    // Public domain separation label shared by every implementation.
    private const string AUX_DATA_ID_LABEL = 'FediPKD1-Auxiliary-Data-IDKeyGen';

    public static function normalizeAuxDataId(string $id): ?string
    {
        try {
            if (strlen($id) === 43) {
                $bytes = Base64UrlSafe::decodeNoPadding($id);
                if (Base64UrlSafe::encodeUnpadded($bytes) === $id) {
                    return Base32::encodeUnpadded($bytes);
                }
            } elseif (strlen($id) === 52) {
                $bytes = Base32::decodeNoPadding($id);
                if (Base32::encodeUnpadded($bytes) === $id) {
                    return $id;
                }
            }
        } catch (RangeException) {
            return null;
        }
        return null;
    }

    public static function wireAuxDataId(string $id): string
    {
        return Base64UrlSafe::encodeUnpadded(Base32::decodeNoPadding($id));
    }

    /**
     * @param array<string, string> $message
     * @throws ProtocolException
     */
    protected static function resolveAuxDataId(array $message): string
    {
        if (!isset($message['aux-id'])) {
            if (!isset($message['aux-data'])) {
                throw new ProtocolException('Auxiliary data identifier mismatch');
            }
            return self::getAuxDataId($message['aux-type'], $message['aux-data']);
        }

        $id = self::normalizeAuxDataId($message['aux-id']);
        if (is_null($id)) {
            throw new ProtocolException('Auxiliary data identifier mismatch');
        }
        if (isset($message['aux-data'])) {
            $computed = self::getAuxDataId($message['aux-type'], $message['aux-data']);
            if (!hash_equals($computed, $id)) {
                throw new ProtocolException('Auxiliary data identifier mismatch');
            }
        }
        return $id;
    }

    public static function getAuxDataId(string $auxDataType, string $data): string
    {
        /** @psalm-suppress TaintedHardcodedSecret This public label makes IDs reproducible across directories. */
        return Base32::encodeUnpadded(
            hash_hmac(
                'sha256',
                self::preAuthEncode(['aux_type', $auxDataType, 'data', $data]),
                self::AUX_DATA_ID_LABEL,
                true
            )
        );
    }
}
