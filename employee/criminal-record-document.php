<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/standalone_auth.php';
if (ErpApiConfig::getAppEnvironment() !== 'local' || !StandaloneAuthConfig::isEnabled()) {
    require_once __DIR__ . '/../config/use_local_profile_session.php';
}
require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../objects/DriverFileEndpoint.php';
// Company employee file: driver file pipeline scoped to non-driver positions.
DriverFileEndpoint::dispatch('criminalrecord', null, null, true);
