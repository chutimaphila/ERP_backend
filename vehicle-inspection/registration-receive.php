<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/registrations/receive { id }: AdminHR confirms the accepted vehicle was entered (409 otherwise).
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_REGISTRATION_RECEIVE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $body = VehicleInspectionEndpoint::body();
    VehicleInspectionEndpoint::registrationStore()->receive(VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null), $actor);
    sendResponse(200, 'success', 'Registration received.');
});
