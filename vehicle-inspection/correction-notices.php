<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/correction-notices: newest correction notices of the caller's factories and the badge count.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_ACKNOWLEDGE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $codes = VehicleInspectionEndpoint::allowedCodes(VehicleInspectionEndpoint::store(), $actor);
    sendResponse(200, 'success', 'Notices retrieved.', VehicleInspectionEndpoint::noticeStore()->listForOperation($codes));
});
