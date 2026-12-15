<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
if (ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled()) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_vehicle_read_permission.php';
$user = requireVehicleReadPermission(true);

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/OpAccessScope.php';
require_once __DIR__ . '/../objects/VehicleCustomerLookup.php';

try {
    $localEmail = null;
    if (!isset($user['id']) && !empty($GLOBALS['SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT'])) {
        require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
        $identity = LocalMicrosoftProfileSession::identity();
        $localEmail = is_array($identity) ? ($identity['email'] ?? null) : null;
    }
    // Operation users only see the factories assigned to them; every other role sees all.
    $allowed = OpAccessScope::allowedCustomerIds(Database::connect('kpattgroup_user'), $user, $localEmail);
    $customers = (new VehicleCustomerLookup(Database::connect('kpattgroup_mk')))->uniqueCustomers($allowed);
    // One factory with several customer codes (e.g. UNIVANCE) is one card.
    $seen = [];
    $customers = array_values(array_filter($customers, static function (array $row) use (&$seen): bool {
        $name = strtoupper(trim((string) $row['SHORT_NAME']));
        if ($name === '') {
            return true;
        }
        return !isset($seen[$name]) && ($seen[$name] = true);
    }));
    sendResponse(200, 'success', 'Booking customers retrieved successfully.', $customers);
} catch (Throwable $exception) {
    error_log('[Booking API] Customer lookup failed.');
    sendResponse(500, 'error', 'Unable to retrieve booking customers.');
}
