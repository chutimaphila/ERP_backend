<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/payment-request/file?id=: the attachment bytes; 404 when the caller cannot see its request.
$actor = PaymentRequestEndpoint::begin('GET');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    PaymentRequestEndpoint::sendFile(PaymentRequestEndpoint::store()->file(PaymentRequestInput::id($_GET['id'] ?? null), $actor));
});
