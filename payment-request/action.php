<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/payment-request/action { id, action: submit|head_approve|review|return|approve|assign|complete, note?, accountantId?, paidAmount?, pvNo? }: the updated request.
$actor = PaymentRequestEndpoint::begin('POST');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $input = PaymentRequestInput::action(PaymentRequestEndpoint::body());
    $store = PaymentRequestEndpoint::store();
    $store->act($input, $actor);
    sendResponse(200, 'success', 'Request updated.', $store->request($input['id'], $actor));
});
