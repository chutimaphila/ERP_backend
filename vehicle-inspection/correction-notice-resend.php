<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// POST /api/vehicle-inspection/correction-notices/resend { id }: sends a notice that did not reach Driver Support
// again, with the same message id, so Driver Support never shows it twice.
$actor = VehicleInspectionEndpoint::begin('POST', Permission::VEHICLE_INSPECTION_WRITE);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $body = VehicleInspectionEndpoint::body();
    $id = VehicleInspectionInput::id(is_array($body) ? ($body['id'] ?? null) : null);
    $store = VehicleInspectionEndpoint::noticeStore();
    $result = (new DriverSupportNotifier())->deliver($store->resendable($id));
    $store->saveDelivery($id, $result);
    sendResponse(200, 'success', 'Notice sent.', ['deliveryStatus' => $result['status'], 'deliveryError' => $result['error']]);
});
