<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/rounds/close { id }: closed rounds take correction entries only.
VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $body = VehicleInspectionEndpoint::body();
    VehicleInspectionEndpoint::store()->closeRound(VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null));
    sendResponse(200, 'success', 'Round closed.');
});
