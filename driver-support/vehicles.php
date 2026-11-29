<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverSupportEndpoint.php';

DriverSupportEndpoint::dispatch('vehicles', static function (): DriverSupportRepository {
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/DriverSupportRepository.php';

    return new DriverSupportRepository(Database::connect('kpattgroup_admin'));
});
