<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/VehicleDeleteRepository.php';
require_once __DIR__ . '/../objects/VehicleDeleteValidator.php';

function vehicleDeleteAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class VehicleDeleteFixtureStatement extends PDOStatement
{
    private VehicleDeleteFixturePdo $connection;
    private string $sql;
    private array $bindings = [];
    private array $rows = [];
    private int $affectedRows = 0;

    public function __construct(VehicleDeleteFixturePdo $connection, string $sql)
    {
        $this->connection = $connection;
        $this->sql = $sql;
    }

    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->bindings[$param] = $value;
        return true;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->connection->queries[] = ['sql' => $this->sql, 'bindings' => $this->bindings];
        if (strpos($this->sql, 'SELECT ') === 0 && strpos($this->sql, 'FROM kpattgroup_admin.vehicles_data WHERE ID') !== false) {
            $id = (int) ($this->bindings[':vehicle_id'] ?? 0);
            $this->rows = isset($this->connection->sourceRows[$id]) ? [$this->connection->sourceRows[$id]] : [];
            return true;
        }
        if (strpos($this->sql, 'INSERT INTO kpattgroup_admin.vehicles_data_bk (') === 0) {
            if ($this->connection->failArchive || $this->connection->duplicateArchive) {
                throw new PDOException('Synthetic archive constraint failure.', 23000);
            }
            preg_match('/INSERT INTO kpattgroup_admin\.vehicles_data_bk \((.*?)\) VALUES/s', $this->sql, $matches);
            $columns = array_map('trim', explode(',', $matches[1] ?? ''));
            foreach ($columns as $index => $column) {
                $this->connection->lastArchiveRow[$column] = $this->bindings[':archive_field_' . $index] ?? null;
            }
            $this->connection->archiveRows[] = $this->connection->lastArchiveRow;
            $this->affectedRows = 1;
            return true;
        }
        if (strpos($this->sql, 'DELETE FROM kpattgroup_admin.vehicles_data WHERE ID = :vehicle_id') === 0) {
            if ($this->connection->failDelete) {
                throw new PDOException('Synthetic source delete failure.');
            }
            $id = (int) ($this->bindings[':vehicle_id'] ?? 0);
            if (isset($this->connection->sourceRows[$id])) {
                unset($this->connection->sourceRows[$id]);
                $this->affectedRows = 1;
            }
            return true;
        }
        throw new RuntimeException('Unexpected synthetic Vehicle Delete SQL.');
    }

    #[\ReturnTypeWillChange]
    public function fetch($mode = PDO::FETCH_DEFAULT, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0)
    {
        return $this->rows[0] ?? false;
    }

    #[\ReturnTypeWillChange]
    public function rowCount()
    {
        return $this->affectedRows;
    }
}

final class VehicleDeleteFixturePdo extends PDO
{
    public array $sourceRows = [];
    public array $archiveRows = [];
    public array $queries = [];
    public array $lastArchiveRow = [];
    public bool $failArchive = false;
    public bool $failDelete = false;
    public bool $duplicateArchive = false;
    private bool $transaction = false;
    private array $sourceSnapshot = [];
    private array $archiveSnapshot = [];
    public bool $committed = false;
    public bool $rolledBack = false;

    public function __construct(array $sourceRows = [], array $archiveRows = [])
    {
        $this->sourceRows = $sourceRows;
        $this->archiveRows = $archiveRows;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        return new VehicleDeleteFixtureStatement($this, $query);
    }

    public function beginTransaction(): bool
    {
        $this->sourceSnapshot = $this->sourceRows;
        $this->archiveSnapshot = $this->archiveRows;
        $this->transaction = true;
        return true;
    }

    public function inTransaction(): bool { return $this->transaction; }
    public function commit(): bool { $this->transaction = false; $this->committed = true; return true; }
    public function rollBack(): bool
    {
        $this->sourceRows = $this->sourceSnapshot;
        $this->archiveRows = $this->archiveSnapshot;
        $this->transaction = false;
        $this->rolledBack = true;
        return true;
    }
}

function vehicleDeleteFixtureRow(int $id, ?string $registrationDate = '2026-12-01'): array
{
    $row = array_fill_keys(VehicleDeleteRepository::vehicleColumns(), null);
    $row['ID'] = $id;
    $row['VH_CODE'] = 'SYN-' . $id;
    $row['VH_TYPE'] = 'SYNTHETIC';
    $row['VH_REGIS_PLATE'] = 'SYN-PLATE-' . $id;
    $row['VH_REGIS_PROVINCE'] = 'Synthetic Province';
    $row['VH_REGIS_DATE'] = $registrationDate;
    $row['VH_REGIS_FILENAME'] = 'synthetic-registration-reference.pdf';
    $row['VH_GPS'] = 'SYNTHETIC-GPS';
    $row['VH_CHECKUP_DATE'] = null;
    $row['VH_CHECKUP_FILENAME'] = null;
    $row['VH_MIDYEAR_CHECKUP_DATE'] = null;
    $row['INRC_FILENAME'] = 'synthetic-insurance-reference.pdf';
    $row['ACT_FILENAME'] = null;
    $row['TAX_FILENAME'] = 'synthetic-tax-reference.pdf';
    $row['UDATE'] = '2026-12-10 08:00:00';
    $row['CDATE'] = '2026-01-02 07:00:00';
    return $row;
}

