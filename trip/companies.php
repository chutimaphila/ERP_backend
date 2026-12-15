<?php

declare(strict_types=1);

// GET /api/trip/companies: the factories for the picker of "จัดการเที่ยววิ่ง" (from KPN DRIVER / Bus Master).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/../middleware/require_trip_permission.php';
$user = requireTripPermission(Permission::TRIP_READ);
$client = requireKpnDriverService();

try {
    $answer = $client->request('GET', '/companies');
    $list = $answer['data']['companies'] ?? null;
    if ($answer['status'] !== 200 || !is_array($list)) {
        throw new UnexpectedValueException('Invalid factory list.');
    }
    // Operation users only see the factories assigned to them.
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/OpAccessScope.php';
    $allowed = OpAccessScope::allowedCompanies(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
    $companies = array_values(array_filter($list, static function ($name) use ($allowed): bool {
        return is_string($name) && OpAccessScope::companyAllowed($allowed, $name);
    }));
    sendResponse(200, 'success', 'Factories retrieved successfully.', ['companies' => $companies]);
} catch (Throwable $exception) {
    error_log('[Trip Management] Factory list is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
}
