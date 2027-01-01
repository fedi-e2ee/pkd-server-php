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
    $config = $GLOBALS['pkdConfig'];
    // Check the original Host before the request factory can infer or normalize it.
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $hostname = strtolower($config->getParams()->hostname);

    if (filter_var($hostname, FILTER_VALIDATE_IP)) {
        $response = (new ErrorResponse($config))->error('Invalid Host header');
    } elseif (!in_array($host, [$hostname, $hostname . ':443'], true)) {
        $response = (new ErrorResponse($config))->error('Invalid Host header');
    } else {
        $request = ServerRequestFactory::fromGlobals();
        $response = $config->getRouter()->dispatch($request);
    }
} catch (Throwable $ex) {
    $response = (new ErrorResponse($GLOBALS['pkdConfig']))->fromException($ex);
}
(new SapiEmitter())->emit($response);
