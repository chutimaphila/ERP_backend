<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/inspections/update { id, ... }: edits an entry; keeps only "last updated at/by".
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $input = VehicleInspectionInput::inspection(VehicleInspectionEndpoint::body(), false);
    $saved = VehicleInspectionEndpoint::store()->updateInspection($input, $actor);
    VehicleInspectionEndpoint::deleteImageFiles($saved['removedImages']);
    sendResponse(200, 'success', 'Inspection updated.', ['id' => $input['id'], 'status' => $input['status'], 'additionIds' => $saved['additionIds']]);
});
