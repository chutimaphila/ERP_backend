<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/microsoft_auth.php';
require_once __DIR__ . '/../config/standalone_auth.php';
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/AccountProfileLookup.php';
require_once __DIR__ . '/../objects/ErpUserPrincipal.php';
require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
require_once __DIR__ . '/../objects/StandaloneAuthenticationService.php';
require_once __DIR__ . '/../objects/LocalRequestPolicy.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

try {
    $localStandaloneAuth = ErpApiConfig::getAppEnvironment() === 'local';
    if ($localStandaloneAuth) {
        if (!LocalRequestPolicy::allowsLoopbackRequest(true)) {
            sendResponse(403, 'error', 'Request is not allowed.');
        }
        StandaloneAuthConfig::assertLocalAvailable();
    } else {
        StandaloneAuthConfig::assertAvailable();
    }
} catch (LogicException $exception) {
    sendResponse(404, 'error', 'Endpoint not available.');
} catch (Throwable $exception) {
    error_log('[Standalone Authentication API] Configuration validation failed.');
    sendResponse(503, 'error', 'Authentication service is unavailable.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
try {
    if (!AuthRequestSecurity::hasTrustedOrigin()) {
        sendResponse(403, 'error', 'Origin not allowed.');
    }
} catch (Throwable $exception) {
    sendResponse(503, 'error', 'Authentication service is unavailable.');
}
if (!AuthRequestSecurity::hasJsonContentType()) {
    sendResponse(415, 'error', 'Content-Type must be application/json.');
}
$contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > 65536) {
    sendResponse(413, 'error', 'Request body is too large.');
}
$body = file_get_contents('php://input');
if (!is_string($body) || $body === '' || strlen($body) > 65536) {
    sendResponse(400, 'error', 'Invalid request body.');
}
try {
    $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    sendResponse(400, 'error', 'Invalid request body.');
}
if (!is_array($payload) || PhpCompatibility::isList($payload) || !is_string($payload['id_token'] ?? null) || trim($payload['id_token']) === '') {
    sendResponse(400, 'error', 'id_token is required.');
}

try {
    $microsoftConfig = MicrosoftAuthConfig::fromEnvironment();
    $validator = $microsoftConfig->createTokenValidator();
    $service = new StandaloneAuthenticationService(
        static fn(string $token): VerifiedMicrosoftIdentity => $validator->validate($token),
        static fn(string $nonce): bool => AuthSession::consumePreAuthNonce($nonce),
        static fn(VerifiedMicrosoftIdentity $identity): ErpUserPrincipal =>
            (new AccountProfileLookup(Database::connect('kpattgroup_user')))
                ->findForVerifiedProductionIdentity($identity, $microsoftConfig->tenantId()),
        StandaloneAuthConfig::createEligibilityPolicy(),
        static fn(ErpUserPrincipal $principal): string => AuthSession::createStandaloneAuthenticatedSession($principal)
    );
    $result = $service->authenticate($payload['id_token']);
    sendResponse(200, 'success', 'Authentication successful.', $result);
} catch (StandaloneAuthenticationFailure $exception) {
    sendResponse(401, 'error', 'Authentication failed.');
} catch (AccountProfileLookupException $exception) {
    error_log('[Standalone Authentication API] ERP identity lookup failed.');
    sendResponse(503, 'error', 'Authentication service is unavailable.');
} catch (Throwable $exception) {
    error_log('[Standalone Authentication API] Request failed.');
    sendResponse(503, 'error', 'Authentication service is unavailable.');
}
