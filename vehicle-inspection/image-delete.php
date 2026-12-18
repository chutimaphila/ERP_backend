<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/images/delete { id }: removes the record, then the file.
VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $body = VehicleInspectionEndpoint::body();
    $filename = VehicleInspectionEndpoint::store()->deleteImage(VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null));
    VehicleInspectionEndpoint::deleteImageFiles([$filename]);
    sendResponse(200, 'success', 'Image deleted.');
});
