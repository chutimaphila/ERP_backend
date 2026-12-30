<?php

declare(strict_types=1);

// POST /api/trip/extra-drivers/match { company, date, busNo } (2026-12-30): the saved driver whose name (or plate) OP
// typed on that vehicle's link, so the slip dialog fills itself · { driver: null } = none.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/extra_slip_common.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);
try {
    $request = TripExtraDrivers::day(extraDriverJsonBody());
} catch (InvalidArgumentException $exception) {
    extraSlipInvalid($exception);
}
extraSlipRequireFactory($user, $request['company']);
$client = requireKpnDriverService();
extraDriverForward($client, 'GET', '/extra-drivers/match', $request, null, 'Extra driver.', static function (array $data): array {
    return ['driver' => TripExtraDrivers::driver($data['driver'] ?? null)];
});
