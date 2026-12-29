<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/microsoft_auth.php';
require_once __DIR__ . '/../objects/AccountDutyStore.php';
require_once __DIR__ . '/../objects/ArrangeStatus.php';
require_once __DIR__ . '/../objects/AuthSession.php';
require_once __DIR__ . '/../objects/AccountProfileLookup.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';
require_once __DIR__ . '/../objects/MicrosoftProfileExchange.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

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
$frontendParts = is_string($frontend) ? parse_url($frontend) : false;
$sameOrigin = is_array($originParts) && is_array($frontendParts)
    && isset($originParts['scheme'], $originParts['host'], $frontendParts['scheme'], $frontendParts['host'])
    && in_array(strtolower($originParts['scheme']), ['http', 'https'], true)
    && in_array(strtolower($frontendParts['scheme']), ['http', 'https'], true)
    && $originParts['host'] !== '' && $frontendParts['host'] !== ''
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
if (!is_array($payload) || PhpCompatibility::isList($payload) || !is_string($payload['id_token'] ?? null) || $payload['id_token'] === '') {
    sendResponse(400, 'error', 'id_token is required.');
}

try {
    $validator = MicrosoftAuthConfig::fromEnvironment()->createTokenValidator();
    $rolePolicy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    $exchange = new MicrosoftProfileExchange(
        static fn(string $token): VerifiedMicrosoftIdentity => $validator->validate($token),
        static fn(string $nonce): bool => AuthSession::consumePreAuthNonce($nonce),
        static fn(VerifiedMicrosoftIdentity $identity): array =>
            (new AccountProfileLookup(Database::connect('kpattgroup_user')))->findForVerifiedIdentity($identity),
        static function (VerifiedMicrosoftIdentity $identity): void {
            LocalMicrosoftProfileSession::establish($identity);
        }
    );
    $profile = $exchange->exchange($payload['id_token']);
    $profile['permissions'] = $rolePolicy->permissionsFor($profile['role'] ?? null, $profile['posit'] ?? null);
    $profile['permissions'] = AccountDutyStore::withDutyPermissions($profile['permissions'], $profile['role'] ?? null, static function (): int {
        return AccountDutyStore::userIdByEmail(Database::connect('kpattgroup_user'), (string) (LocalMicrosoftProfileSession::identity()['email'] ?? ''));
    });
    $profile['permissions'] = ArrangeStatus::withHeadPermission($profile['permissions'], $profile['role'] ?? null, $profile['posit'] ?? null, static function (): PDO {
        return Database::connect('kpattgroup_user');
    });
    $profile['csrfToken'] = LocalMicrosoftProfileSession::csrfToken();
    sendResponse(200, 'success', 'Account profile retrieved successfully.', $profile);
} catch (MicrosoftProfileAuthenticationException $exception) {
    sendResponse(401, 'error', 'Microsoft authentication failed.');
} catch (AccountProfileMissingEmailException $exception) {
    sendResponse(422, 'error', 'Verified Microsoft account has no usable email claim.');
} catch (AccountProfileNotFoundException $exception) {
    sendResponse(404, 'error', 'Account profile not found.');
} catch (AccountProfileAmbiguousException $exception) {
    sendResponse(409, 'error', 'Account profile mapping is ambiguous.');
} catch (AccountProfileIdentityMismatchException $exception) {
    sendResponse(403, 'error', 'Account profile identity does not match.');
} catch (AccountProfileLookupException $exception) {
    sendResponse(500, 'error', 'Unable to retrieve account profile.');
} catch (InvalidArgumentException $exception) {
    error_log('[Microsoft Profile Exchange] Configuration validation failed.');
    sendResponse(500, 'error', 'Service configuration is unavailable.');
} catch (LogicException $exception) {
    sendResponse(409, 'error', 'Profile authentication cannot replace an ERP-authenticated session.');
} catch (Throwable $exception) {
    error_log('[Microsoft Profile Exchange] Request failed.');
    sendResponse(500, 'error', 'Unable to complete Microsoft profile exchange.');
}
