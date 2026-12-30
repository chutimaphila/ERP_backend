<?php

declare(strict_types=1);

// POST /api/trip/extra-slip/file/show { company, date, busNo, id } (2026-12-30): a 5-minute link to open one attachment
// of that vehicle's day straight from KPN DRIVER (files can be larger than this Backend's KPN DRIVER client takes).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/extra_slip_common.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);
try {
    $request = TripExtraDrivers::idRequest(extraDriverJsonBody(), true);
} catch (InvalidArgumentException $exception) {
    extraSlipInvalid($exception);
}
extraSlipRequireFactory($user, $request['company']);
$client = requireKpnDriverService();
extraDriverForward($client, 'GET', '/extra-vehicles/slip/file', $request, null, 'File link.', static function (array $data): ?array {
    $file = TripExtraDrivers::opened($data['file'] ?? null, KpnDriverConfig::getBaseUrl());

    return $file === null ? null : ['file' => $file];
});
