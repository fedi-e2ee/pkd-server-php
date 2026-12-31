<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Config;

use ParagonIE\EasyDB\EasyDBCache;
use PDO;

/* Defer to local config (if applicable) */
if (file_exists(__DIR__ . '/local/database.php')) {
    return require __DIR__ . '/local/database.php';
}

return new EasyDBCache(new PDO('sqlite:' . __DIR__ . '/sqlite.db'));
