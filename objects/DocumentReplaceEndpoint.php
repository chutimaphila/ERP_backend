<?php

declare(strict_types=1);

/**
 * POST multipart {code|id, type, file}: replace one stored document of a driver, company employee
 * or vehicle. The old file is deleted only after the new reference is committed and no row uses it.
 */
function handleDocumentReplace(string $scope): void
{
    require_once __DIR__ . '/../config/standalone_auth.php';
    $local = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled();
    if ($local) require_once __DIR__ . '/../config/use_local_profile_session.php';
    require_once __DIR__ . '/../config/core.php';
    require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
    require_once __DIR__ . '/AuthRequestSecurity.php';
    require_once __DIR__ . '/AuthSession.php';
    require_once __DIR__ . '/LegacyDocumentStorage.php';
    require_once __DIR__ . '/DocumentReplaceRepository.php';
    require_once __DIR__ . '/../config/erp_database.php';
    $permission = ['driver' => Permission::DRIVER_UPDATE, 'employee' => Permission::EMPLOYEE_UPDATE,
        'vehicle' => Permission::VEHICLE_UPDATE][$scope];
    $vehicle = $scope === 'vehicle';
    $group = $vehicle ? 'vehicles' : 'employee';
    $key = $vehicle ? 'id' : 'code';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') sendResponse(405, 'error', 'Method not allowed.');
    requireDriverPermission($permission);
    if (!AuthRequestSecurity::hasTrustedOrigin()) sendResponse(403, 'error', 'Origin not allowed.');
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'multipart/form-data') {
        sendResponse(415, 'error', 'Multipart upload required.');
    }
    $token = AuthRequestSecurity::submittedCsrfToken();
    if (!($local ? LocalMicrosoftProfileSession::verifyCsrfToken($token) : AuthSession::verifyCsrfToken($token))) {
        sendResponse(403, 'error', 'Invalid security token.');
    }
    $locator = $_POST[$key] ?? null;
    $type = $_POST['type'] ?? null;
    $column = is_string($type) ? LegacyDocumentStorage::columnForType($group, $type) : null;
    if (count($_POST) !== 2 || !is_string($locator) || $column === null || array_keys($_FILES) !== ['file']
        || !($vehicle ? preg_match('/\A[1-9][0-9]{0,9}\z/', $locator) : preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $locator))) {
        sendResponse(400, 'error', 'Invalid document request.');
    }
    try {
        try {
            $db = $vehicle ? Database::connectVehicleWrite() : Database::connectDriverWrite();
        } catch (Throwable $error) {
            sendResponse(503, 'error', 'Document write database unavailable.');
        }
        $storage = new LegacyDocumentStorage($group);
        $reference = $storage->store([$type => $_FILES['file']])[$column];
        try {
            $result = (new DocumentReplaceRepository($db, $scope))
                ->replace($vehicle ? (int) $locator : $locator, $column, $reference, (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s'));
        } catch (Throwable $error) {
            $storage->discard();
            throw $error;
        }
        // shortcut: old private vdoc-* vehicle files are left on disk; remove them if that folder must be cleaned.
        if ($result['previous'] !== null && !$result['stillUsed'] && !$storage->remove($type, $result['previous'])) {
            error_log('[Document replace] Previous document was not deleted.');
        }
        sendResponse(200, 'success', 'Document replaced.', [$key => $locator, 'type' => $type, 'reference' => $reference]);
    } catch (InvalidArgumentException $error) {
        sendResponse(422, 'error', $error->getMessage());
    } catch (OutOfBoundsException $error) {
        sendResponse(404, 'error', 'Active record not found.');
    } catch (DomainException $error) {
        sendResponse(409, 'error', 'Conflicting record.');
    } catch (Throwable $error) {
        error_log('[Document replace] Operation failed.');
        sendResponse(500, 'error', 'Unable to replace document.');
    }
}
