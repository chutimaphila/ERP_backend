<?php

declare(strict_types=1);

$_ENV['APP_ENV'] = 'local';
$_ENV['FRONTEND_URL'] = 'http://localhost:3000';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_FORWARDED_FOR']);

require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';

$permissions = requireVehicleReadPermission();
if ($permissions !== [Permission::VEHICLE_READ]) {
    throw new RuntimeException('Local loopback GET did not receive only vehicle.read access.');
}

$middlewareSource = file_get_contents(__DIR__ . '/../middleware/require_vehicle_read_permission.php');
if (!is_string($middlewareSource) || strpos($middlewareSource, "(\$_SERVER['REQUEST_METHOD'] ?? '') === 'GET'") === false) {
    throw new RuntimeException('Local unauthenticated access is not restricted to GET requests.');
}
if (strpos($middlewareSource, 'StandalonePrincipalResolver::forCurrentSession') === false) {
    throw new RuntimeException('Non-Local/Production authorization no longer resolves a server-side principal.');
}

echo "Vehicle Local read access tests passed.\n";
