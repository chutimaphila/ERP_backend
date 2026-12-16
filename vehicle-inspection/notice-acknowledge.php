<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/notices/acknowledge { appointmentId }: acknowledges the caller's factories of that appointment.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_ACKNOWLEDGE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $body = VehicleInspectionEndpoint::body();
    $id = VehicleInspectionInput::id(is_array($body) ? ($body['appointmentId'] ?? null) : null, 'appointmentId');
    VehicleInspectionEndpoint::planStore()->acknowledge($id, VehicleInspectionEndpoint::allowedCustomerIds($actor), $actor);
    sendResponse(200, 'success', 'Appointment acknowledged.');
});
