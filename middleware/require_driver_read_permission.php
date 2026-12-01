<?php

declare(strict_types=1);

require_once __DIR__ . '/require_session.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

/** Use the existing ERP session and deny-by-default role policy for file reads. */
function requireDriverReadPermission(): array
{
    $user = requireAuthenticatedSession();

    try {
        $rolePolicy = RoleAuthorizationPolicy::fromArray(
            require __DIR__ . '/../config/authorization.php'
        );
    } catch (Throwable) {
        error_log('[Driver File Authorization] Policy configuration unavailable.');
        header('Cache-Control: private, no-store');
        if (function_exists('sendResponse')) {
            sendResponse(503, 'error', 'Driver file access is unavailable.');
        }
        http_response_code(503);
        echo json_encode(['status' => 'error', 'message' => 'Driver file access is unavailable.']);
        exit;
    }

    if (!$rolePolicy->allows($user['role'] ?? null, Permission::DRIVER_READ)) {
        header('Cache-Control: private, no-store');
        if (function_exists('sendResponse')) {
            sendResponse(403, 'error', 'Permission denied.');
        }
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Permission denied.']);
        exit;
    }

    return $user;
}
