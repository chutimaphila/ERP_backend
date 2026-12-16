<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/registrations/update { id, ... }: only while pending (409 once decided).
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $input = VehicleInspectionInput::registration(VehicleInspectionEndpoint::body(), false);
    VehicleInspectionEndpoint::registrationStore()->update($input, $actor);
    sendResponse(200, 'success', 'Registration updated.', ['id' => $input['id']]);
});
