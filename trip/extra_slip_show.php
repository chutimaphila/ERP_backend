<?php

declare(strict_types=1);

// POST /api/trip/extra-slip/show { company, date, busNo } (2026-12-28): the slip with its bank account. POST (Origin +
// CSRF) and trip.confirm, like the link's code: the day's list only says that a slip was made.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/extra_slip_common.php';
$user = requireTripPermission(Permission::TRIP_CONFIRM);
try {
    $request = TripExtraSlips::showRequest(extraSlipBody());
} catch (InvalidArgumentException $exception) {
    extraSlipInvalid($exception);
}
extraSlipRequireFactory($user, $request['company']);
$client = requireKpnDriverService();
extraSlipAnswer($client, 'GET', $request, null);
