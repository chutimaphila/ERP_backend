<?php

declare(strict_types=1);

// POST /api/fuel/rebill { id, billNo, cardId }: "ปลดล็อก", changes a bill already in. Managing Director / Admin only.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/fuel_common.php';
fuelSaveBill(requireTripPermission(Permission::FUEL_UNLOCK), true);
