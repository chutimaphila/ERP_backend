<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/rounds/delete { id }: hard delete of the round and everything in it, image files included.
VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $body = VehicleInspectionEndpoint::body();
    $files = VehicleInspectionEndpoint::store()->deleteRound(VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null));
    VehicleInspectionEndpoint::deleteImageFiles($files);
    sendResponse(200, 'success', 'Round deleted.');
});
