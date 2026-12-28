<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/vehicle/bank-accounts: every vehicle with its payee account (docs/vehicle-bank-account-api.md).
PaymentRequestEndpoint::begin('GET', true, Permission::PAYEE_READ);
PaymentRequestEndpoint::run(static function (): void {
    sendResponse(200, 'success', 'Payees retrieved.', ['vehicles' => PaymentRequestEndpoint::bankAccounts()->vehicles()]);
});
