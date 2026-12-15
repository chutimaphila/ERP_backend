<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
if (ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled()) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
    require_once __DIR__ . '/../config/microsoft_auth.php';
}
require_once __DIR__ . '/../config/core.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
require_once __DIR__ . '/../objects/Permission.php';
requireDriverPermission(Permission::OP_ACCESS_MANAGE);

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/OpAccessRepository.php';

try {
    $repository = new OpAccessRepository(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'));
    sendResponse(200, 'success', 'OP access retrieved successfully.', $repository->overview());
} catch (Throwable $exception) {
    error_log('[OP Access API] Overview lookup failed.');
    sendResponse(500, 'error', 'Unable to retrieve OP access.');
}
