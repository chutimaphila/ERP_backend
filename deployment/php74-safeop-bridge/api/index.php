<?php

declare(strict_types=1);

$requestPath = parse_url(
    is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '',
    PHP_URL_PATH
);
$apiBasePath = '/new-erp/api';

if (!is_string($requestPath) ||
    ($requestPath !== $apiBasePath && strncmp($requestPath, $apiBasePath . '/', strlen($apiBasePath) + 1) !== 0)) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"status":"error","message":"Not found."}';
    exit;
}

$driverSupportPaths = [
    '/new-erp/api/driver-support/driver',
    '/new-erp/api/driver-support/vehicle',
    '/new-erp/api/driver-support/vehicles',
];
$driverSupportPrefix = '/new-erp/api/driver-support/';

if (strncmp($requestPath, $driverSupportPrefix, strlen($driverSupportPrefix)) === 0 &&
    !in_array($requestPath, $driverSupportPaths, true)) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"status":"error","message":"Not found."}';
    exit;
}

$privateRoot = '/home/kpattgroup/domains/kpattgroup.com/safeop_backend';
$entrypoint = in_array($requestPath, $driverSupportPaths, true)
    ? $privateRoot . '/production_driver_support_api.php'
    : $privateRoot . '/production_api.php';

if (!is_file($entrypoint) || !is_readable($entrypoint)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"status":"error","message":"Service unavailable."}';
    exit;
}

require $entrypoint;
