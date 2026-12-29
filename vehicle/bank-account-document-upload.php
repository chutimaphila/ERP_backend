<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/vehicle/bank-account/documents/upload (multipart: vehicleId, kind = id_card|bank_book, file): one PDF, JPEG or PNG up to 10 MB.
$actor = PaymentRequestEndpoint::begin('POST', false, Permission::PAYEE_WRITE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $vehicleId = PaymentRequestInput::id($_POST['vehicleId'] ?? null, 'vehicleId');
    $kind = PayeeDocumentStore::kind($_POST['kind'] ?? null);
    $bytes = PaymentRequestEndpoint::uploadedBytes();
    $store = PaymentRequestEndpoint::payeeDocuments();
    $owner = $store->ownerOf($vehicleId);
    $storage = PaymentRequestFileStorage::fromEnv();
    $stored = $storage->write($bytes);
    try {
        $store->add($vehicleId, $kind, $owner, PaymentRequestInput::fileName($_FILES['file']['name'] ?? null), $stored, $actor);
    } catch (Throwable $exception) {
        $storage->deleteAll([$stored['name']]);
        throw $exception;
    }
    sendResponse(201, 'success', 'Document saved.', ['saved' => true]);
});
