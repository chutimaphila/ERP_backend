<?php

declare(strict_types=1);

// GET /api/fuel/cards: the company fuel cards with what each paid this month (docs/fuel-api.md). No PIN: never stored.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/fuel_common.php';
requireTripPermission(Permission::FUEL_READ);

$client = requireKpnDriverService();
try {
    $answer = $client->request('GET', '/fuel/cards');
    if ($answer['status'] !== 200) {
        throw new UnexpectedValueException('Unexpected card answer.');
    }
    $cards = FuelManagement::cards($answer['data']);
} catch (Throwable $exception) {
    fuelUnavailable();
}
sendResponse(200, 'success', 'Fuel cards retrieved successfully.', ['cards' => $cards]);
