<?php

declare(strict_types=1);

// POST /api/trip/extra-slip/file/delete { company, date, busNo, id } (2026-12-30): remove one attachment of the slip.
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
extraDriverForward($client, 'POST', '/extra-vehicles/slip/file/delete', [], $request, 'File removed.', static function (array $data): ?array {
    return ($data['deleted'] ?? null) === true ? ['deleted' => true] : null;
});
