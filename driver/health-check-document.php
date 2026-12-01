<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../objects/DriverFileEndpoint.php';

DriverFileEndpoint::dispatch('healthcheck');
