<?php

declare(strict_types=1);

require_once __DIR__ . '/config/erp_database.php';

echo "--- ENV CHECK ---\n";
echo "DB_HOST:     " . ($_ENV['DB_HOST'] ?? '(ไม่พบค่า)') . "\n";
echo "DB_PORT:     " . ($_ENV['DB_PORT'] ?? '(ไม่พบค่า)') . "\n";
echo "DB_USERNAME: " . ($_ENV['DB_USERNAME'] ?? '(ไม่พบค่า)') . "\n";
echo "DB_PASSWORD: " . (isset($_ENV['DB_PASSWORD']) && $_ENV['DB_PASSWORD'] !== '' ? '(ตั้งค่าแล้ว)' : '(ว่าง)') . "\n\n";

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
    } catch (Throwable $e) {
        $realError = $e->getPrevious() ? $e->getPrevious()->getMessage() : $e->getMessage();
        echo "[FAILED] {$database} -> {$realError}\n";
    }
}
