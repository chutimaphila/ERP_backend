<?php

declare(strict_types=1);

// GET /api/trip/extra-drivers?q= (2026-12-30): the outside drivers KPN DRIVER remembers from the payment slips, newest
// first, at most 50 (every factory sees them). The account number: its last 4 digits only.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/extra_slip_common.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);
try {
    $q = TripExtraDrivers::query($_GET['q'] ?? null);
} catch (InvalidArgumentException $exception) {
    extraSlipInvalid($exception);
}
$client = requireKpnDriverService();
extraDriverForward($client, 'GET', '/extra-drivers', $q === null ? [] : ['q' => $q], null, 'Extra drivers.', static function (array $data): array {
    return ['drivers' => TripExtraDrivers::drivers($data['drivers'] ?? null)];
});
