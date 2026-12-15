<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/images/upload { inspectionId, itemNo | additionId, image }: one JPEG (max 1 MB) per request.
VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function (): void {
    $input = VehicleInspectionInput::image(VehicleInspectionEndpoint::body(1572864));
    VehicleInspectionImageStorage::assertJpeg($input['bytes']); // 400 before touching the disk
    $storage = VehicleInspectionImageStorage::fromEnv();
    $filename = $storage->write($input['bytes']);
    try {
        $id = VehicleInspectionEndpoint::store()->addImage($input['inspectionId'], $input['itemNo'], $input['additionId'], $filename, strlen($input['bytes']));
    } catch (Throwable $exception) {
        $storage->deleteAll([$filename]);
        throw $exception;
    }
    sendResponse(201, 'success', 'Image saved.', ['id' => $id, 'size' => strlen($input['bytes'])]);
});
