<?php

declare(strict_types=1);

require_once __DIR__ . '/DriverWriteRepository.php';
require_once __DIR__ . '/VehicleDeleteRepository.php';

/**
 * Resigned employees (employee_mt_resign) and deleted vehicles (vehicles_data_bk): list and restore.
 * Restore moves the archived row back unchanged (RESIGN cleared, UDATE set) and removes it from the
 * archive, so a later resign or delete can archive it again under the same ID.
 */
final class ArchiveRepository
{
    // shortcut: newest rows only, the page filters in the browser; add paging if the archives outgrow this.
    public const LIST_LIMIT = 5000;
    private const EMPLOYEE_LIST = ['CODE', 'EMPLOYEE_CODE', 'EMPLOYEE_TYPE', 'TITLE_NAME', 'FNAME', 'LNAME',
        'DEPT', 'POSIT', 'M_CUSTOMER', 'REGISTOR', 'RESIGN', 'DDATE'];
    private const VEHICLE_LIST = ['ID', 'VH_CODE', 'VH_TYPE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE',
        'DRIVER_CODE', 'DRIVER_NAME', 'M_CUSTOMER', 'DDATE'];

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function employees(bool $withReason): array
    {
        $columns = array_merge(self::EMPLOYEE_LIST, $withReason ? ['REASON'] : []);
        return $this->db->query('SELECT ' . implode(', ', $columns) . ' FROM employee_mt_resign'
            . ' ORDER BY DDATE IS NULL, DDATE DESC, RESIGN DESC LIMIT ' . self::LIST_LIMIT)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function vehicles(): array
    {
        return $this->db->query('SELECT ' . implode(', ', self::VEHICLE_LIST) . ' FROM kpattgroup_admin.vehicles_data_bk'
            . ' ORDER BY DDATE IS NULL, DDATE DESC, ID DESC LIMIT ' . self::LIST_LIMIT)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return string the restored CODE */
    public function restoreEmployee(string $code, string $now): string
    {
        return $this->inTransaction(function () use ($code, $now): string {
            $lookup = $this->db->prepare('SELECT ID, CODE, EMPLOYEE_CODE, RFID FROM employee_mt_resign WHERE TRIM(CODE) = ? FOR UPDATE');
            $lookup->execute([trim($code)]);
            $row = self::single($lookup->fetchAll(PDO::FETCH_ASSOC));
            // Old KPN codes may have been issued again (DriverWriteRepository::KPN_CODE_KEPT_FROM).
            $taken = $this->db->prepare('SELECT 1 FROM employee_mt WHERE ID = ? OR TRIM(CODE) = ? OR EMPLOYEE_CODE = ? LIMIT 1');
            $taken->execute([$row['ID'], trim($code), (string) $row['EMPLOYEE_CODE']]);
            if ($taken->fetchColumn() !== false) throw new DomainException('Employee is already active or the code is in use.');
            if ($row['RFID'] !== null && trim((string) $row['RFID']) !== '') {
                $card = $this->db->prepare('SELECT 1 FROM employee_mt WHERE RFID = ? AND RESIGN IS NULL LIMIT 1');
                $card->execute([$row['RFID']]);
                if ($card->fetchColumn() !== false) throw new DomainException('RFID is assigned to another employee.');
            }
            $source = $this->db->query('SHOW COLUMNS FROM employee_mt')->fetchAll(PDO::FETCH_COLUMN);
            $archive = $this->db->query('SHOW COLUMNS FROM employee_mt_resign')->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff($source, $archive) || !in_array('RESIGN', $source, true) || !in_array('UDATE', $source, true)) {
                throw new DomainException('Incompatible archive schema.');
            }
            $select = [];
            foreach ($source as $name) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) throw new DomainException('Invalid archive schema.');
                $select[] = $name === 'RESIGN' ? 'NULL' : ($name === 'UDATE' ? '?' : '`' . $name . '`');
            }
            $this->moveBack('employee_mt', 'employee_mt_resign', $source, $select, [$now, $row['ID'], $row['CODE']], 'ID = ? AND CODE = ?');
            return trim($row['CODE']);
        });
    }

    public function restoreVehicle(int $id, string $now): void
    {
        if ($id < 1) throw new InvalidArgumentException('Vehicle ID must be positive.');
        $this->inTransaction(function () use ($id, $now): void {
            $lookup = $this->db->prepare('SELECT ID, VH_REGIS_PLATE, VH_REGIS_PROVINCE FROM kpattgroup_admin.vehicles_data_bk WHERE ID = ? FOR UPDATE');
            $lookup->execute([$id]);
            $row = self::single($lookup->fetchAll(PDO::FETCH_ASSOC));
            $taken = $this->db->prepare('SELECT 1 FROM kpattgroup_admin.vehicles_data WHERE ID = ?
                OR (TRIM(VH_REGIS_PLATE) = TRIM(?) AND TRIM(VH_REGIS_PROVINCE) = TRIM(?)) LIMIT 1');
            $taken->execute([$id, (string) $row['VH_REGIS_PLATE'], (string) $row['VH_REGIS_PROVINCE']]);
            if ($taken->fetchColumn() !== false) throw new DomainException('Vehicle ID or plate is already active.');
            $columns = VehicleDeleteRepository::vehicleColumns();
            $select = array_map(static function ($name) { return $name === 'UDATE' ? '?' : $name; }, $columns);
            $this->moveBack('kpattgroup_admin.vehicles_data', 'kpattgroup_admin.vehicles_data_bk', $columns, $select, [$now, $id], 'ID = ?');
        });
    }

    /** Copy exactly one archived row back and delete it from the archive; both counts are checked. */
    private function moveBack(string $active, string $archive, array $columns, array $select, array $params, string $where): void
    {
        $copy = $this->db->prepare('INSERT INTO ' . $active . ' (' . implode(', ', array_map(static function ($name) {
            return '`' . $name . '`';
        }, $columns)) . ') SELECT ' . implode(', ', $select) . ' FROM ' . $archive . ' WHERE ' . $where);
        $copy->execute($params);
        if ($copy->rowCount() !== 1) throw new DomainException('Restore copy failed.');
        $remove = $this->db->prepare('DELETE FROM ' . $archive . ' WHERE ' . $where);
        $remove->execute(array_slice($params, 1));
        if ($remove->rowCount() !== 1) throw new DomainException('Archive row changed.');
    }

    private static function single(array $rows): array
    {
        if (!$rows) throw new OutOfBoundsException('Archived record not found.');
        if (count($rows) > 1) throw new DomainException('Ambiguous archived record.');
        return $rows[0];
    }

    private function inTransaction(callable $work)
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }
}
