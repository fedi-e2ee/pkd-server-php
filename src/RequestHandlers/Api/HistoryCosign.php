<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers\Api;

use Exception;
use FediE2EE\PKD\Crypto\Exceptions\NotImplementedException;
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    TableException
};
use FediE2EE\PKD\Crypto\Protocol\CanonicalJson;
use FediE2EE\PKDServer\Meta\Route;
use FediE2EE\PKDServer\Tables\MerkleState;
use FediE2EE\PKDServer\Traits\ReqTrait;
use JsonException;
use Override;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use SodiumException;
use Throwable;
use TypeError;
use function in_array;

class HistoryCosign implements RequestHandlerInterface
{
    use ReqTrait;

    protected MerkleState $merkleState;

    /**
     * @throws DependencyException
     * @throws TableException
     * @throws CacheException
     */
    public function __construct()
    {
        $merkleState = $this->table('MerkleState');
        if (!($merkleState instanceof MerkleState)) {
            throw new TypeError('Could not load MerkleState table at runtime');
        }
        $this->merkleState = $merkleState;
    }

    /**
     * @throws DependencyException
     * @throws JsonException
     * @throws NotImplementedException
     * @throws SodiumException
     */
    #[Override]
    #[Route("/api/history/cosign/{hash}")]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return $this->error('This endpoint only responds to POST requests');
        }
        $merkleRoot = $request->getAttribute('hash') ?? '';
        if (empty($merkleRoot)) {
            return $this->error('No hash provided');
        }

        $contentTypes = $request->getHeader('Content-Type');
        if (!in_array('application/json', $contentTypes, true)) {
            return $this->error('Content-Type must be application/json');
        }
        $body = (string) $request->getBody();
        if (empty($body)) {
            return $this->error('Empty body provided');
        }
        try {
            $decoded = CanonicalJson::object($body);
        } catch (Exception) {
            return $this->error('Invalid JSON request body');
        }
        if (!is_string($decoded->witness ?? null)) {
            return $this->error('Required property not found: witness');
        }
        if (!is_string($decoded->cosigned ?? null)) {
            return $this->error('Required property not found: cosigned');
        }

        try {
            $status = $this->merkleState->addWitnessCosignature(
                $decoded->witness,
                $merkleRoot,
                $decoded->cosigned
            );
            return $this->json([
                '!pkd-context' => 'fedi-e2ee:v1/api/history/cosign',
                'success' => $status,
                'time' => $this->time(),
            ]);
        } catch (Throwable $ex) {
            $this->config()->getLogger()->error(
                $ex->getMessage(),
                $ex->getTrace()
            );
            return $this->error($ex->getMessage());
        }
    }
}
