<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverSupportEndpoint.php';

DriverSupportEndpoint::dispatch('driver', static function (): DriverSupportRepository {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/DriverSupportRepository.php';

    $driverConnection = Database::connect('kpattgroup_admin');
    $customerConnection = Database::connect('kpattgroup_mk');

    return new DriverSupportRepository($driverConnection, $customerConnection);
});
