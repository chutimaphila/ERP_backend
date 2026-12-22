<?php

declare(strict_types=1);

require_once __DIR__ . '/require_trip_permission.php';
require_once __DIR__ . '/../objects/DailyCheckReport.php';

/**
 * "รายงานตรวจรถประจำวัน": Maintenance viewers only (DailyCheckReport::allowed), then the KPN DRIVER connection.
 * No factory scope: only Operation users are limited to factories, and they are refused here.
 */
function requireDailyCheckAccess(): KpnDriverClient
{
    $user = requireTripPermission(Permission::VEHICLE_INSPECTION_READ);
    try {
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    } catch (Throwable $exception) {
        tripAuthorizationError(503, 'TRIP_ACCESS_UNAVAILABLE', 'Daily checks are unavailable.');
    }
    if (!DailyCheckReport::allowed($policy, (string) $user['role'])) {
        tripAuthorizationError(403, 'PERMISSION_DENIED', 'Permission denied.');
    }

    return requireKpnDriverService();
}
