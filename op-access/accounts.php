<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/account-access/accounts: every portal account with its department and position, and the deleted ones that can come back.
$actor = PaymentRequestEndpoint::begin('GET', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    sendResponse(200, 'success', 'Accounts retrieved.', PaymentRequestEndpoint::accounts()->overview($actor));
});
