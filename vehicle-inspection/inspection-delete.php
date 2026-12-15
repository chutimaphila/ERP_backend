<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/inspections/delete { id }: hard delete; a first inspection takes its corrections with it.
VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $body = VehicleInspectionEndpoint::body();
    $files = VehicleInspectionEndpoint::store()->deleteInspection(VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null));
    VehicleInspectionEndpoint::deleteImageFiles($files);
    sendResponse(200, 'success', 'Inspection deleted.', ['deletedImages' => count($files)]);
});
