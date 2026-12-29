<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/payment-request/files/upload (multipart: requestId, file): one PDF, JPEG or PNG up to 10 MB per request.
$actor = PaymentRequestEndpoint::begin('POST', false);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $bytes = PaymentRequestEndpoint::uploadedBytes();
    $requestId = PaymentRequestInput::id($_POST['requestId'] ?? null, 'requestId');
    $store = PaymentRequestEndpoint::store();
    $store->assertCanAddFile($requestId, $actor);
    $storage = PaymentRequestFileStorage::fromEnv();
    $stored = $storage->write($bytes);
    try {
        $file = $store->addFile($requestId, PaymentRequestInput::fileName($_FILES['file']['name'] ?? null), $stored, $actor);
    } catch (Throwable $exception) {
        $storage->deleteAll([$stored['name']]);
        throw $exception;
    }
    sendResponse(201, 'success', 'File saved.', $file);
});
