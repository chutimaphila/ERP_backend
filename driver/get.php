<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/Driver.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}

try {
    $employeeCode = $_GET['employee_code'] ?? '';

    if (!is_string($employeeCode)) {
        sendResponse(400, 'error', 'Invalid employee_code.');
    }

    $employeeCode = trim($employeeCode);

    if ($employeeCode === '') {
        sendResponse(400, 'error', 'Employee code is required.');
    }

    if (strlen($employeeCode) > 20) {
        sendResponse(400, 'error', 'Employee code must not exceed 20 characters.');
    }

    $db = Database::connect('kpattgroup_admin');
    $driver = new Driver($db);
    $result = $driver->getByCode($employeeCode);

    if ($result === false) {
        sendResponse(404, 'error', 'Driver not found.');
    }

    sendResponse(200, 'success', 'Driver retrieved successfully.', $result);
} catch (Throwable $e) {
    error_log('[Driver Get API Error] ' . $e->getMessage());
    sendResponse(500, 'error', 'Unable to retrieve driver information.');
}
