<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/erp_database.php';

echo "--- Database Connection Check ---\n";

$databases = [
    'kpattgroup_admin',
    'kpattgroup_mk',
    'kpattgroup_op',
    'kpattgroup_user',
    'kpattgroup_vehicles',
];

foreach ($databases as $database) {
    try {
        $pdo = Database::connect($database);
        $stmt = $pdo->query('SELECT DATABASE() AS database_name');
        $result = $stmt->fetch();

        echo "[SUCCESS] {$result['database_name']}\n";
    } catch (Throwable $exception) {
        echo "[FAILED] {$database} -> connection unavailable; check server logs.\n";
    }
}
