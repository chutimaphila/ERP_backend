<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/AuthSession.php';

/**
 * Require an authenticated server-side session and return the ERP-backed user.
 * This guard checks authentication only; role authorization is a separate step.
 */
function requireAuthenticatedSession(): array
{
    try {
        $user = AuthSession::authenticatedUser();
    } catch (Throwable $exception) {
        error_log('[Authentication Guard] Session validation failed.');
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'status' => 'error',
            'message' => 'Unable to validate the authentication session.',
            'data' => ['code' => 'AUTH_SESSION_ERROR']
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    if ($user === null) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');

        $response = [
            'status' => 'error',
            'message' => 'Authentication required.',
            'data' => ['code' => 'AUTH_REQUIRED']
        ];

        if (function_exists('sendResponse')) {
            sendResponse(401, 'error', $response['message'], $response['data']);
        }

        echo json_encode(
            $response,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        exit;
    }

    return $user;
}
