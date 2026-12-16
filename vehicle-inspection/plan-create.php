<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/plans/create { year, roundNo, month, vehicleGroup, title }: 201 { id, roundId }.
// The round is reused or created; 409 when the round has another month or already has a plan for the group.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $input = VehicleInspectionInput::plan(VehicleInspectionEndpoint::body());
    sendResponse(201, 'success', 'Plan created.', VehicleInspectionEndpoint::planStore()->createPlan($input, $actor));
});
