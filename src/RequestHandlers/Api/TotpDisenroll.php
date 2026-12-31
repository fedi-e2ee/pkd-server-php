<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use DateTime;
use FediE2EE\PKD\Crypto\HttpSignature;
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
use Random\RandomException;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;
use Throwable;
use TypeError;
use function is_null;

class TotpDisenroll implements RequestHandlerInterface, LimitingHandlerInterface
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
    #[Route("/api/totp/disenroll")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $parsed = $this->parseTotpBody(
                (string) $request->getBody(),
                'disenrollment',
                ['actor-id', 'key-id', 'otp'],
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
                    'fedi-e2ee:v1/api/totp/disenroll',
                    'TOTP-Disenroll',
                );
            } catch (ProtocolException $ex) {
                return $this->error($ex->getMessage(), 400);
            }

            $totp = $this->totpTable->getTotpByDomain($domain);
            if (!$totp) {
                return $this->error('TOTP not enabled', 409);
            }
            $ts = $this->verifyTOTP($totp['secret'], $sub['otp'], time: $this->config()->now());
            if (is_null($ts)) {
                return $this->totpError($request, $domain, 'Invalid TOTP code');
            }
            if ($ts <= $totp['last_time_step']) {
                return $this->totpError($request, $domain, 'TOTP code already used');
            }

            $this->totpTable->deleteSecret($domain);

            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/totp/disenroll',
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
