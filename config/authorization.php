<?php

declare(strict_types=1);

// Exact role names confirmed for each backend capability.
return [
    'AdminIT' => [Permission::DRIVER_READ, Permission::VEHICLE_READ],
    'Safety' => [Permission::DRIVER_READ],
    'Admin' => [Permission::DRIVER_READ, Permission::VEHICLE_READ],
    'Maintenance' => [Permission::VEHICLE_READ],
];
