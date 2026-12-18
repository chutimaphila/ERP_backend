<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/plan/factory-operators: { customerCode: [OP full names] } for the plan form.
VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    sendResponse(200, 'success', 'Factory operators retrieved.', VehicleInspectionEndpoint::planStore()->factoryOperators());
});
