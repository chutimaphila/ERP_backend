<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/account-access/previews: every department and position in use with its permissions, for Role Preview.
PaymentRequestEndpoint::begin('GET', true, Permission::OP_ACCESS_MANAGE);
PaymentRequestEndpoint::run(static function (): void {
    // as in Production, also on the local site: config/authorization.php gives AdminIT more where APP_ENV=local
    $environment = $_ENV['APP_ENV'] ?? null;
    $_ENV['APP_ENV'] = 'production';
    $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
    $_ENV['APP_ENV'] = $environment;
    sendResponse(200, 'success', 'Previews retrieved.', ['previews' => PaymentRequestEndpoint::accounts()->previews($policy)]);
});
