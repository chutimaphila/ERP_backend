<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/standalone_auth.php';
$localStandaloneAuth = ErpApiConfig::getAppEnvironment() === 'local' && StandaloneAuthConfig::isEnabled();
if (!$localStandaloneAuth) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/standalone_auth.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$localProfileMode = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !$localStandaloneAuth;
if (!$localProfileMode) {
    try {
        if ($localStandaloneAuth) {
            require_once __DIR__ . '/../objects/LocalRequestPolicy.php';
            if (!LocalRequestPolicy::allowsLoopbackRequest(true)) {
                sendResponse(403, 'error', 'Request is not allowed.');
            }
            StandaloneAuthConfig::assertLocalAvailable();
        } else {
            StandaloneAuthConfig::assertAvailable();
        }
    } catch (LogicException $compatException) {
        sendResponse(404, 'error', 'Endpoint not available.');
    } catch (Throwable $compatException) {
        error_log('[Standalone Account Logout] Configuration validation failed.');
        sendResponse(503, 'error', 'Authentication service is unavailable.');
    }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
if (!$localProfileMode) {
    if (!AuthRequestSecurity::hasTrustedOrigin()) {
        sendResponse(403, 'error', 'Origin not allowed.');
    }
    if (AuthSession::authenticationType() !== 'standalone') {
        sendResponse(401, 'error', 'Authentication required.');
    }
    if (!AuthRequestSecurity::hasJsonContentType()) {
        sendResponse(415, 'error', 'Content-Type must be application/json.');
    }
    if (!AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())) {
        sendResponse(403, 'error', 'Invalid request security token.');
    }
    try {
        AuthSession::destroy();
        sendResponse(200, 'success', 'Application session logged out.');
    } catch (Throwable $compatException) {
        error_log('[Standalone Account Logout] Session invalidation failed.');
        sendResponse(500, 'error', 'Unable to log out.');
    }
}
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
