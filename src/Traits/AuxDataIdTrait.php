<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Traits;

use FediE2EE\PKD\Crypto\UtilTrait;
use ParagonIE\ConstantTime\Base32;
use function hash_hmac;

trait AuxDataIdTrait
{
    use UtilTrait;

    // Public domain separation label shared by every implementation.
    private const string AUX_DATA_ID_LABEL = 'FediPKD1-Auxiliary-Data-IDKeyGen';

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
