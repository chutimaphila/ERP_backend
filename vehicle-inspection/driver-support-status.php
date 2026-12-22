<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/driver-support: whether saving a result sends notices to Driver Support (the summary
// step shows its warning only then). Never returns the URL or the token.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    sendResponse(200, 'success', 'Driver Support status retrieved.', ['enabled' => DriverSupportNotifyConfig::isEnabled()]);
});
