<?php

declare(strict_types=1);

// POST /api/trip/extra-drivers/show { id } (2026-12-30): one saved driver with the whole account number, to fill the
// payment slip. POST (Origin + CSRF) like the slip itself.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/extra_slip_common.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);
try {
    $request = TripExtraDrivers::idRequest(extraDriverJsonBody(), false);
} catch (InvalidArgumentException $exception) {
    extraSlipInvalid($exception);
}
$client = requireKpnDriverService();
extraDriverForward($client, 'GET', '/extra-drivers/one', $request, null, 'Extra driver.', static function (array $data): ?array {
    $driver = TripExtraDrivers::driver($data['driver'] ?? null);

    return $driver === null ? null : ['driver' => $driver];
});
