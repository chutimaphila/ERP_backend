<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

if (!ErpApiConfig::isLocalMicrosoftProfileEnabled()) {
    sendResponse(404, 'error', 'Endpoint not available.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
$frontend = ErpApiConfig::getFrontendUrl();
$originParts = is_string($origin) ? parse_url($origin) : false;
$frontendParts = parse_url($frontend);
$sameOrigin = is_array($originParts) && is_array($frontendParts)
    && isset($originParts['scheme'], $originParts['host'], $frontendParts['scheme'], $frontendParts['host'])
    && in_array(strtolower($originParts['scheme']), ['http', 'https'], true)
    && in_array(strtolower($frontendParts['scheme']), ['http', 'https'], true)
    && !array_key_exists('path', $originParts)
    && !array_key_exists('query', $originParts)
    && !array_key_exists('fragment', $originParts)
    && !array_key_exists('user', $originParts)
    && !array_key_exists('pass', $originParts)
    && strtolower($originParts['scheme']) === strtolower($frontendParts['scheme'])
    && strtolower($originParts['host']) === strtolower($frontendParts['host'])
    && ($originParts['port'] ?? (strtolower($originParts['scheme']) === 'https' ? 443 : 80))
        === ($frontendParts['port'] ?? (strtolower($frontendParts['scheme']) === 'https' ? 443 : 80));
if (!$sameOrigin) {
    sendResponse(403, 'error', 'Origin not allowed.');
}
if (preg_match('/\Aapplication\/json(?:\s*;|\z)/i', trim($_SERVER['CONTENT_TYPE'] ?? '')) !== 1) {
    sendResponse(415, 'error', 'Content-Type must be application/json.');
}

try {
    LocalMicrosoftProfileSession::logout();
    sendResponse(200, 'success', 'Profile session logged out.');
} catch (Throwable $exception) {
    error_log('[Account Profile Logout] Session invalidation failed.');
    sendResponse(500, 'error', 'Unable to log out of account profile.');
}
