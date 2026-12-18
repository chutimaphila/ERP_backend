<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/registration?id=: one registration with its 32 item results.
VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function (): void {
    $id = VehicleInspectionInput::id($_GET['id'] ?? null);
    sendResponse(200, 'success', 'Registration retrieved.', VehicleInspectionEndpoint::registrationStore()->get($id));
});
