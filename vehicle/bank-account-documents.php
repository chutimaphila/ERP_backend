<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/vehicle/bank-account/documents?vehicleId=: ID card copies and bank book pages, newest first.
PaymentRequestEndpoint::begin('GET', true, Permission::PAYEE_DOCUMENT_READ);
PaymentRequestEndpoint::run(static function (): void {
    $vehicleId = PaymentRequestInput::id($_GET['vehicleId'] ?? null, 'vehicleId');
    sendResponse(200, 'success', 'Documents retrieved.', ['documents' => PaymentRequestEndpoint::payeeDocuments()->documents($vehicleId)]);
});
