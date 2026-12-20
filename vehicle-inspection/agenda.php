<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/agenda: correction due dates and plan appointments for the notification calendar.
// Operation users get their factories and open rounds only; users who see every factory also get closed rounds.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $customerIds = VehicleInspectionEndpoint::allowedCustomerIds($actor);
    $store = VehicleInspectionEndpoint::store();
    $plans = VehicleInspectionEndpoint::planStore()->notices($customerIds, $customerIds !== null);
    sendResponse(200, 'success', 'Agenda retrieved.', [
        'corrections' => $store->correctionAgenda($store->customerCodes($customerIds)),
        'appointments' => $plans['appointments'],
    ]);
});