$decoded = VehicleDeleteValidator::fromJson('{"id":123}');
vehicleDeleteAssert($decoded === 123, 'Positive integer ID was not parsed.');
foreach (['{', '[]', '{}', '{"id":0}', '{"id":-1}', '{"id":"1x"}', '{"id":2,"role":"Admin"}'] as $invalid) {
    try { VehicleDeleteValidator::fromJson($invalid); }
    catch (InvalidArgumentException $exception) { continue; }
    throw new RuntimeException('Invalid or extra-field delete request was accepted.');
}

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$roles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
foreach ($roles as $role) {
    vehicleDeleteAssert($policy->allows($role, Permission::VEHICLE_READ), $role . ' lost vehicle.read.');
    vehicleDeleteAssert($policy->allows($role, Permission::VEHICLE_CREATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), $role . ' has incorrect vehicle.create.');
    vehicleDeleteAssert($policy->allows($role, Permission::VEHICLE_UPDATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), $role . ' has incorrect vehicle.update.');
    vehicleDeleteAssert($policy->allows($role, Permission::VEHICLE_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), $role . ' has incorrect vehicle.delete.');
}
vehicleDeleteAssert(!$policy->allows('Admin Preview', Permission::VEHICLE_DELETE), 'Role Preview obtained vehicle.delete.');

$original = vehicleDeleteFixtureRow(42);
$db = new VehicleDeleteFixturePdo([42 => $original]);
$clock = static function (): DateTimeImmutable {
    return new DateTimeImmutable('2026-12-10 12:00:00', new DateTimeZone('UTC'));
};
$repository = new VehicleDeleteRepository($db, $clock);
vehicleDeleteAssert($repository->delete(42), 'Existing synthetic vehicle was not deleted.');
vehicleDeleteAssert($db->committed && !$db->rolledBack, 'Successful archive/delete did not commit.');
vehicleDeleteAssert(!isset($db->sourceRows[42]) && count($db->archiveRows) === 1, 'Success did not delete exactly one source and archive one record.');
$expectedArchive = $original;
$expectedArchive['DDATE'] = '2026-12-10 19:00:00';
vehicleDeleteAssert($db->archiveRows[0] === $expectedArchive, 'Archived fields were not preserved exactly or DDATE timezone is incorrect.');
vehicleDeleteAssert(count(VehicleDeleteRepository::vehicleColumns()) === 38, 'Archive mapping does not contain exactly 38 original columns.');
$sqlText = implode("\n", array_column($db->queries, 'sql'));
vehicleDeleteAssert(strpos($sqlText, 'SELECT *') === false && strpos($sqlText, 'INSERT SELECT *') === false, 'Wildcard SQL was used.');
vehicleDeleteAssert(strpos($db->queries[0]['sql'], 'FOR UPDATE') !== false, 'Source row was not locked.');
vehicleDeleteAssert(strpos($db->queries[1]['sql'], 'DDATE') !== false && strpos($db->queries[1]['sql'], 'INSERT INTO kpattgroup_admin.vehicles_data_bk') === 0, 'Explicit archive insert was not used.');
vehicleDeleteAssert(strpos($db->queries[2]['sql'], 'DELETE FROM kpattgroup_admin.vehicles_data WHERE ID = :vehicle_id') === 0, 'Source delete is not constrained by ID.');
vehicleDeleteAssert(array_keys($db->queries[0]['bindings']) === [':vehicle_id'], 'SELECT did not use a bound ID.');

$notFound = new VehicleDeleteFixturePdo();
vehicleDeleteAssert(!(new VehicleDeleteRepository($notFound))->delete(99), 'Missing vehicle was not reported as absent.');
vehicleDeleteAssert($notFound->rolledBack && $notFound->archiveRows === [], 'Not-found request did not roll back cleanly.');

$nullDate = new VehicleDeleteFixturePdo([43 => vehicleDeleteFixtureRow(43, null)]);
try {
    (new VehicleDeleteRepository($nullDate))->delete(43);
    throw new RuntimeException('NULL registration date was archived.');
} catch (VehicleDeleteArchiveLimitationException $exception) {
    vehicleDeleteAssert(isset($nullDate->sourceRows[43]) && $nullDate->archiveRows === [] && $nullDate->rolledBack, 'NULL registration date did not fail safely.');
}

$archiveFailure = new VehicleDeleteFixturePdo([44 => vehicleDeleteFixtureRow(44)]);
$archiveFailure->failArchive = true;
try { (new VehicleDeleteRepository($archiveFailure))->delete(44); throw new RuntimeException('Archive failure was ignored.'); }
catch (PDOException $exception) { vehicleDeleteAssert(isset($archiveFailure->sourceRows[44]) && $archiveFailure->archiveRows === [] && $archiveFailure->rolledBack, 'Archive failure did not preserve source and roll back.'); }

$duplicateArchive = new VehicleDeleteFixturePdo([45 => vehicleDeleteFixtureRow(45)]);
$duplicateArchive->duplicateArchive = true;
try { (new VehicleDeleteRepository($duplicateArchive))->delete(45); throw new RuntimeException('Duplicate archive was ignored.'); }
catch (PDOException $exception) { vehicleDeleteAssert(isset($duplicateArchive->sourceRows[45]) && $duplicateArchive->archiveRows === [] && $duplicateArchive->rolledBack, 'Duplicate archive did not block source deletion.'); }

$deleteFailure = new VehicleDeleteFixturePdo([46 => vehicleDeleteFixtureRow(46)]);
$deleteFailure->failDelete = true;
try { (new VehicleDeleteRepository($deleteFailure))->delete(46); throw new RuntimeException('Source delete failure was ignored.'); }
catch (PDOException $exception) { vehicleDeleteAssert(isset($deleteFailure->sourceRows[46]) && $deleteFailure->archiveRows === [] && $deleteFailure->rolledBack, 'Source delete failure left a partial archive.'); }

echo "VehicleDeleteRepository tests passed.\n";
