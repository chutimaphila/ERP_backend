<?php

declare(strict_types=1);

/** GET /api/{driver|employee}/options: combo-box choices for the add/edit form. */
function handleDriverOptions(string $scope): void
{
    require_once __DIR__ . '/../config/standalone_auth.php';
    if (ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled()) {
        require_once __DIR__ . '/../config/use_local_profile_session.php';
    }
    require_once __DIR__ . '/../config/core.php';
    require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
    require_once __DIR__ . '/DriverWriteRepository.php';
    require_once __DIR__ . '/../config/erp_database.php';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') sendResponse(405, 'error', 'Method not allowed.');
    // Every role that may create in a registry may also update it (config/authorization.php).
    requireDriverPermission($scope === 'employee' ? Permission::EMPLOYEE_UPDATE : Permission::DRIVER_UPDATE);
    try {
        $options = (new DriverWriteRepository(Database::connectDriverWrite(), $scope))->options();
    } catch (Throwable $error) {
        error_log('[Driver options] Lookup failed.');
        sendResponse(503, 'error', 'Employee options unavailable.');
    }
    $options['EMPLOYEE_TYPE'] = $scope === 'employee' ? ['KPN'] : DriverWriteRepository::DRIVER_EMPLOYEE_TYPES;
    sendResponse(200, 'success', 'Employee options.', $options);
}

/** Scope 'driver' serves /api/driver/*, 'employee' serves /api/employee/* (non-driver positions). */
function handleDriverWrite(string $action, string $scope = 'driver'): void
{
    require_once __DIR__ . '/../config/standalone_auth.php';
    $local = ErpApiConfig::isLocalMicrosoftProfileEnabled() && !StandaloneAuthConfig::isEnabled();
    if ($local) require_once __DIR__ . '/../config/use_local_profile_session.php';
    require_once __DIR__ . '/../config/core.php';
    require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
    require_once __DIR__ . '/AuthRequestSecurity.php';
    require_once __DIR__ . '/AuthSession.php';
    require_once __DIR__ . '/DriverWriteRepository.php';
    require_once __DIR__ . '/VehicleCustomerLookup.php';
    require_once __DIR__ . '/../config/erp_database.php';
    $permissions = $scope === 'employee'
        ? ['create' => Permission::EMPLOYEE_CREATE, 'update' => Permission::EMPLOYEE_UPDATE, 'resign' => Permission::EMPLOYEE_DELETE]
        : ['create' => Permission::DRIVER_CREATE, 'update' => Permission::DRIVER_UPDATE, 'resign' => Permission::DRIVER_DELETE];
    $method = $action === 'update' ? 'PATCH' : 'POST';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) sendResponse(405, 'error', 'Method not allowed.');
    requireDriverPermission($permissions[$action]);
    if (!AuthRequestSecurity::hasTrustedOrigin()) sendResponse(403, 'error', 'Origin not allowed.');
    $multipart = $action === 'create' && strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) === 'multipart/form-data';
    if (!$multipart && !AuthRequestSecurity::hasJsonContentType()) sendResponse(415, 'error', 'JSON required.');
    $token = AuthRequestSecurity::submittedCsrfToken();
    if (!($local ? LocalMicrosoftProfileSession::verifyCsrfToken($token) : AuthSession::verifyCsrfToken($token))) {
        sendResponse(403, 'error', 'Invalid security token.');
    }
    if ($multipart) {
        if (count($_POST) !== 2 || !is_string($_POST['fields'] ?? null) || !is_string($_POST['documents'] ?? null)
            || !$_FILES || json_decode($_POST['documents'], true) !== array_keys($_FILES)) {
            sendResponse(422, 'error', 'Incomplete document upload.');
        }
        $body = '{"fields":' . $_POST['fields'] . '}';
    } else {
        $body = file_get_contents('php://input', false, null, 0, 16385);
    }
    if (!is_string($body) || strlen($body) > 16384) sendResponse(400, 'error', 'Invalid request size.');
    $request = json_decode($body);
    $keys = $action === 'create' ? ['fields'] : ($action === 'resign' ? ['code', 'reason'] : ['code', 'fields']);
    if (!$request instanceof stdClass || count(get_object_vars($request)) !== count($keys)
        || array_diff($keys, array_keys(get_object_vars($request)))
        || ($action !== 'resign' && !$request->fields instanceof stdClass)) {
        sendResponse(400, 'error', 'Invalid request.');
    }
    $code = $request->code ?? null;
    if ($action !== 'create' && (!is_string($code) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $code))) {
        sendResponse(400, 'error', 'Invalid employee locator.');
    }
    try {
        $fields = $action === 'resign' ? [] : DriverWriteRepository::validate(get_object_vars($request->fields), $action === 'create', $scope);
        $reason = $action === 'resign' ? DriverWriteRepository::validateReason($request->reason) : null;
        // Picked from the customer list only: an unknown code is refused, never created.
        if (($fields['M_CUSTOMER'] ?? null) !== null) {
            $customer = (new VehicleCustomerLookup(Database::connect('kpattgroup_mk')))->detail($fields['M_CUSTOMER']);
            if ($customer === null) throw new InvalidArgumentException('Customer CODE is unknown or ambiguous.');
            $fields['M_CUSTOMER'] = $customer['CODE'];
        }
        try {
            $db = Database::connectDriverWrite();
        } catch (Throwable $error) {
            sendResponse(503, 'error', 'Driver write database unavailable.');
        }
        $storage = $multipart ? new LegacyDocumentStorage('employee') : null;
        $references = $storage ? $storage->store($_FILES) : [];
        try {
            $code = (new DriverWriteRepository($db, $scope))->save($action, $code, $fields, $references, $reason);
        } catch (Throwable $error) {
            if ($storage) $storage->discard();
            throw $error;
        }
        sendResponse($action === 'create' ? 201 : 200, 'success', 'Employee record saved.', ['code' => $code]);
    } catch (InvalidArgumentException $error) {
        sendResponse(422, 'error', $error->getMessage());
    } catch (OutOfBoundsException $error) {
        sendResponse(404, 'error', 'Active employee not found.');
    } catch (DomainException $error) {
        // DomainException messages here are fixed strings (no submitted values).
        error_log('[Driver write] Conflict: ' . $error->getMessage());
        sendResponse(409, 'error', 'Conflicting employee record.');
    } catch (PDOException $error) {
        // Codes only: driver messages can echo submitted values.
        $driverCode = is_array($error->errorInfo ?? null) ? (int) ($error->errorInfo[1] ?? 0) : 0;
        if (strncmp((string) $error->getCode(), '23', 2) === 0) {
            error_log('[Driver write] Conflict: integrity (SQLSTATE ' . $error->getCode() . ', code ' . $driverCode . ').');
            sendResponse(409, 'error', 'Conflicting employee record.');
        }
        error_log('[Driver write] Database operation failed (SQLSTATE ' . $error->getCode() . ', code ' . $driverCode . ').');
        sendResponse(500, 'error', 'Unable to save driver.');
    } catch (Throwable $error) {
        // Class and location only: messages can echo submitted values.
        error_log('[Driver write] Operation failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').');
        sendResponse(500, 'error', 'Unable to save driver.');
    }
}
