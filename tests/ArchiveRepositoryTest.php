<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/ArchiveRepository.php';

// Employee restore is covered in DriverWriteRepositoryTest (shares its fixture tables). This file covers vehicles.
function assertArchive(bool $passed, string $message): void
{
    if (!$passed) throw new RuntimeException('Synthetic archive assertion failed: ' . $message);
}

try {
    (new ArchiveRepository(new PDO('sqlite::memory:')))->restoreVehicle(0, '2026-12-22 10:00:00');
    throw new RuntimeException('Vehicle ID 0 accepted.');
} catch (InvalidArgumentException $expected) {
} catch (PDOException $noSqlite) {}

$port = getenv('NEWERP_SYNTHETIC_MARIADB_PORT');
if (!$port) {
    echo "Archive input checks passed. Set NEWERP_SYNTHETIC_MARIADB_PORT for vehicle restore fixtures.\n";
    exit;
}
if (!ctype_digit($port) || (int) $port < 10000 || (int) $port > 65535) throw new RuntimeException('Invalid fixture port.');
$db = new PDO("mysql:host=127.0.0.1;port={$port};dbname=kpattgroup_admin;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false
]);
$columns = [];
foreach (VehicleDeleteRepository::vehicleColumns() as $name) {
    if ($name === 'ID') $columns[] = 'ID INT PRIMARY KEY';
    elseif (in_array($name, ['UDATE', 'CDATE'], true)) $columns[] = $name . ' DATETIME NULL';
    elseif (substr($name, -5) === '_DATE') $columns[] = $name . ' DATE NULL';
    else $columns[] = $name . ' VARCHAR(100) NULL';
}
$db->exec('CREATE TEMPORARY TABLE kpattgroup_admin.vehicles_data (' . implode(', ', $columns) . ') ENGINE=InnoDB');
$db->exec('CREATE TEMPORARY TABLE kpattgroup_admin.vehicles_data_bk (' . implode(', ', $columns) . ', DDATE DATETIME NULL) ENGINE=InnoDB');
$db->exec("INSERT INTO vehicles_data_bk (ID, VH_CODE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, VH_REGIS_DATE, DRIVER_NAME, UDATE, DDATE)
    VALUES (7, 'V07', '70-0007', 'Test', '2020-01-01', 'Synthetic Driver', '2026-01-01 00:00:00', '2026-12-21 09:00:00'),
           (8, 'V08', '70-0008', 'Test', '2020-01-01', NULL, NULL, '2026-12-21 09:00:00')");
$db->exec("INSERT INTO vehicles_data (ID, VH_CODE, VH_REGIS_PLATE, VH_REGIS_PROVINCE) VALUES (99, 'V99', '70-0008', 'Test')");
$archive = new ArchiveRepository($db);

// Same DDATE: newest ID first.
assertArchive(array_column($archive->vehicles(), 'VH_CODE') === ['V08', 'V07'], 'list order');
$archive->restoreVehicle(7, '2026-12-22 10:00:00');
assertArchive($db->query("SELECT CONCAT(VH_CODE, '|', DRIVER_NAME, '|', UDATE) FROM vehicles_data WHERE ID = 7")->fetchColumn()
    === 'V07|Synthetic Driver|2026-12-22 10:00:00', 'restored row keeps its values, UDATE set');
assertArchive((int) $db->query('SELECT COUNT(*) FROM vehicles_data_bk WHERE ID = 7')->fetchColumn() === 0, 'archive row removed');
try {
    $archive->restoreVehicle(7, '2026-12-22 10:00:00');
    throw new RuntimeException('Restored twice.');
} catch (OutOfBoundsException $expected) {}
try {
    $archive->restoreVehicle(8, '2026-12-22 10:00:00');
    throw new RuntimeException('Restore over an active plate accepted.');
} catch (DomainException $expected) {}
assertArchive((int) $db->query('SELECT COUNT(*) FROM vehicles_data_bk WHERE ID = 8')->fetchColumn() === 1, 'conflict rolled back');
// Deleting the restored vehicle again archives it under the same ID without a key collision.
assertArchive((new VehicleDeleteRepository($db))->delete(7), 'second delete');
assertArchive((int) $db->query('SELECT COUNT(*) FROM vehicles_data_bk WHERE ID = 7')->fetchColumn() === 1, 're-archived');
echo "Vehicle archive list, restore, conflict and re-delete checks passed.\n";
