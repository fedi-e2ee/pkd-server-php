<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Traits;

use Closure;
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    InputException,
    NotImplementedException
};
use FediE2EE\PKD\Crypto\Protocol\EncryptedProtocolMessageInterface;
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
};
use FediE2EE\PKDServer\Protocol\{
    KeyWrapping,
    Payload
};
use FediE2EE\PKDServer\ServerConfig;
use FediE2EE\PKDServer\Tables\{
    MerkleState,
    Records\MerkleLeaf
};
use JsonException as BaseJsonException;
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\HPKE\HPKEException;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use ParagonIE\PQCrypto\Exception\PQCryptoCompatException;
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use SodiumException;
use function hash_equals;

/**
 * @property ServerConfig $config
 */
trait ProtocolMethodTrait
{
    protected const int ENCRYPTION_REQUIRED = 1;
    protected const int ENCRYPTION_DISALLOWED = 2;

    /**
     * @throws BaseJsonException
     * @throws BundleException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws HPKEException
     * @throws InputException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws ProtocolException
     * @throws RandomException
     * @throws SodiumException
     * @throws TableException
     */
    protected function protocolMethod(
        Payload $payload,
        string $expectedAction,
        Closure $callback,
        int $encryption = self::ENCRYPTION_REQUIRED
    ): mixed {
        $bundle = $payload->decode();
        if (array_key_exists('key-id', $bundle)) {
            if (!is_string($bundle['key-id'])) {
                throw new ProtocolException('Invalid key identifier');
            }
            if ($bundle['key-id'] === '') {
                throw new ProtocolException('Invalid key identifier');
            }
        }
        $message = $payload->message;
        if ($message->getAction() !== $expectedAction) {
            throw new ProtocolException('Invalid bundle for ' . $expectedAction);
        }

        if ($message instanceof EncryptedProtocolMessageInterface) {
            if ($encryption === self::ENCRYPTION_DISALLOWED) {
                throw new ProtocolException('Message must be unencrypted for ' . $expectedAction);
            }
        } else {
            if ($encryption === self::ENCRYPTION_REQUIRED) {
                throw new ProtocolException('Message must be encrypted for ' . $expectedAction);
            }
        }
        $attributes = $bundle['message'] ?? [];
        $fields = $payload->keyMap->getAttributes();
        if ($fields) {
            if (!$message instanceof EncryptedProtocolMessageInterface) {
                throw new ProtocolException('Unexpected encryption key for ' . $expectedAction);
            }
            if (array_diff($fields, array_keys($attributes))) {
                throw new ProtocolException('Unexpected encryption key for ' . $expectedAction);
            }
            if (in_array('time', $fields, true)) {
                throw new ProtocolException('Unexpected encryption key for ' . $expectedAction);
            }
        }
        foreach (Payload::encryptedFields($expectedAction, $attributes) as $field) {
            if (!$payload->keyMap->getKey($field)) {
                throw new ProtocolException('Missing encryption key for ' . $field);
            }
        }
        $keyWrapping = new KeyWrapping($this->config);

        $leaf = MerkleLeaf::fromPayload(
            $payload,
            $this->config()->getSigningKeys(),
            $payload->keyMap->isEmpty()
                ? null
                : $keyWrapping->hpkeWrapSymmetricKeys($payload->keyMap)
        );

        $result = null;
        $acceptedRoot = null;
        $cb = function (string $root) use (&$acceptedRoot, &$result, $leaf, $payload, $callback, $keyWrapping) {
            $acceptedRoot = $root;
            $result = $callback($leaf, $payload);
            if ($result === false) {
                throw new ProtocolException('Action did not apply to the current state');
            }
            if (!$payload->keyMap->isEmpty()) {
                $keyWrapping->rewrapSymmetricKeys($root, $payload->keyMap);
            }
        };
        if (new MerkleState($this->config())->insertLeaf($leaf, $cb)) {
            $payload->acceptedRoot = $acceptedRoot;
            return $result;
        }
        throw new TableException('Could not insert new leaf');
    }


    /**
     * @throws ProtocolException
     */
    protected function explicitOuterActorCheck(string $expected, string $given): void
    {
        if (hash_equals($expected, $given)) {
            return;
        }
        // Both identities were canonicalized before admission.
        throw new ProtocolException('Actor confusion attack detected and prevented');
    }
}
