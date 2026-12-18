<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/rounds/create { year, roundNo, month, remarks? }: 201 { id }, 409 when (year, roundNo) exists.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $round = VehicleInspectionInput::round(VehicleInspectionEndpoint::body());
    sendResponse(201, 'success', 'Round created.', ['id' => VehicleInspectionEndpoint::store()->createRound($round, $actor)]);
});
