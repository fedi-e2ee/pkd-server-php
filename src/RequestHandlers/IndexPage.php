<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\RequestHandlers;

use Exception;
use FediE2EE\PKDServer\{
    Exceptions\DependencyException,
    Meta\Route,
    ServerConfig,
    Traits\ReqTrait};
use Override;
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface
};
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Error\{
    LoaderError,
    RuntimeError,
    SyntaxError
};

class IndexPage implements RequestHandlerInterface
{
    use ReqTrait;

    /**
     * @throws DependencyException
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    #[Route("/")]
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!($this->config instanceof ServerConfig)) {
            throw new Exception('not injected');
        }
        return $this->twig('index.twig');
    }
}
