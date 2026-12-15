<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
$localProfileMode = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled();
if ($localProfileMode) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'PUT') {
    header('Allow: PUT, OPTIONS');
    sendResponse(405, 'error', 'Method not allowed.');
}

require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/Permission.php';
if ($localProfileMode) {
    require_once __DIR__ . '/../config/microsoft_auth.php';
}
requireDriverPermission(Permission::OP_ACCESS_MANAGE);

if (!AuthRequestSecurity::hasTrustedOrigin()) {
    sendResponse(403, 'error', 'Origin not allowed.');
}
if (!AuthRequestSecurity::hasJsonContentType()) {
    sendResponse(415, 'error', 'Content-Type must be application/json.');
}
$csrfValid = $localProfileMode
    ? LocalMicrosoftProfileSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())
    : AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken());
if (!$csrfValid) {
    sendResponse(403, 'error', 'Invalid request security token.');
}

$body = file_get_contents('php://input');
if (!is_string($body) || strlen($body) > 16384) {
    sendResponse(400, 'error', 'Request body is invalid.');
}

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/OpAccessRequest.php';
require_once __DIR__ . '/../objects/OpAccessRepository.php';

try {
    $request = OpAccessRequest::fromJson($body);
} catch (InvalidArgumentException $exception) {
    sendResponse(422, 'error', $exception->getMessage());
}

try {
    (new OpAccessRepository(
        Database::connect('kpattgroup_user'),
        Database::connect('kpattgroup_mk'),
        Database::connectUserAccessWrite()
    ))->replace($request['user_id'], $request['customer_ids']);
    sendResponse(200, 'success', 'OP access saved successfully.', [
        'user_id' => $request['user_id'],
        'customer_ids' => $request['customer_ids'],
    ]);
} catch (InvalidArgumentException $exception) {
    sendResponse(422, 'error', $exception->getMessage());
} catch (Throwable $exception) {
    error_log('[OP Access API] Saving access failed.');
    sendResponse(500, 'error', 'Unable to save OP access.');
}
