<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/payment-request/accountants: Account users the Managing Director can assign.
$actor = PaymentRequestEndpoint::begin('GET');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    sendResponse(200, 'success', 'Users retrieved.', PaymentRequestEndpoint::store()->accountants($actor));
});
