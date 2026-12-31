<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use DateMalformedStringException;
use FediE2EE\PKD\Crypto\{
    HttpSignature,
    Protocol\CanonicalJson,
    PublicKey
};
use FediE2EE\PKD\Crypto\Exceptions\{
    BundleException,
    CryptoException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    Meta\Route,
    Protocol,
    Traits\ReqTrait
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    ConcurrentException,
    DependencyException,
    ProtocolException,
    TableException
};
use JsonException;
use Override;
use ParagonIE\HPKE\HPKEException;
use ParagonIE\PQCrypto\Exception\{
    MLDSAInternalException,
    PQCryptoCompatException
};
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use Random\RandomException;
use RangeException;
use SodiumException;

class Checkpoint implements RequestHandlerInterface
{
    use ReqTrait;

    /**
     * @throws CacheException
     * @throws ConcurrentException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws HPKEException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws PQCryptoCompatException
     * @throws RandomException
     * @throws SodiumException
     */
    #[Route("/api/checkpoint")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $wrapper = CanonicalJson::object((string) $request->getBody());
            if (($wrapper->{'!pkd-context'} ?? '') !== 'fedi-e2ee:v1-plaintext-message') {
                return $this->error('Invalid checkpoint wrapper');
            }
            if (!is_string($wrapper->message ?? null)) {
                return $this->error('Invalid checkpoint wrapper');
            }
            if (!is_string($wrapper->actor ?? null)) {
                return $this->error('Invalid checkpoint wrapper');
            }
            $record = CanonicalJson::object($wrapper->message);
            if (($record->action ?? null) !== 'Checkpoint') {
                return $this->error('Invalid checkpoint');
            }
            if (!is_string($record->message->{'from-public-key'} ?? null)) {
                return $this->error('Invalid checkpoint');
            }
            if (!is_string($record->message->{'from-directory'} ?? null)) {
                return $this->error('Invalid checkpoint');
            }
            $origin = $record->message->{'from-directory'};
            $this->peersTable()->getPeerByLogUrl($origin);
            $signer = PublicKey::fromString($record->message->{'from-public-key'});
            if (!(new HttpSignature())->verifyBody($signer, $request)) {
                return $this->error('Invalid checkpoint HTTP signature', 401);
            }
            $accepted = (new Protocol($this->config()))->checkpoint($wrapper->message);
            return $this->json(['!pkd-context' => 'fedi-e2ee:v1/api/checkpoint', 'status' => $accepted]);
        } catch (TableException|ProtocolException|BundleException|CryptoException|RangeException $e) {
            return $this->error($e->getMessage());
        }
    }
}
