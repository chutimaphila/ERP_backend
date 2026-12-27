<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

require_once __DIR__ . '/../objects/PaymentRequestFileStorage.php';

// GET /api/payment-request/file?id=: the attachment bytes; 404 when the caller cannot see its request.
$actor = PaymentRequestEndpoint::begin('GET');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $file = PaymentRequestEndpoint::store()->file(PaymentRequestInput::id($_GET['id'] ?? null), $actor);
    $bytes = PaymentRequestFileStorage::fromEnv()->read($file['stored_name']);
    http_response_code(200);
    header('Content-Type: ' . $file['mime_type']);
    header('Content-Length: ' . strlen($bytes));
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($file['original_name']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
});
