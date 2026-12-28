<?php

declare(strict_types=1);

// POST /api/trip/extra-slip { company, date, busNo, bank, accountNumber, accountName, phone? } (2026-12-28): OP makes, or
// changes, the payment slip of one extra vehicle's day. Who made it comes from the session.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/extra_slip_common.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);
try {
    $request = TripExtraSlips::saveRequest(extraSlipBody());
} catch (InvalidArgumentException $exception) {
    extraSlipInvalid($exception);
}
extraSlipRequireFactory($user, $request['company']);
$client = requireKpnDriverService();
extraSlipAnswer($client, 'POST', [], $request + ['by' => TripManagement::unlockedBy($user)]);
