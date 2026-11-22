<?php

declare(strict_types=1);

require_once __DIR__ . '/config/erp_database.php';

$databases = [
    'kpattgroup_admin',
    'kpattgroup_mk',
    'kpattgroup_op',
    'kpattgroup_user',
    'kpattgroup_vehicles',
    'kpattgroup_safety',
];

foreach ($databases as $database) {
    try {
        $pdo = Database::connect($database);

        $stmt = $pdo->query('SELECT DATABASE() AS database_name');

        $result = $stmt->fetch();

        echo "[SUCCESS] {$result['database_name']}\n";
    } catch (Throwable $e) {
        echo "[FAILED] {$database}\n";
        error_log($database . ': ' . $e->getMessage());
    }
}
