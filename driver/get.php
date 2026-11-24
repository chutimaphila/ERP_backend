<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/Driver.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}

try {
    $code = $_GET['code'] ?? '';

    if (!is_string($code)) {
        sendResponse(400, 'error', 'Invalid driver code.');
    }

    $code = trim($code);

    if ($code === '') {
        sendResponse(400, 'error', 'Driver code is required.');
    }

    if (strlen($code) > 64 || !preg_match('/^[a-zA-Z0-9\-_]+$/', $code)) {
        sendResponse(400, 'error', 'Invalid driver UUID/GUID format.');
    }

    $db = Database::connect('kpattgroup_admin');
    $driver = new Driver($db);
    $result = $driver->getByCode($code);

    if ($result === false) {
        sendResponse(404, 'error', 'Driver not found.');
    }

    sendResponse(200, 'success', 'Driver retrieved successfully.', $result);
} catch (Throwable $e) {
    error_log('[Driver Get API Error] ' . $e->getMessage());
    sendResponse(500, 'error', 'Unable to retrieve driver information.');
}
