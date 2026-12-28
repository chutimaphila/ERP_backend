<?php

declare(strict_types=1);

// POST /api/fuel/bill { id, billNo, cardId, station, odometer }: confirms a fill, correcting what is wrong (docs/fuel-api.md).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/fuel_common.php';
fuelSaveBill(requireTripPermission(Permission::FUEL_WRITE));
