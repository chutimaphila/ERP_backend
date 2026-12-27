<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

require_once __DIR__ . '/../objects/PaymentRequestFileStorage.php';

// POST /api/payment-request/save { id?, title, expenseType, ..., items, removeFileIds? }: creates a draft or updates; { id }.
$actor = PaymentRequestEndpoint::begin('POST');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $saved = PaymentRequestEndpoint::store()->save(PaymentRequestInput::form(PaymentRequestEndpoint::body()), $actor);
    if ($saved['removedFiles'] !== []) {
        PaymentRequestFileStorage::fromEnv()->deleteAll($saved['removedFiles']);
    }
    sendResponse(200, 'success', 'Request saved.', ['id' => $saved['id']]);
});
