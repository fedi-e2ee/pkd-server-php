<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKDServer\Traits\ReqTrait;
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    NotImplementedException
};
use FediE2EE\PKDServer\Exceptions\DependencyException;
use FediE2EE\PKDServer\Meta\Route;
use JsonException;
use Override;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\HPKE\HPKEException;
use ParagonIE\HPKE\KEM\PQKEM\EncapsKey;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use ParagonIE\PQCrypto\Exception\PQCryptoCompatException;
use Psr\Http\Server\RequestHandlerInterface;
use Random\RandomException;
use Psr\Http\Message\{
    ServerRequestInterface,
    ResponseInterface
};
use SodiumException;
use TypeError;

class ServerPublicKey implements RequestHandlerInterface
{
    use ReqTrait;

    /**
     * @throws CryptoException
     * @throws DependencyException
     * @throws HPKEException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     * @throws JsonException
     */
    #[Route("/api/server-public-key")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $hpke = $this->config()->getHPKE();
        $cs = $hpke->suite();
        $encapsKey = $hpke->encapsKey;
        if (!($encapsKey instanceof EncapsKey)) {
            throw new TypeError('Only Post-Quantum KEM encaps keys are expected');
        }
        return $this->json([
            '!pkd-context' => 'fedi-e2ee:v1/api/server-public-key',
            'current-time' => $this->time(),
            'hpke-ciphersuite' => $cs,
            'hpke-key-id' => $hpke->keyId(),
            'hpke-public-key' => Base64UrlSafe::encodeUnpadded($encapsKey->bytes),
        ]);
    }
}
