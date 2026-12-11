<?php

declare(strict_types=1);

/** Raised when source data cannot be represented without loss in the archive schema. */
final class VehicleDeleteArchiveLimitationException extends RuntimeException {}

/** Atomically archives and deletes one vehicle using the dedicated Vehicle Write PDO. */
final class VehicleDeleteRepository
{
    private const VEHICLE_COLUMNS = [
        'ID', 'VH_CODE', 'VH_TYPE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE',
        'VH_REGIS_DATE', 'VH_REGIS_FILENAME', 'VH_GPS', 'VH_CHECKUP_DATE', 'VH_CHECKUP_FILENAME',
        'VH_MIDYEAR_CHECKUP_DATE', 'INRC_NAME', 'INRC_POLICY_NO', 'INRC_EXP_DATE', 'INRC_FILENAME',
        'ACT_NAME', 'ACT_POLICY_NO', 'ACT_EXP_DATE', 'ACT_FILENAME', 'TAX_NUMBER', 'TAX_PAY_DATE',
        'TAX_EXP_DATE', 'TAX_REF_NO', 'TAX_FILENAME', 'DRIVER_CODE', 'DRIVER_CODE_OLD',
        'DRIVER_NAME', 'OWNER_NAME', 'OWNER_ADDRESS', 'OWNER_DISTRICTS', 'OWNER_AMPHURES',
        'OWNER_PROVINCES', 'OWNER_ZIPCODE', 'OWNER_TEL', 'UDATE', 'CDATE', 'INPUT_BY', 'M_CUSTOMER',
    ];

    private PDO $connection;
    private $clock;

    /** Clock must return a DateTimeInterface; production default uses Asia/Bangkok. */
    public function __construct(PDO $connection, ?callable $clock = null)
    {
        $this->connection = $connection;
        $this->clock = $clock ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'));
        };
    }

    /** Return false only when the source ID does not exist. */
    public function delete(int $id): bool
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Vehicle ID must be positive.');
        }
        if (!$this->connection->beginTransaction()) {
            throw new RuntimeException('Unable to begin vehicle archive transaction.');
        }

        try {
            $columnList = implode(', ', self::VEHICLE_COLUMNS);
            $select = $this->connection->prepare(
                'SELECT ' . $columnList . ' FROM kpattgroup_admin.vehicles_data WHERE ID = :vehicle_id LIMIT 1 FOR UPDATE'
            );
            $select->bindValue(':vehicle_id', $id, PDO::PARAM_INT);
            if (!$select->execute()) {
                throw new RuntimeException('Vehicle lock query failed.');
            }
            $vehicle = $select->fetch(PDO::FETCH_ASSOC);
            if ($vehicle === false) {
                if (!$this->connection->rollBack()) {
                    throw new RuntimeException('Vehicle not-found rollback failed.');
                }
                return false;
            }
            foreach (self::VEHICLE_COLUMNS as $column) {
                if (!array_key_exists($column, $vehicle)) {
                    throw new RuntimeException('Vehicle row does not match the verified archive mapping.');
                }
            }
            if ($vehicle['VH_REGIS_DATE'] === null) {
                throw new VehicleDeleteArchiveLimitationException(
                    'Vehicle cannot be archived while its registration date is NULL.'
                );
            }

            $archiveColumns = array_merge(self::VEHICLE_COLUMNS, ['DDATE']);
            $placeholders = [];
            foreach ($archiveColumns as $index => $_column) {
                $placeholders[] = ':archive_field_' . $index;
            }
            $insert = $this->connection->prepare(
                'INSERT INTO kpattgroup_admin.vehicles_data_bk (' . implode(', ', $archiveColumns) .
                ') VALUES (' . implode(', ', $placeholders) . ')'
            );
            foreach (self::VEHICLE_COLUMNS as $index => $column) {
                $value = $vehicle[$column];
                $type = $value === null ? PDO::PARAM_NULL : ($column === 'ID' ? PDO::PARAM_INT : PDO::PARAM_STR);
                $insert->bindValue(':archive_field_' . $index, $value, $type);
            }
            $insert->bindValue(':archive_field_38', $this->deletionTimestamp(), PDO::PARAM_STR);
            if (!$insert->execute() || $insert->rowCount() !== 1) {
                throw new RuntimeException('Vehicle archive insert did not affect exactly one row.');
            }

            $delete = $this->connection->prepare(
                'DELETE FROM kpattgroup_admin.vehicles_data WHERE ID = :vehicle_id'
            );
            $delete->bindValue(':vehicle_id', $id, PDO::PARAM_INT);
            if (!$delete->execute() || $delete->rowCount() !== 1) {
                throw new RuntimeException('Vehicle source deletion did not affect exactly one row.');
            }
            if (!$this->connection->commit()) {
                throw new RuntimeException('Vehicle archive transaction commit failed.');
            }
            return true;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                try {
                    $this->connection->rollBack();
                } catch (Throwable $rollbackException) {
                    throw new RuntimeException('Vehicle archive transaction rollback failed.');
                }
            }
            throw $exception;
        }
    }

    private function deletionTimestamp(): string
    {
        $value = ($this->clock)();
        if (!$value instanceof DateTimeInterface) {
            throw new RuntimeException('Vehicle deletion clock returned an invalid value.');
        }
        $instant = new DateTimeImmutable($value->format('Y-m-d H:i:sP'));
        return $instant->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('Y-m-d H:i:s');
    }

    /** @return list<string> */
    public static function vehicleColumns(): array
    {
        return self::VEHICLE_COLUMNS;
    }
}
