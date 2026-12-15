<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/plan/appointments/create { roundId, date, location, customerCodes }
VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $input = VehicleInspectionInput::appointment(VehicleInspectionEndpoint::body(), true);
    sendResponse(201, 'success', 'Appointment saved.', ['id' => VehicleInspectionEndpoint::planStore()->createAppointment($input)]);
});
