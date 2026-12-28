<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/account-access/transfer { fromUserId, toUserId }: hands every unpaid request to another person; { transferred }.
$actor = PaymentRequestEndpoint::begin('POST', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $count = PaymentRequestEndpoint::store()->transferRequests(PaymentRequestEndpoint::body(16384), $actor);
    sendResponse(200, 'success', 'Requests transferred.', ['transferred' => $count]);
});
