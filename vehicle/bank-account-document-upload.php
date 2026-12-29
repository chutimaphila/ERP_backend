<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/vehicle/bank-account/documents/upload (multipart: vehicleId, kind = id_card|bank_book, file): one PDF, JPEG or PNG up to 10 MB; replaces the file of that kind.
PaymentRequestEndpoint::begin('POST', false, Permission::PAYEE_DOCUMENT_WRITE);
PaymentRequestEndpoint::run(static function (): void {
    $vehicleId = PaymentRequestInput::id($_POST['vehicleId'] ?? null, 'vehicleId');
    $kind = PayeeDocumentStore::kind($_POST['kind'] ?? null);
    $bytes = PaymentRequestEndpoint::uploadedBytes();
    $store = PaymentRequestEndpoint::payeeDocuments();
    $owner = $store->ownerOf($vehicleId);
    $storage = PaymentRequestFileStorage::fromEnv();
    $stored = $storage->write($bytes, PayeeDocumentStore::KINDS[$kind]);
    try {
        $replaced = $store->put($vehicleId, $kind, $owner, $stored);
    } catch (Throwable $exception) {
        $storage->deleteAll([$stored['name']]);
        throw $exception;
    }
    if ($replaced !== null) {
        $storage->deleteAll([$replaced]);
    }
    sendResponse(201, 'success', 'Document saved.', ['saved' => true]);
});
