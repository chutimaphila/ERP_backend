<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/vehicle/bank-account/history?vehicleId=: who changed what, newest first.
PaymentRequestEndpoint::begin('GET', true, Permission::PAYEE_READ);
PaymentRequestEndpoint::run(static function (): void {
    $vehicleId = PaymentRequestInput::id($_GET['vehicleId'] ?? null, 'vehicleId');
    sendResponse(200, 'success', 'History retrieved.', ['history' => PaymentRequestEndpoint::bankAccounts()->history($vehicleId)]);
});
