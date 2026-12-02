<?php

declare(strict_types=1);

require_once __DIR__ . '/require_driver_read_permission.php';
require_once __DIR__ . '/../objects/Permission.php';

/** Require a current, eligible ERP principal with the Vehicle Inspection read permission. */
function requireVehicleReadPermission(): array
{
    return requireProtectedErpPermission(
        Permission::VEHICLE_READ,
        'Vehicle Inspection',
        'VEHICLE_ACCESS_UNAVAILABLE',
        'vehicleAuthorizationError'
    );
}

function vehicleAuthorizationError(int $status, string $code, string $message): never
{
    header('Cache-Control: private, no-store');
    if (function_exists('sendResponse')) {
        sendResponse($status, 'error', $message, ['code' => $code]);
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'status' => 'error',
        'message' => $message,
        'data' => ['code' => $code],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
