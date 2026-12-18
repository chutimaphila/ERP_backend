<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/rounds/delete-preview?id=: counts shown in the delete confirmation.
VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $id = VehicleInspectionInput::id($_GET['id'] ?? null);
    sendResponse(200, 'success', 'Delete preview.', VehicleInspectionEndpoint::store()->roundDeletePreview($id));
});
