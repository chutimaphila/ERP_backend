<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/plans: plans newest first; Operation users only get plans with their factories.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    sendResponse(200, 'success', 'Plans retrieved.', VehicleInspectionEndpoint::planStore()->listPlans(VehicleInspectionEndpoint::allowedCustomerIds($actor)));
});
