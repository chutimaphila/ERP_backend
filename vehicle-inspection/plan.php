<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/plan?roundId=: appointments, X/Y progress per planned factory and the "outside plan" group.
// Operation users only get their own factories.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $roundId = VehicleInspectionInput::id($_GET['roundId'] ?? null, 'roundId');
    $codes = VehicleInspectionEndpoint::allowedCodes(VehicleInspectionEndpoint::store(), $actor);
    sendResponse(200, 'success', 'Plan retrieved.', VehicleInspectionEndpoint::planStore()->plan($roundId, $codes));
});
