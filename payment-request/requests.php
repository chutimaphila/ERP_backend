<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/payment-requests: { viewer, requests } the signed-in user may see.
$actor = PaymentRequestEndpoint::begin('GET');
PaymentRequestEndpoint::run(static function () use ($actor): void {
    $store = PaymentRequestEndpoint::store();
    sendResponse(200, 'success', 'Requests retrieved.', [
        'viewer' => ['name' => $actor['name'], 'position' => $actor['posit'], 'department' => $actor['role'], 'duties' => $actor['duties'], 'canReport' => $store->canReport($actor), 'approves' => $store->isApprover($actor)],
        'requests' => $store->listRequests($actor),
    ]);
});
