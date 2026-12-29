<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/account-access/approver { department, standInUserId, directorUserId } (null = nobody chosen, standInUserId 0 = skip the head step): Managing Director only.
$actor = PaymentRequestEndpoint::begin('POST', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    PaymentRequestEndpoint::store()->saveApprover(PaymentRequestEndpoint::body(16384), PaymentRequestEndpoint::roles(), $actor);
    sendResponse(200, 'success', 'Approver saved.', ['saved' => true]);
});
