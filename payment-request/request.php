<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/payment-request?id=: one request with items, files, log and "can" flags.
$actor = PaymentRequestEndpoint::begin('GET');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    sendResponse(200, 'success', 'Request retrieved.', PaymentRequestEndpoint::store()->request(PaymentRequestInput::id($_GET['id'] ?? null), $actor));
});
