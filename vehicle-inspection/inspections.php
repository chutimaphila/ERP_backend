<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/inspections?roundId=: entries of a round (first inspections and corrections), no checklist details.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $roundId = VehicleInspectionInput::id($_GET['roundId'] ?? null, 'roundId');
    $store = VehicleInspectionEndpoint::store();
    sendResponse(200, 'success', 'Inspections retrieved.', $store->listInspections($roundId, VehicleInspectionEndpoint::allowedCodes($store, $actor)));
});
