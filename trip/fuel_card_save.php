<?php

declare(strict_types=1);

// POST /api/fuel/card { id|null, name, number, issuedOn, expiresOn, amount, note|null }: registers or changes a fuel card.
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/fuel_common.php';
requireTripPermission(Permission::FUEL_WRITE);

try {
    $card = FuelManagement::cardRequest(fuelPostBody());
} catch (InvalidArgumentException $exception) {
    fuelInvalid($exception);
}
$client = requireKpnDriverService();
try {
    $answer = $client->request('POST', '/fuel/cards', [], $card);
    $refusal = $answer['status'] === 200 ? null : FuelManagement::refusal($answer);
} catch (Throwable $exception) {
    fuelUnavailable();
}
if ($refusal !== null) {
    sendResponse($refusal[0], 'error', 'The card cannot be saved.', ['code' => $refusal[1]]);
}
sendResponse(200, 'success', 'Fuel card saved.', []);
