<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\PublicWebRoot;

use FediE2EE\PKDServer\{
    RequestHandlers\ErrorResponse,
    ServerConfig
};
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use Throwable;

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Make sure the configuration has been loaded
if (!isset($GLOBALS['pkdConfig']) || !($GLOBALS['pkdConfig'] instanceof ServerConfig)) {
    http_response_code(500);
    header('Content-Type: text/plain');
    die('Server configuration not found!');
}

// Route request
try {
    $router = $GLOBALS['pkdConfig']->getRouter();
    $request = ServerRequestFactory::fromGlobals();
    $response = $router->dispatch($request);
} catch (Throwable $ex) {
    $response = (new ErrorResponse($GLOBALS['pkdConfig']))->fromException($ex);
}
(new SapiEmitter())->emit($response);
