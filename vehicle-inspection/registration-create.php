<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/registrations/create { registrationPlate, province?, driverName, formType, inspectionDate, items, remarks? }: 201 { id }.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $input = VehicleInspectionInput::registration(VehicleInspectionEndpoint::body(), true);
    sendResponse(201, 'success', 'Registration saved.', ['id' => VehicleInspectionEndpoint::registrationStore()->create($input, $actor)]);
});
