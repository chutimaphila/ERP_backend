<?php

declare(strict_types=1);

// POST /api/trip/extra-drivers/bank-book { id } (2026-12-30): a 5-minute link to the saved driver's bank book page.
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
extraDriverForward($client, 'GET', '/extra-drivers/bank-book', $request, null, 'Bank book link.', static function (array $data): ?array {
    $file = TripExtraDrivers::opened($data['file'] ?? null, KpnDriverConfig::getBaseUrl());

    return $file === null ? null : ['file' => $file];
});
