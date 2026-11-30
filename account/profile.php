<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/microsoft_auth.php';
require_once __DIR__ . '/../objects/AccountProfileLookup.php';
require_once __DIR__ . '/../objects/LocalMicrosoftProfileSession.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

if (!ErpApiConfig::isLocalMicrosoftProfileEnabled()) {
    sendResponse(404, 'error', 'Endpoint not available.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    sendResponse(405, 'error', 'Method not allowed.');
}

try {
    $identity = LocalMicrosoftProfileSession::identity();
    if ($identity === null) {
        sendResponse(401, 'error', 'Authentication required.');
    }
    $tenant = MicrosoftAuthConfig::fromEnvironment()->tenantId();
    if (!hash_equals($tenant, $identity['tenant'])) {
        sendResponse(401, 'error', 'Authentication required.');
    }
    $profile = (new AccountProfileLookup(Database::connect('kpattgroup_user')))
        ->findForTrustedIdentity($identity['email'], $identity['oid']);
    sendResponse(200, 'success', 'Account profile retrieved successfully.', $profile);
} catch (AccountProfileNotFoundException) {
    sendResponse(404, 'error', 'Account profile not found.');
} catch (AccountProfileAmbiguousException) {
    sendResponse(409, 'error', 'Account profile mapping is ambiguous.');
} catch (AccountProfileIdentityMismatchException) {
    sendResponse(403, 'error', 'Account profile identity does not match.');
} catch (AccountProfileLookupException) {
    sendResponse(500, 'error', 'Unable to retrieve account profile.');
} catch (Throwable $exception) {
    error_log('[Account Profile API] Request failed.');
    sendResponse(500, 'error', 'Unable to retrieve account profile.');
}
