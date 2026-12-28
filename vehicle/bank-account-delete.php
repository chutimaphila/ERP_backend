<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/vehicle/bank-account/delete { vehicleId }: removes the payee account; its history stays.
$actor = PaymentRequestEndpoint::begin('POST', true, Permission::PAYEE_WRITE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $body = PaymentRequestEndpoint::body(16384);
    PaymentRequestEndpoint::bankAccounts()->delete(PaymentRequestInput::id(is_array($body) ? ($body['vehicleId'] ?? null) : null, 'vehicleId'), $actor);
    sendResponse(200, 'success', 'Payee deleted.', ['deleted' => true]);
});
