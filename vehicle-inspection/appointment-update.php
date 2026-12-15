<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/plan/appointments/update { id, date, location, customerCodes }
// A real change marks "plan changed" and clears acknowledgements.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $input = VehicleInspectionInput::appointment(VehicleInspectionEndpoint::body(), false);
    $changed = VehicleInspectionEndpoint::planStore()->updateAppointment($input, $actor);
    sendResponse(200, 'success', 'Appointment updated.', ['id' => $input['id'], 'changed' => $changed]);
});
