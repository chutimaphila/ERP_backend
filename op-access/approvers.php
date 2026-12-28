<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/account-access/approvers: who approves the payment requests of each department, and who may be chosen.
$actor = PaymentRequestEndpoint::begin('GET', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    sendResponse(200, 'success', 'Approvers retrieved.', PaymentRequestEndpoint::store()->approverAccess(PaymentRequestEndpoint::roles(), $actor));
});
