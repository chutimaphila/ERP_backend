<?php

declare(strict_types=1);

// GET /api/fuel/records?state=waiting|done&from=&to=: the fills drivers saved, without / with a bill (docs/fuel-api.md).
require_once __DIR__ . '/../config/core.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(405, 'error', 'Method not allowed.');
}
require_once __DIR__ . '/fuel_common.php';
requireTripPermission(Permission::FUEL_READ);

try {
    $query = FuelManagement::listQuery($_GET);
} catch (InvalidArgumentException $exception) {
    fuelInvalid($exception);
}
$client = requireKpnDriverService();
try {
    $answer = $client->request('GET', '/fuel', $query);
    if ($answer['status'] !== 200) {
        throw new UnexpectedValueException('Unexpected fuel answer.');
    }
    $records = FuelManagement::records($answer['data']);
} catch (Throwable $exception) {
    fuelUnavailable();
}
sendResponse(200, 'success', 'Fuel records retrieved successfully.', ['state' => $query['state'], 'records' => $records]);
