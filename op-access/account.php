<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/account-access/account { action: update, userId, role, position } | { action: delete, userId } | { action: restore, logId }
$actor = PaymentRequestEndpoint::begin('POST', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    PaymentRequestEndpoint::accounts()->act(PaymentRequestEndpoint::body(16384), $actor);
    sendResponse(200, 'success', 'Account saved.', ['saved' => true]);
});
