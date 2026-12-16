<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/registrations[?waitingForHr=1]: new subcontract vehicle registrations, newest first.
VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function (): void {
    $waiting = ($_GET['waitingForHr'] ?? '') === '1';
    sendResponse(200, 'success', 'Registrations retrieved.', VehicleInspectionEndpoint::registrationStore()->list($waiting));
});
