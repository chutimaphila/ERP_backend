<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/rounds: every round, newest first, with progress counts in the caller's factory scope.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $store = VehicleInspectionEndpoint::store();
    sendResponse(200, 'success', 'Rounds retrieved.', $store->listRounds(VehicleInspectionEndpoint::allowedCodes($store, $actor)));
});
