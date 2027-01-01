<?php
declare(strict_types=1);

use FediE2EE\PKDServer\ServerConfig;
use GetOpt\{
    GetOpt,
    Option
};
use const FediE2EE\PKDServer\PKD_SERVER_ROOT;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$getopt = new GetOpt([
    Option::create(null, 'force', GetOpt::NO_ARGUMENT)
        ->setDescription('Force re-installation'),
]);
$getopt->process();

if (!($GLOBALS['pkdConfig'] instanceof ServerConfig)) {
    throw new TypeError();
}
$db = $GLOBALS['pkdConfig']->getDb();
$driver = $db->getDriver();
$dbDriver = $driver;
if ($dbDriver === 'pgsql') {
    $dbDriver = 'postgresql';
}

$dir = dirname(__DIR__) . '/sql/' . $dbDriver;
if (!is_dir($dir)) {
    echo 'Unsupported driver: ', $driver, PHP_EOL;
    exit(1);
}

// Refuse a mixed-format log before executing any DDL (MySQL commits DDL immediately).
$tableExists = match ($driver) {
    'sqlite' => $db->cell(
        "SELECT COUNT(*) FROM sqlite_master
                WHERE type='table' AND name='pkd_merkle_state'"
    ),
    'mysql' => $db->cell(
        "SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema=DATABASE() AND table_name='pkd_merkle_state'"
    ),
    'pgsql' => $db->cell(
        "SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema=current_schema() AND table_name='pkd_merkle_state'"
    ),
};
if ($tableExists) {
    try {
        $db->run('SELECT singleton FROM pkd_merkle_state WHERE 1=0');
        $db->run('SELECT replay_id FROM pkd_merkle_leaves WHERE 1=0');
    } catch (PDOException) {
        fwrite(STDERR, "Legacy log schema detected. Initialize a fresh install.\n");
        exit(1);
    }
}

$files = scandir($dir);
foreach ($files as $file) {
    if (in_array($file, ['.', '..'])) {
        continue;
    }
    $path = $dir . '/' . $file;
    if (is_file($path)) {
        if (pathinfo($path, PATHINFO_EXTENSION) !== 'sql') {
            continue;
        }
        $sql = file_get_contents($path);
        if (empty($sql)) {
            continue;
        }
        try {
            $db->beginTransaction();
            $db->exec($sql);
            // I think MySQL auto-commits on CREATE TABLE
            if ($db->inTransaction()) {
                if (!$db->commit()) {
                    var_dump($db->errorInfo());
                    exit;
                }
            }
        } catch (Throwable $ex) {
            echo 'Error running ', $path, ':', PHP_EOL,
            $ex->getMessage(), PHP_EOL;
            exit(1);
        }
    }
}

if ($tableExists) {
    try {
        $db->run('SELECT rate_limits FROM pkd_activitystream_queue WHERE 1=0');
    } catch (PDOException) {
        $db->exec('ALTER TABLE pkd_activitystream_queue ADD COLUMN rate_limits TEXT');
    }
    try {
        $db->run('SELECT claimed_until FROM pkd_activitystream_queue WHERE 1=0');
    } catch (PDOException) {
        $sql = 'ALTER TABLE pkd_activitystream_queue ADD COLUMN claimed_until BIGINT NOT NULL DEFAULT 0';
        if ($driver === 'mysql') {
            $sql .= ', ADD INDEX pkd_queue_pending_idx (processed, queueid)';
        }
        $db->exec($sql);
    }
}

// CREATE TABLE IF NOT EXISTS leaves the original MySQL TEXT limits in place on upgrades.
if ($driver === 'mysql' && $tableExists) {
    foreach (['pkd_merkle_state' => 'merkle_state', 'pkd_peers' => 'incrementaltreestate'] as $table => $column) {
        $type = $db->cell(
            'SELECT DATA_TYPE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            $table,
            $column
        );
        if ($type === 'text') {
            $db->exec("ALTER TABLE $table MODIFY COLUMN $column LONGTEXT");
        }
    }
}

// Make lazy copies of these config classes so that they can be modified without affecting Git history.
if (!file_exists(PKD_SERVER_ROOT . '/config/local/database.php')) {
    @copy(PKD_SERVER_ROOT . '/config/database.php', PKD_SERVER_ROOT . '/config/local/database.php');
}
if (!file_exists(PKD_SERVER_ROOT . '/config/local/params.php')) {
    @copy(PKD_SERVER_ROOT . '/config/params.php', PKD_SERVER_ROOT . '/config/local/params.php');
}
