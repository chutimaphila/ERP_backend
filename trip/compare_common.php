<?php

declare(strict_types=1);

// Shared start of "ตารางเทียบจำนวนเที่ยว": who may read, and which factories.
require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../config/core.php';
// Resolves the signed-in ERP user, on the local site too; not specific to vehicles.
require_once __DIR__ . '/../middleware/require_vehicle_inspection_permission.php';
require_once __DIR__ . '/../middleware/require_trip_permission.php'; // requireKpnDriverService()
require_once __DIR__ . '/../objects/ArrangeStatus.php';
require_once __DIR__ . '/../objects/OpAccessScope.php';
require_once __DIR__ . '/../objects/TripCompare.php';
require_once __DIR__ . '/../objects/TripSummary.php';

/**
 * Operation sees its own factories, its head and every other permitted role all of them.
 * @return list<string>|null null = every factory
 */
function tripCompareScope(): ?array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        sendResponse(405, 'error', 'Method not allowed.');
    }
    $actor = requireVehicleInspectionPermission(Permission::TRIP_COMPARE_READ);
    try {
        $userDb = static function (): PDO { return Database::connect('kpattgroup_user'); };
        return ArrangeStatus::isOperationHead($actor['role'], $actor['posit'], $userDb)
            ? null
            : OpAccessScope::allowedCompanies($userDb(), Database::connect('kpattgroup_mk'), $actor);
    } catch (Throwable $exception) {
        tripCompareUnavailable($exception);
    }
}

/** @return never */
function tripCompareUnavailable(Throwable $exception): void
{
    error_log('[Trip Compare] Request failed: ' . get_class($exception));
    sendResponse(503, 'error', 'Trip comparison is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
    exit;
}
