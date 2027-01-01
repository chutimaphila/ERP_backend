<?php

declare(strict_types=1);

// GET /api/trip/compare/cycles?company=: the factory's billing cycles, the same ones as on "ตารางเที่ยววิ่ง" (/api/trip/billing).
require_once __DIR__ . '/compare_common.php';
['allowed' => $allowed] = tripCompareScope();

try {
    $company = TripManagement::company($_GET['company'] ?? null);
} catch (InvalidArgumentException $exception) {
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
}
if (!OpAccessScope::companyAllowed($allowed, $company)) {
    sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
}
$client = requireKpnDriverService();
try {
    $billing = tripCompareBilling($client, $company);
    if ($billing === null) {
        throw new UnexpectedValueException('KPN DRIVER refused the request.');
    }
} catch (Throwable $exception) {
    tripCompareUnavailable($exception);
}
sendResponse(200, 'success', 'Billing cycles retrieved successfully.', ['available' => $billing['available'], 'cycle' => $billing['cycle'], 'cycles' => $billing['cycles']]);
