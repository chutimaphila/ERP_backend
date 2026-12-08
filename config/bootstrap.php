<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/PhpCompatibility.php';

if (defined('DRIVER_SUPPORT_ISOLATED_RUNTIME')) {
    require_once __DIR__ . '/../driver-support-runtime/vendor/autoload.php';
} else {
    require_once __DIR__ . '/../vendor/autoload.php';
}

use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();
