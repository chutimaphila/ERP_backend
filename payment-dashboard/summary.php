<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/PaymentRequestEndpoint.php';

// GET /api/payment-dashboard?year=2026: spending of that year and the one before, budgets, and what waits for approval.
PaymentRequestEndpoint::beginDashboard();
PaymentRequestEndpoint::run(static function (): void {
    $year = PaymentDashboardStore::year($_GET['year'] ?? null);
    sendResponse(200, 'success', 'Dashboard retrieved.', PaymentRequestEndpoint::dashboard()->summary($year));
});
