<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/account-access/users: the Account department's people with their duties and unpaid requests.
PaymentRequestEndpoint::begin('GET', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function (): void {
    sendResponse(200, 'success', 'Account access retrieved.', ['users' => PaymentRequestEndpoint::store()->accountAccess()]);
});
