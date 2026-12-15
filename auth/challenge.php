<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/standalone_auth.php';
// Local standalone authentication must use the ERP session namespace. The separate
// profile-only namespace remains selected when standalone auth is not explicitly enabled.
$localStandaloneAuth = ErpApiConfig::getAppEnvironment() === 'local' && StandaloneAuthConfig::isEnabled();
if (!$localStandaloneAuth) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';

// Set these after core.php starts the PHP session, which may set cache headers.
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';

if ($localStandaloneAuth) {
    require_once __DIR__ . '/../objects/LocalRequestPolicy.php';
    if (!LocalRequestPolicy::allowsLoopbackRequest(true)) {
        sendResponse(403, 'error', 'Request is not allowed.');
    }
    try {
        StandaloneAuthConfig::assertLocalAvailable();
    } catch (LogicException $exception) {
        sendResponse(404, 'error', 'Endpoint not available.');
    } catch (Throwable $exception) {
        error_log('[Authentication Challenge API] Local configuration validation failed.');
        sendResponse(503, 'error', 'Authentication service is unavailable.');
    }
} elseif (ErpApiConfig::getAppEnvironment() === 'production') {
    try {
        StandaloneAuthConfig::assertAvailable();
    } catch (LogicException $exception) {
        sendResponse(404, 'error', 'Endpoint not available.');
    } catch (Throwable $exception) {
        error_log('[Authentication Challenge API] Configuration validation failed.');
        sendResponse(503, 'error', 'Authentication service is unavailable.');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}

$parseOrigin = static function ($value, bool $allowConfiguredPath): ?array {
    if (!is_string($value) || $value === '' || trim($value) !== $value) {
        return null;
    }

    $parts = parse_url($value);
    if (
        !is_array($parts) ||
        !isset($parts['scheme'], $parts['host']) ||
        isset($parts['user']) ||
        isset($parts['pass']) ||
        isset($parts['query']) ||
        isset($parts['fragment']) ||
        (!$allowConfiguredPath && isset($parts['path']))
    ) {
        return null;
    }

    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);

    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return null;
    }

    if (PhpCompatibility::startsWith($host, '[') && PhpCompatibility::endsWith($host, ']')) {
        if (filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
    } elseif (!preg_match(
        '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\.?$/i',
        $host
    )) {
        return null;
    }

    if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
        return null;
    }

    $defaultPort = $scheme === 'https' ? 443 : 80;

    return [
        'scheme' => $scheme,
        'host' => $host,
        'port' => $parts['port'] ?? $defaultPort
    ];
};

$requestOrigin = $parseOrigin($_SERVER['HTTP_ORIGIN'] ?? null, false);
$frontendOrigin = $parseOrigin(ErpApiConfig::getFrontendUrl(), true);

if ($requestOrigin === null || $frontendOrigin === null || $requestOrigin !== $frontendOrigin) {
    sendResponse(403, 'error', 'Origin not allowed.');
}

try {
    if (!$localStandaloneAuth && ErpApiConfig::isLocalMicrosoftProfileEnabled()) {
        LocalMicrosoftProfileSession::clearForNewSignIn();
    }
    $nonce = AuthSession::createPreAuthNonce();
} catch (LogicException $exception) {
    sendResponse(409, 'error', 'An authenticated session already exists.');
} catch (Throwable $exception) {
    error_log('[Authentication Challenge API] Challenge creation failed.');
    sendResponse(500, 'error', 'Unable to create authentication challenge.');
}

sendResponse(200, 'success', 'Authentication challenge created.', [
    'nonce' => $nonce,
    'expiresIn' => AuthConfig::preAuthTimeout()
]);
