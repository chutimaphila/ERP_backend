<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/account-access/user { userId, duties: [review|pay|spending] }: replaces the user's duties; 409 while they hold unpaid requests.
$actor = PaymentRequestEndpoint::begin('POST', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    PaymentRequestEndpoint::store()->saveDuties(PaymentRequestEndpoint::body(16384), $actor);
    sendResponse(200, 'success', 'Duties saved.', ['saved' => true]);
});
