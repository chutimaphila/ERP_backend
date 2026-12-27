<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// POST /api/payment-dashboard/budgets { year, budgets: [{ department, yearly, monthly }] }
$actor = PaymentRequestEndpoint::begin('POST', true, Permission::PAYMENT_DASHBOARD_USE);
PaymentRequestEndpoint::run(static function () use ($actor): void {
    PaymentRequestEndpoint::dashboard()->saveBudgets(PaymentRequestEndpoint::body(), $actor);
    sendResponse(200, 'success', 'Budgets saved.', ['saved' => true]);
});
