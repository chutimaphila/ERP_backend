<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/vehicle/bank-account/save { vehicleId, bankName, accountName, accountNumber, branchCode? }: adds or changes the payee account.
$actor = PaymentRequestEndpoint::begin('POST', true, Permission::PAYEE_WRITE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    PaymentRequestEndpoint::bankAccounts()->save(PaymentRequestEndpoint::body(16384), $actor);
    sendResponse(200, 'success', 'Payee saved.', ['saved' => true]);
});
