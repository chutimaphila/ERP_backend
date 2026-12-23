<?php

declare(strict_types=1);

// GPS Admin server-to-server API (docs/gps-admin-vehicle-api.md). Loads .env via erp_database -> bootstrap.
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/GpsVehicleApi.php';

GpsVehicleApi::dispatch('vehicle', static function (bool $write): GpsVehicleRepository {
    return new GpsVehicleRepository(Database::connect('kpattgroup_admin'), $write ? Database::connectVehicleWrite() : null);
});
