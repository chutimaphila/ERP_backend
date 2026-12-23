<?php

declare(strict_types=1);

/** Thrown with the HTTP status the GPS Admin API should answer. */
final class GpsVehicleException extends RuntimeException
{
    private int $status;

    public function __construct(int $status, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
    }

    public function status(): int
    {
        return $this->status;
    }
}

/**
 * Vehicle rows for the GPS Admin system (docs/gps-admin-vehicle-api.md):
 * vehicles_data plus the driver's TEL from employee_mt (DRIVER_CODE = EMPLOYEE_CODE).
 */
final class GpsVehicleRepository
{
    // Only one active employee row may own the code; otherwise TEL is null and cannot be edited.
    private const TEL_SQL = '(SELECT MAX(e.TEL) FROM kpattgroup_admin.employee_mt e
        WHERE TRIM(e.EMPLOYEE_CODE) = TRIM(v.DRIVER_CODE) AND TRIM(v.DRIVER_CODE) <> \'\' AND e.RESIGN IS NULL
        HAVING COUNT(*) = 1)';
    private const SELECT_SQL = 'SELECT v.ID, v.VH_CODE, v.VH_REGIS_PLATE, v.VH_REGIS_PROVINCE, v.DRIVER_CODE, v.DRIVER_NAME, '
        . self::TEL_SQL . ' AS TEL FROM kpattgroup_admin.vehicles_data v';

    private PDO $read;
    private ?PDO $write;

    public function __construct(PDO $read, ?PDO $write = null)
    {
        $this->read = $read;
        $this->write = $write;
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function page(int $page, int $perPage): array
    {
        $statement = $this->read->prepare(self::SELECT_SQL . ' ORDER BY v.ID LIMIT :limit OFFSET :offset');
        $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $statement->execute();
        $items = array_map([self::class, 'row'], $statement->fetchAll(PDO::FETCH_ASSOC));
        $total = (int) $this->read->query('SELECT COUNT(*) FROM kpattgroup_admin.vehicles_data')->fetchColumn();
        return ['items' => $items, 'total' => $total];
    }

    public function find(int $id, ?PDO $connection = null): ?array
    {
        $statement = ($connection ?? $this->read)->prepare(self::SELECT_SQL . ' WHERE v.ID = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::row($row);
    }

    /**
     * Apply already-validated fields (see GpsVehicleApi::validateUpdate) in one transaction.
     * Returns the updated row, or null when the vehicle ID does not exist.
     */
    public function update(int $id, array $fields, string $now): ?array
    {
        if ($this->write === null) {
            throw new LogicException('Write connection is required.');
        }
        $db = $this->write;
        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT ID, VH_REGIS_PLATE, VH_REGIS_PROVINCE, DRIVER_CODE
                FROM kpattgroup_admin.vehicles_data WHERE ID = ? FOR UPDATE');
            $lock->execute([$id]);
            $current = $lock->fetch(PDO::FETCH_ASSOC);
            if ($current === false) {
                $db->rollBack();
                return null;
            }

            $tel = $fields['TEL'] ?? null;
            unset($fields['TEL']);

            if (array_key_exists('VH_REGIS_PLATE', $fields) || array_key_exists('VH_REGIS_PROVINCE', $fields)) {
                // Plate + province identify a vehicle; checked here as well as by the database index.
                $taken = $db->prepare('SELECT ID FROM kpattgroup_admin.vehicles_data WHERE ID <> ?
                    AND TRIM(VH_REGIS_PLATE) = TRIM(?) AND TRIM(VH_REGIS_PROVINCE) = TRIM(?) LIMIT 1');
                $taken->execute([
                    $id,
                    $fields['VH_REGIS_PLATE'] ?? (string) $current['VH_REGIS_PLATE'],
                    $fields['VH_REGIS_PROVINCE'] ?? (string) $current['VH_REGIS_PROVINCE'],
                ]);
                if ($taken->fetchColumn() !== false) {
                    throw new GpsVehicleException(409, 'Another vehicle already has this plate and province.');
                }
            }

            if ($fields !== []) {
                // Column names come only from GpsVehicleApi::EDITABLE.
                $assignments = array_map(static function (string $name): string {
                    return $name . ' = ?';
                }, array_keys($fields));
                $db->prepare('UPDATE kpattgroup_admin.vehicles_data SET ' . implode(', ', $assignments) . ', UDATE = ? WHERE ID = ?')
                    ->execute(array_merge(array_values($fields), [$now, $id]));
            }

            if ($tel !== null) {
                $code = trim((string) $current['DRIVER_CODE']);
                $employees = $db->prepare('SELECT ID FROM kpattgroup_admin.employee_mt
                    WHERE TRIM(EMPLOYEE_CODE) = ? AND RESIGN IS NULL FOR UPDATE');
                $employees->execute([$code]);
                $ids = $employees->fetchAll(PDO::FETCH_COLUMN);
                if ($code === '' || count($ids) !== 1) {
                    throw new GpsVehicleException(422, 'TEL cannot be updated: the vehicle has no single active driver for DRIVER_CODE.');
                }
                $db->prepare('UPDATE kpattgroup_admin.employee_mt SET TEL = ?, UDATE = ? WHERE ID = ?')
                    ->execute([$tel, $now, $ids[0]]);
            }

            $row = $this->find($id, $db);
            $db->commit();
            return $row;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    private static function row(array $row): array
    {
        $row['ID'] = (int) $row['ID'];
        return $row;
    }
}
