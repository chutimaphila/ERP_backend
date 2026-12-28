<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/payment-request/report?period=YYYY-MM-DD or YYYY-MM: what was paid then, with signatures.
$actor = PaymentRequestEndpoint::begin('GET');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    header('Cache-Control: no-store');
    sendResponse(200, 'success', 'Report retrieved.', PaymentRequestEndpoint::store()->paymentReport($_GET['period'] ?? null, $actor));
});
