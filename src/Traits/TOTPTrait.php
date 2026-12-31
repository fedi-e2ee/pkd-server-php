<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Traits;

use DateMalformedStringException;
use FediE2EE\PKD\Crypto\{
    Protocol\CanonicalJson,
    Protocol\ProtocolPayload,
    PublicKey,
    UtilTrait
};
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    InputException,
    JsonException,
    NotImplementedException
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    PublicKeys
};
use JsonException as BaseJsonException;
use ParagonIE\CipherSweet\Exception\{
    ArrayKeyException,
    BlindIndexNotFoundException,
    CipherSweetException,
    CryptoOperationException,
    InvalidCiphertextException
};
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use SodiumException;
use Throwable;
use function floor, hash_equals, hash_hmac, is_null, min, pack, sprintf, substr, time, unpack;

trait TOTPTrait
{
    use JsonTrait;
    use UtilTrait;
    public const int TOTP_WINDOW_TIME = 30;

    /**
     * @param string $secret
     * @param string $otp
     * @param int $windows
     * @param int|null $time
     * @return ?int
     */
    public static function verifyTOTP(
        #[SensitiveParameter] string $secret,
        #[SensitiveParameter] string $otp,
        int $windows = 2,
        ?int $time = null
    ): ?int {
        $time ??= time();
        $windows = min($windows, 2);
        for ($i = 0; $i <= $windows; $i++) {
            $trialTime = $time - ($i * self::TOTP_WINDOW_TIME);
            $expected = self::generateTOTP($secret, $trialTime);
            if (hash_equals($expected, $otp)) {
                return (int) floor($trialTime / self::TOTP_WINDOW_TIME);
            }
        }
        return null;
    }

    /**
     * @throws BaseJsonException
     * @throws CacheException
     * @throws ConcurrentException
     * @throws CryptoException
     * @throws DependencyException
     * @throws InputException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws TableException
     * @throws Throwable
     */
    private function withTotpLock(callable $operation): ResponseInterface
    {
        $db = $this->config()->getDb();
        $db->beginTransaction();
        try {
            $this->merkleStateTable()->lockPosition();
            $response = $operation();
            $db->commit();
            return $response;
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function generateTOTP(
        #[SensitiveParameter] string $secret,
        ?int    $time = null
    ): string {
        if (is_null($time)) {
            $time = time();
        }
        $currentTime = (int) floor($time / self::TOTP_WINDOW_TIME);
        $binaryTime = pack('N*', 0) . pack('N*', $currentTime);
        $hash = hash_hmac('sha512', $binaryTime, $secret, true);
        $offset = self::ord(substr($hash, -1)) & 0x0F;
        $truncatedHash = substr($hash, $offset, 4);
        $unpacked = unpack('N', $truncatedHash);
        $value = $unpacked === false ? 0 : $unpacked[1];
        $value &= 0x7FFFFFFF;
        return substr(sprintf('%08d', $value), -8);
    }

    /**
     * Avoid cache-timing leaks in ord() by using unpack()
     */
    public static function ord(string $chr): int
    {
        $unpacked = unpack('C', $chr);
        return $unpacked === false ? 0 : $unpacked[1];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws CacheException
     * @throws CipherSweetException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InvalidCiphertextException
     * @throws ProtocolException
     * @throws SodiumException
     * @throws TableException
     */
    protected function verifySignature(array $body, string $actorId, string $keyId): void
    {
        /** @var PublicKeys $pkTable */
        $pkTable = $this->table('PublicKeys');
        $pks = $pkTable->getPublicKeysFor($actorId, $keyId);
        if (empty($pks)) {
            throw new ProtocolException('Public key not found');
        }
        foreach ($pks as $pk) {
            $publicKey = $pk['public-key'];
            if (!($publicKey instanceof PublicKey)) {
                continue;
            }

            $signature = $body['signature'] ?? '';
            if (empty($signature)) {
                throw new ProtocolException('Signature is missing');
            }

            try {
                if (ProtocolPayload::verifyTotp(self::jsonEncode($body), $publicKey)) {
                    return;
                }
            } catch (Throwable $ex) {
                throw new ProtocolException('Invalid signature: ' . $ex->getMessage(), 0, $ex);
            }
        }
        throw new ProtocolException('Invalid signature');
    }

    /**
     * @param int $currentTime
     * @throws DependencyException
     * @throws ProtocolException
     */
    public function throwIfTimeOutsideWindow(int $currentTime): void
    {
        $diff = $this->config()->now() - $currentTime;
        if ($diff >= $this->config()->getParams()->otpMaxLife) {
            throw new ProtocolException('OTP is too stale');
        }
        if ($diff < 0) {
            throw new ProtocolException('OTP is too new; did you time travel?');
        }
    }

    /**
     * @param string $rawBody
     * @param string $subKey
     * @param list<string> $requiredSubFields
     * @return array{body: array<string, mixed>, sub: array<string, non-empty-string>}
     *
     * @throws BaseJsonException
     * @throws BundleException
     * @throws ProtocolException
     */
    protected function parseTotpBody(
        string $rawBody,
        string $subKey,
        array $requiredSubFields,
    ): array {
        CanonicalJson::object($rawBody);
        $body = self::jsonDecode($rawBody);
        $sub = $body[$subKey] ?? [];
        $validated = [];
        foreach ($requiredSubFields as $field) {
            $value = $sub[$field] ?? null;
            if (!is_string($value)) {
                throw new ProtocolException('Missing required fields');
            }
            if ($value === '') {
                throw new ProtocolException('Missing required fields');
            }
            $validated[$field] = $value;
        }
        $timestamp = $body['current-time'] ?? null;
        if (empty($body['action'])) {
            throw new ProtocolException('Missing required fields');
        }
        if (!is_string($timestamp)) {
            throw new ProtocolException('Missing required fields');
        }
        if ((string) (int) $timestamp !== $timestamp) {
            throw new ProtocolException('Missing required fields');
        }
        if (empty($body['!pkd-context'])) {
            throw new ProtocolException('Missing required fields');
        }
        return ['body' => $body, 'sub' => $validated];
    }

    /**
     * @param array<string, mixed> $body
     * @param string $actorId
     * @param string $keyId
     * @param string $expectedContext
     * @param string $expectedAction
     * @return string
     *
     * @throws ArrayKeyException
     * @throws BaseJsonException
     * @throws BlindIndexNotFoundException
     * @throws CacheException
     * @throws CipherSweetException
     * @throws CryptoException
     * @throws CryptoOperationException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InvalidCiphertextException
     * @throws ProtocolException
     * @throws SodiumException
     * @throws TableException
     */
    protected function validateTotpRequest(
        array $body,
        string $actorId,
        string $keyId,
        string $expectedContext,
        string $expectedAction,
    ): string {
        $this->verifySignature($body, $actorId, $keyId);
        if (!hash_equals($expectedContext, $body['!pkd-context'] ?? '')) {
            throw new ProtocolException('Invalid !pkd-context');
        }
        if (!hash_equals($expectedAction, $body['action'] ?? '')) {
            throw new ProtocolException('Invalid action');
        }
        $this->throwIfTimeOutsideWindow((int)($body['current-time'] ?? 0));

        /** @var Actors $actorTable */
        $actorTable = $this->table('Actors');
        $actor = $actorTable->searchForActor($actorId);
        if (is_null($actor)) {
            throw new ProtocolException('Actor not found');
        }
        $domain = self::parseUrlHost($actor->actorID);
        if (is_null($domain)) {
            throw new ProtocolException('Invalid actor URL');
        }
        return $domain;
    }
}
