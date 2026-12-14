<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleFileRequest.php';

function vehicleFileRequestAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

vehicleFileRequestAssert(
    VehicleFileRequest::fromQuery(['id' => '25', 'type' => 'registration'], 'id=25&type=registration') === ['id' => 25, 'type' => 'registration'],
    'Valid vehicle registration request was not parsed.'
);
vehicleFileRequestAssert(
    VehicleFileRequest::fromQuery(['type' => 'tax', 'id' => '25'], 'type=tax&id=25') === ['id' => 25, 'type' => 'tax'],
    'Valid reversed query order was rejected.'
);

foreach ([
    [['id' => '0', 'type' => 'tax'], 'id=0&type=tax'],
    [['id' => '-1', 'type' => 'tax'], 'id=-1&type=tax'],
    [['id' => '25', 'type' => 'filename'], 'id=25&type=filename'],
    [['id' => '25', 'type' => 'tax', 'filename' => 'x'], 'id=25&type=tax&filename=x'],
    [['id' => '25', 'type' => 'tax'], 'id=25&type=tax&id=26'],
    [['id' => '../etc/passwd', 'type' => 'tax'], 'id=../etc/passwd&type=tax'],
    [['id' => '25', 'type' => 'tax'], 'id=25&%74ype=tax'],
] as [$query, $rawQuery]) {
    try {
        VehicleFileRequest::fromQuery($query, $rawQuery);
        throw new RuntimeException('Invalid vehicle document request was accepted.');
    } catch (InvalidArgumentException $exception) {
    }
}

echo "Vehicle file request tests passed.\n";
