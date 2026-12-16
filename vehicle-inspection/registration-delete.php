<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/registrations/delete { id }: only while pending (409 once decided).
VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $body = VehicleInspectionEndpoint::body();
    VehicleInspectionEndpoint::registrationStore()->delete(VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null));
    sendResponse(200, 'success', 'Registration deleted.');
});
