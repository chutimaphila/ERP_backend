<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';
require_once __DIR__ . '/../objects/VehicleInspectionRepository.php';

// GET /api/vehicle-inspection/inspection?id=: one entry with its 32 results and Additions; 404 outside the caller's factories.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $id = VehicleInspectionInput::id($_GET['id'] ?? null);
    $store = VehicleInspectionEndpoint::store();
    $detail = $store->getInspection($id, VehicleInspectionEndpoint::allowedCodes($store, $actor));
    $vehicles = new VehicleInspectionRepository(Database::connect('kpattgroup_admin'), Database::connect('kpattgroup_mk'));
    $detail += $vehicles->profile($detail['vehicleId']);
    $detail['notices'] = VehicleInspectionEndpoint::noticeStore()->forInspection($id);
    sendResponse(200, 'success', 'Inspection retrieved.', $detail);
});
