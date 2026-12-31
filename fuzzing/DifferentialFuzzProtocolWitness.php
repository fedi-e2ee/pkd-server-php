<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Fuzzing;

use FediE2EE\PKDServer\{
    Exceptions\ProtocolException,
    Protocol,
    Protocol\ReplayState,
    Table
};
use PhpFuzzer\Config;
use RangeException;
use ReflectionException;
use ReflectionMethod;
use RuntimeException;
use function
    array_diff,
    array_merge,
    array_slice,
    array_unique,
    array_values,
    count,
    dirname,
    file,
    implode,
    is_array,
    json_decode,
    ord,
    strlen,
    substr;

/** @var Config $config */

require_once dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @return string[]
 *
 * @throws ReflectionException
 */
function extractMatchActions(string $className, string $methodName, string $pattern): array
{
    $ref = new ReflectionMethod($className, $methodName);
    $file = $ref->getFileName();
    $start = $ref->getStartLine();
    $end = $ref->getEndLine();
    if ($file === false) {
        return [];
    }
    if ($start === false) {
        return [];
    }
    if ($end === false) {
        return [];
    }
    $lines = file($file);
    if ($lines === false) {
        return [];
    }
    $source = implode('', array_slice($lines, $start - 1, $end - $start + 1));
    preg_match_all($pattern, $source, $matches);
    return array_values(array_unique($matches[1] ?? []));
}

// Compare the actions dispatched locally with those replayed by witnesses.
$matchArm = "/'([A-Z][a-zA-Z]+)' *=>/";
$protocolActions = array_merge(
    extractMatchActions(Protocol::class, 'routeEncryptedAction', $matchArm),
    extractMatchActions(Protocol::class, 'routePlaintextAction', $matchArm),
    ['RevokeKeyThirdParty'] // Dedicated revocation endpoint
);
$witnessActions = array_merge(
    extractMatchActions(ReplayState::class, 'transition', "/case '([A-Z][a-zA-Z]+)':/"),
    extractMatchActions(ReplayState::class, 'append', "/->action === '([A-Z][a-zA-Z]+)'/")
);

if ($missing = array_diff($protocolActions, $witnessActions)) {
    throw new RuntimeException('Missing from replay: ' . implode(', ', $missing));
}
if ($missing = array_diff($witnessActions, $protocolActions)) {
    throw new RuntimeException('Missing from protocol: ' . implode(', ', $missing));
}

$config->setTarget(function (string $input) use ($witnessActions): void {
    if (strlen($input) < 2) {
        return;
    }
    $actionIdx = ord($input[0]) % (count($witnessActions) + 1);
    $jsonPart = substr($input, 1);
    $action = $witnessActions[$actionIdx] ?? $jsonPart;
    $message = json_decode($jsonPart, true);
    if (!is_array($message)) {
        $message = ['actor' => $jsonPart];
    }

    try {
        ReplayState::disclosure($action, $message, $message, Table::FIRST_MESSAGE_ROOT);
    } catch (ProtocolException|RangeException) {
        // Invalid disclosures and malformed base64 are expected.
    }
});
