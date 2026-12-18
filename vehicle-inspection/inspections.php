<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/VehicleInspectionEndpoint.php';

// GET /api/vehicle-inspection/inspections?roundId=|dateFrom=&dateTo=[&customerCode=&status=&firstOnly=1&findings=1]
// Entries for the history, corrections and F-MA-008 export; Operation users only get their own factories.
$actor = VehicleInspectionEndpoint::begin('GET', Permission::VEHICLE_INSPECTION_READ);
VehicleInspectionEndpoint::run(static function () use ($actor): void {
    $filters = VehicleInspectionInput::inspectionFilters($_GET);
    $store = VehicleInspectionEndpoint::store();
    sendResponse(200, 'success', 'Inspections retrieved.', $store->searchInspections($filters, VehicleInspectionEndpoint::allowedCodes($store, $actor)));
});
