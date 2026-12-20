<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/registrations/decide { id, decision: accepted|rejected }: pending only (409 once decided).
// Accepted ones are listed for AdminHR (waitingForHr) to enter into the vehicle data.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_REGISTRATION_APPROVE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $body = VehicleInspectionEndpoint::body();
    $body = is_array($body) ? $body : [];
    VehicleInspectionEndpoint::registrationStore()->decide(VehicleInspectionInput::id($body['id'] ?? null), (string) ($body['decision'] ?? ''), $actor);
    sendResponse(200, 'success', 'Registration decided.');
});
