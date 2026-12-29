<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/vehicle/bank-account/document?id=: the document bytes.
PaymentRequestEndpoint::begin('GET', true, Permission::PAYEE_DOCUMENT_READ);
PaymentRequestEndpoint::run(static function (): void {
    PaymentRequestEndpoint::sendFile(PaymentRequestEndpoint::payeeDocuments()->file(PaymentRequestInput::id($_GET['id'] ?? null)));
});
