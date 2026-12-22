<?php

declare(strict_types=1);

/**
 * /api/archive/{employees|vehicles} (GET, archive.read) and /api/archive/{employee|vehicle}-restore
 * (POST, archive.restore, trusted Origin + CSRF). See docs/adminhr-driver-crud.md.
 */
function handleArchive(string $action): void
{
    require_once __DIR__ . '/../config/standalone_auth.php';
    $local = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled();
    if ($local) require_once __DIR__ . '/../config/use_local_profile_session.php';
    require_once __DIR__ . '/../config/core.php';
    require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
    require_once __DIR__ . '/AuthRequestSecurity.php';
    require_once __DIR__ . '/AuthSession.php';
    require_once __DIR__ . '/ArchiveRepository.php';
    require_once __DIR__ . '/../config/erp_database.php';

    $restore = in_array($action, ['employee-restore', 'vehicle-restore'], true);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== ($restore ? 'POST' : 'GET')) sendResponse(405, 'error', 'Method not allowed.');
    $granted = requireDriverPermission($restore ? Permission::ARCHIVE_RESTORE : Permission::ARCHIVE_READ);
    $id = null;
    $code = null;
    if ($restore) {
        if (!AuthRequestSecurity::hasTrustedOrigin()) sendResponse(403, 'error', 'Origin not allowed.');
        if (!AuthRequestSecurity::hasJsonContentType()) sendResponse(415, 'error', 'JSON required.');
        $token = AuthRequestSecurity::submittedCsrfToken();
        if (!($local ? LocalMicrosoftProfileSession::verifyCsrfToken($token) : AuthSession::verifyCsrfToken($token))) {
            sendResponse(403, 'error', 'Invalid security token.');
        }
        $body = file_get_contents('php://input', false, null, 0, 1025);
        $request = is_string($body) && strlen($body) <= 1024 ? json_decode($body) : null;
        $key = $action === 'vehicle-restore' ? 'id' : 'code';
        if (!$request instanceof stdClass || array_keys(get_object_vars($request)) !== [$key]) {
            sendResponse(400, 'error', 'Invalid request.');
        }
        if ($key === 'id') {
            $id = $request->id;
            if (!is_int($id) || $id < 1) sendResponse(400, 'error', 'Invalid vehicle ID.');
        } else {
            $code = $request->code;
            if (!is_string($code) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', trim($code))) {
                sendResponse(400, 'error', 'Invalid employee locator.');
            }
        }
    }
    session_write_close();

    try {
        $repository = new ArchiveRepository(Database::connectDriverWrite());
    } catch (Throwable $error) {
        sendResponse(503, 'error', 'Archive database unavailable.');
    }
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    try {
        if ($action === 'employees') {
            sendResponse(200, 'success', 'Resigned employees.',
                $repository->employees(in_array(Permission::ARCHIVE_REASON_READ, $granted, true)));
        }
        if ($action === 'vehicles') sendResponse(200, 'success', 'Deleted vehicles.', $repository->vehicles());
        if ($action === 'employee-restore') {
            sendResponse(200, 'success', 'Employee restored.', ['code' => $repository->restoreEmployee($code, $now)]);
        }
        $repository->restoreVehicle($id, $now);
        sendResponse(200, 'success', 'Vehicle restored.', ['id' => $id]);
    } catch (InvalidArgumentException $error) {
        sendResponse(422, 'error', $error->getMessage());
    } catch (OutOfBoundsException $error) {
        sendResponse(404, 'error', 'Archived record not found.');
    } catch (DomainException $error) {
        // Fixed strings only (no stored values).
        error_log('[Archive] Conflict: ' . $error->getMessage());
        sendResponse(409, 'error', 'Conflicting record.');
    } catch (PDOException $error) {
        $driverCode = is_array($error->errorInfo ?? null) ? (int) ($error->errorInfo[1] ?? 0) : 0;
        error_log('[Archive] Database operation failed (SQLSTATE ' . $error->getCode() . ', code ' . $driverCode . ').');
        if (strncmp((string) $error->getCode(), '23', 2) === 0) sendResponse(409, 'error', 'Conflicting record.');
        // 1142: the write account lacks DELETE on the archive table (see docs/adminhr-driver-crud.md).
        if ($driverCode === 1142) sendResponse(503, 'error', 'Restore is not enabled on the database yet.');
        sendResponse(500, 'error', 'Archive operation failed.');
    } catch (Throwable $error) {
        error_log('[Archive] Operation failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').');
        sendResponse(500, 'error', 'Archive operation failed.');
    }
}
