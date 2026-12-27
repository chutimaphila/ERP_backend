<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

require_once __DIR__ . '/../objects/PaymentRequestFileStorage.php';

// POST /api/payment-request/files/upload (multipart: requestId, file): one PDF, JPEG or PNG up to 10 MB per request.
$actor = PaymentRequestEndpoint::begin('POST', false);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $upload = $_FILES['file'] ?? null;
    // Over post_max_size PHP drops the whole body, so "no file" also means "too large".
    if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
        || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
        throw new InvalidArgumentException('The file must be a PDF, JPEG or PNG up to 10 MB.');
    }
    $requestId = PaymentRequestInput::id($_POST['requestId'] ?? null, 'requestId');
    $bytes = (string) file_get_contents($upload['tmp_name'], false, null, 0, PaymentRequestFileStorage::MAX_BYTES + 1);
    PaymentRequestFileStorage::detect($bytes); // 400 before touching the disk
    $store = PaymentRequestEndpoint::store();
    $store->assertCanAddFile($requestId, $actor);
    $storage = PaymentRequestFileStorage::fromEnv();
    $stored = $storage->write($bytes);
    try {
        $file = $store->addFile($requestId, PaymentRequestInput::fileName($upload['name'] ?? null), $stored, $actor);
    } catch (Throwable $exception) {
        $storage->deleteAll([$stored['name']]);
        throw $exception;
    }
    sendResponse(201, 'success', 'File saved.', $file);
});
