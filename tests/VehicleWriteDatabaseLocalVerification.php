<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_database.php';

$configuration = VehicleWriteDatabaseConfig::fromEnvironment();
if (
    ($_ENV['APP_ENV'] ?? '') !== 'local' ||
    $configuration->host() !== '127.0.0.1' ||
    $configuration->port() !== 3307 ||
    $configuration->database() !== 'kpattgroup_admin' ||
    $configuration->username() !== 'kpattgroup_vehicle'
) {
    throw new RuntimeException('Vehicle Write verification stopped: target is not the approved Local database.');
}

$write = Database::connectVehicleWrite();
$identity = $write->query('SELECT DATABASE() AS database_name, @@port AS port, CURRENT_USER() AS account')->fetch(PDO::FETCH_ASSOC);
if (
    ($identity['database_name'] ?? null) !== 'kpattgroup_admin' ||
    (int) ($identity['port'] ?? 0) !== 3307 ||
    !is_string($identity['account'] ?? null) ||
    strpos($identity['account'], 'kpattgroup_vehicle@') !== 0
) {
    throw new RuntimeException('Vehicle Write verification failed: connected identity does not match the approved Local target.');
}

foreach (['vehicles_data', 'vehicles_data_bk'] as $table) {
    $write->query('SELECT 1 FROM `' . $table . '` LIMIT 0');
}

$grants = $write->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
$normalizedGrants = [];
foreach ($grants as $grant) {
    if (preg_match('/\AGRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+/i', $grant, $matches) === 1) {
        $privileges = array_map('strtoupper', array_map('trim', explode(',', $matches[1])));
        sort($privileges);
        $scope = str_replace('`', '', $matches[2]);
        if ($scope === '*.*' && $privileges === ['USAGE']) {
            continue;
        }
        $normalizedGrants[$scope] = $privileges;
    } else {
        throw new RuntimeException('Vehicle Write verification failed: an unsupported grant type was found.');
    }
}
$expectedGrants = [
    'kpattgroup_admin.vehicles_data' => ['DELETE', 'INSERT', 'SELECT', 'UPDATE'],
    'kpattgroup_admin.vehicles_data_bk' => ['INSERT', 'SELECT'],
];
ksort($normalizedGrants);
ksort($expectedGrants);
if ($normalizedGrants !== $expectedGrants) {
    throw new RuntimeException('Vehicle Write verification failed: grants differ from the approved table-level allowlist.');
}

$userRead = Database::connect('kpattgroup_user');
$userRead->query('SELECT 1 FROM users LIMIT 0');
$unrelatedTableDenied = false;
try {
    $write->query('SELECT 1 FROM kpattgroup_user.users LIMIT 0');
} catch (PDOException $exception) {
    $unrelatedTableDenied = true;
}
if (!$unrelatedTableDenied) {
    throw new RuntimeException('Vehicle Write verification failed: unrelated table access was allowed.');
}

echo json_encode([
    'status' => 'passed',
    'database' => $identity['database_name'],
    'configured_host' => $configuration->host(),
    'port' => (int) $identity['port'],
    'account_authenticated' => true,
    'vehicle_tables_selectable' => ['vehicles_data', 'vehicles_data_bk'],
    'unrelated_table_access' => 'denied',
    'ddl_privileges' => 'none_by_exact_grant_allowlist',
    'writes_performed' => false,
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
