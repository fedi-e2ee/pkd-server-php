<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use DateTime;
use FediE2EE\PKD\Crypto\{
    HttpSignature,
    Protocol\HPKEAdapter
};
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    Interfaces\LimitingHandlerInterface,
    Meta\Route,
    Tables\TOTP as TOTPTable,
    Traits\ReqTrait,
    Traits\TOTPTrait
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    ProtocolException,
    TableException
};
use JsonException as BaseJsonException;
use Override;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use ParagonIE\PQCrypto\Exception\PQCryptoCompatException;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use Random\RandomException;
use SodiumException;
use Throwable;
use TypeError;
use function is_null;

class TotpEnroll implements RequestHandlerInterface, LimitingHandlerInterface
{
    use ReqTrait;
    use TOTPTrait;

    protected TOTPTable $totpTable;

    /**
     * @throws DependencyException
     * @throws TableException
     * @throws CacheException
     */
    public function __construct()
    {
        $totpTable = $this->table('TOTP');
        if (!($totpTable instanceof TOTPTable)) {
            throw new TypeError('Could not load TOTP table at runtime');
        }
        $this->totpTable = $totpTable;
    }

    /**
     * @throws BaseJsonException
     * @throws CryptoException
     * @throws DependencyException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     * @throws Throwable
     */
    #[Route("/api/totp/enroll")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $parsed = $this->parseTotpBody(
                (string) $request->getBody(),
                'enrollment',
                ['actor-id', 'key-id', 'otp-current', 'otp-previous', 'totp-secret'],
            );
        } catch (Throwable) {
            return $this->error('Missing required fields', 400);
        }
        $body = $parsed['body'];
        $sub = $parsed['sub'];

        try {
            $key = $this->webfinger()->getPublicKey($sub['actor-id']);
            if (!(new HttpSignature())->verifyBody($key, $request)) {
                return $this->error('Invalid operator HTTP signature', 401);
            }
        } catch (Throwable) {
            return $this->error('Invalid operator HTTP signature', 401);
        }
        return $this->withTotpLock(function () use ($body, $sub, $request) {
            try {
                $domain = $this->validateTotpRequest(
                    $body,
                    $sub['actor-id'],
                    $sub['key-id'],
                    'fedi-e2ee:v1/api/totp/enroll',
                    'TOTP-Enroll',
                );
            } catch (ProtocolException $ex) {
                return $this->error($ex->getMessage(), 400);
            }

            $hpke = $this->config()->getHPKE();
            try {
                $decryptedSecret = (new HPKEAdapter($hpke->cs))->open(
                    $hpke->getDecapsKey(),
                    $hpke->getEncapsKey(),
                    $sub['totp-secret'],
                );
            } catch (Throwable) {
                return $this->totpError($request, $domain, 'Invalid encrypted TOTP secret', 406);
            }
            if (strlen($decryptedSecret) !== 32) {
                return $this->totpError($request, $domain, 'Expected a 256-bit TOTP secret', 406);
            }

            $tsCurrent = self::verifyTOTP($decryptedSecret, $sub['otp-current'], time: $this->config()->now());
            $tsPrevious = self::verifyTOTP($decryptedSecret, $sub['otp-previous'], time: $this->config()->now());
            if (is_null($tsCurrent)) {
                return $this->totpError($request, $domain, 'Invalid TOTP codes', 406);
            }
            if (is_null($tsPrevious)) {
                return $this->totpError($request, $domain, 'Invalid TOTP codes', 406);
            }
            if ($tsCurrent !== $tsPrevious + 1) {
                return $this->totpError($request, $domain, 'TOTP codes must be increasing', 406);
            }

            if ($this->totpTable->getSecretByDomain($domain)) {
                return $this->error('TOTP already enabled', 409);
            }

            $this->totpTable->saveSecret($domain, $decryptedSecret, $tsCurrent);

            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/enroll',
                'success' => true,
                'time' => (string) (new DateTime())->getTimestamp(),
            ]);
        });
    }

    #[Override]
    public function getEnabledRateLimits(): array
    {
        return ['ip', 'domain'];
    }
}
