<?php

declare(strict_types=1);

$bridgePath = __DIR__ . '/../deployment/php74-safeop-bridge/api/index.php';
$rewritePath = __DIR__ . '/../deployment/php74-safeop-bridge/api/.htaccess';
$bridge = file_get_contents($bridgePath);
$rewrite = file_get_contents($rewritePath);

if (!is_string($bridge) || !is_string($rewrite)) {
    throw new RuntimeException('PHP 7.4 bridge draft is incomplete.');
}

$requiredRoutes = [
    '/new-erp/api/driver-support/driver',
    '/new-erp/api/driver-support/vehicle',
    '/new-erp/api/driver-support/vehicles',
];
foreach ($requiredRoutes as $route) {
    if (strpos($bridge, "'" . $route . "'") === false) {
        throw new RuntimeException('The bridge does not preserve a Driver Support route.');
    }
}

if (strpos($bridge, "'/home/kpattgroup/domains/kpattgroup.com/safeop_backend/production_driver_support_api.php'") !== false) {
    throw new RuntimeException('The bridge path construction unexpectedly uses an embedded dynamic path.');
}
if (strpos($bridge, "'/home/kpattgroup/domains/kpattgroup.com/safeop_backend'") === false ||
    strpos($bridge, "'/production_driver_support_api.php'") === false ||
    strpos($bridge, "'/production_api.php'") === false) {
    throw new RuntimeException('The bridge does not target both fixed private entrypoints.');
}
if (strpos($bridge, 'require $entrypoint;') === false ||
    strpos($bridge, 'require $requestPath') !== false ||
    strpos($rewrite, 'RewriteRule ^ index.php [QSA,L]') === false) {
    throw new RuntimeException('The bridge routing or rewrite safety contract changed.');
}

fwrite(STDOUT, "PHP 7.4 production bridge contract tests passed.\n");
