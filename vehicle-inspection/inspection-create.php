<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/inspections/create: first inspection (parentId null, open round) or correction entry.
// The server derives status and records the logged-in user's full name, then raises the correction notice
// (failed result or passed correction) and sends it to Driver Support. noticeStatus: null when none was raised.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $input = VehicleInspectionInput::inspection(VehicleInspectionEndpoint::body(), true);
    $saved = VehicleInspectionEndpoint::store()->createInspection($input, $actor);
    // Failed result or passed correction: notify the driver (Driver Support) and OP. null = no notice raised.
    $notice = VehicleInspectionEndpoint::notifyCorrection($saved['id'], $actor);
    sendResponse(201, 'success', 'Inspection saved.', ['id' => $saved['id'], 'status' => $input['status'], 'additionIds' => $saved['additionIds'], 'noticeStatus' => $notice]);
});
