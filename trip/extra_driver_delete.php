<?php

declare(strict_types=1);

// POST /api/trip/extra-drivers/delete { id } (2026-12-30): OP removes a saved driver (the account and bank book page
// KPN DRIVER kept). Slips made before stay as they were.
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
extraDriverForward($client, 'POST', '/extra-drivers/delete', [], $request, 'Extra driver removed.', static function (array $data): ?array {
    return ($data['deleted'] ?? null) === true ? ['deleted' => true] : null;
});
