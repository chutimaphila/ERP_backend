<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/correction-notices/acknowledge { id }: one OP user acknowledges for the factory.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_ACKNOWLEDGE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $body = VehicleInspectionEndpoint::body();
    $id = VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null);
    $codes = VehicleInspectionEndpoint::allowedCodes(VehicleInspectionEndpoint::store(), $actor);
    VehicleInspectionEndpoint::noticeStore()->acknowledge($id, $codes, $actor);
    sendResponse(200, 'success', 'Notice acknowledged.');
});
