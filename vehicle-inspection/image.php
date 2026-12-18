<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/image?id=: the JPEG bytes; 404 outside the caller's factories.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $id = VehicleInspectionInput::id($_GET['id'] ?? null);
    $store = VehicleInspectionEndpoint::store();
    $bytes = VehicleInspectionImageStorage::fromEnv()->read($store->imageFile($id, VehicleInspectionEndpoint::allowedCodes($store, $actor)));
    http_response_code(200);
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: inline; filename="inspection-' . $id . '.jpg"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
});
