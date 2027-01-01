<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    Exceptions\DependencyException,
    Meta\Route,
    Protocol\Payload,
    Traits\ReqTrait
};
use JsonException;
use Override;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Psr\Http\Server\RequestHandlerInterface;
use Random\RandomException;
use Psr\Http\Message\{
    ServerRequestInterface,
    ResponseInterface
};
use SodiumException;

class Info implements RequestHandlerInterface
{
    use ReqTrait;

    /**
     * @throws CryptoException
     * @throws DependencyException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    #[Route("/api/info")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $keys = $this->config()->getSigningKeys();
        $params = $this->config()->getParams();
        $actor = $params->actorUsername . '@' . $params->hostname;
        return $this->json([
            '!pkd-context' => 'fedi-e2ee:v1/api/info',
            'current-time' => $this->time(),
            'actor' => $actor,
            'burndown-enabled' => $params->getBurnDownEnabled(),
            'public-key' => Payload::wireKey($keys->publicKey),
        ]);
    }
}
