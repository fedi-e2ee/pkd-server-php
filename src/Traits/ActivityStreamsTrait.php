<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Traits;

use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    HttpSignatureException,
    NotImplementedException
};
use FediE2EE\PKD\Crypto\HttpSignature;
use FediE2EE\PKDServer\ActivityPub\ActivityStream;
use FediE2EE\PKDServer\Exceptions\{
    ActivityPubException,
    DependencyException,
    FetchException
};
use ParagonIE\Certainty\Exception\CertaintyException;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\SimpleCache\InvalidArgumentException;
use SodiumException;
use stdClass;
use function is_string, json_decode, json_last_error_msg;

trait ActivityStreamsTrait
{
    use ConfigTrait;

    /**
     * @throws ActivityPubException
     * @throws CertaintyException
     * @throws CryptoException
     * @throws DependencyException
     * @throws FetchException
     * @throws HttpSignatureException
     * @throws InvalidArgumentException
     * @throws NotImplementedException
     * @throws SodiumException
     * @throws MLDSAInternalException
     */
    public function getVerifiedStream(ServerRequestInterface $message): ActivityStream
    {
        $body = (string) $message->getBody();
        if (!$body) {
            throw new ActivityPubException('Empty message received');
        }

        // Decode JSON
        $decoded = json_decode($body);
        if (!($decoded instanceof stdClass)) {
            throw new ActivityPubException('Invalid JSON: ' . json_last_error_msg());
        }
        if (!is_string($decoded->actor ?? null)) {
            throw new ActivityPubException('No actor provided');
        }

        if (!$message->hasHeader('Signature') || !$message->hasHeader('Signature-Input')) {
            throw new HttpSignatureException('Missing HTTP Signature');
        }

        // Ensure HTTP Signature is valid
        $publicKey = $this->webfinger()->getPublicKey($decoded->actor);
        $sig = new HttpSignature();
        if (!$sig->verifyBody($publicKey, $message)) {
            throw new HttpSignatureException('Invalid HTTP Signature');
        }
        return ActivityStream::fromDecoded($decoded);
    }
}
