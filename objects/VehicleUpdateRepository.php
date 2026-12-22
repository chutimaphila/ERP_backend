<?php

declare(strict_types=1);

require_once __DIR__ . '/Driver.php';
require_once __DIR__ . '/VehicleCustomerLookup.php';
require_once __DIR__ . '/VehicleUpdateValidator.php';

/** Partial-update repository that writes only through the dedicated Vehicle Write connection. */
final class VehicleUpdateRepository
{
    private PDO $writeConnection;
    private VehicleCustomerLookup $customerLookup;
    private $clock;
    private ?PDO $employeeConnection;

    public function __construct(PDO $writeConnection, PDO $customerConnection, ?callable $clock = null, ?PDO $employeeConnection = null)
    {
        $this->employeeConnection = $employeeConnection;
        $this->writeConnection = $writeConnection;
        $this->customerLookup = new VehicleCustomerLookup($customerConnection);
        $this->clock = $clock ?? static function (): string {
            return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
        };
    }

    /** Return false only when the vehicle ID does not exist. */
    public function update(int $id, array $fields): bool
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Vehicle ID must be positive.');
        }
        $fields = VehicleUpdateValidator::validateFields($fields);

        if (!$this->writeConnection->beginTransaction()) {
            throw new RuntimeException('Unable to begin vehicle update transaction.');
        }

        try {
            $lock = $this->writeConnection->prepare(
                'SELECT ID FROM kpattgroup_admin.vehicles_data WHERE ID = :vehicle_id LIMIT 1 FOR UPDATE'
            );
            $lock->bindValue(':vehicle_id', $id, PDO::PARAM_INT);
            $lock->execute();
            if ($lock->fetch(PDO::FETCH_ASSOC) === false) {
                $this->writeConnection->rollBack();
                return false;
            }

            // null clears the regular customer; a given CODE must still resolve to one master row.
            if (array_key_exists('M_CUSTOMER', $fields) && $fields['M_CUSTOMER'] !== null) {
                $customer = $this->customerLookup->detail($fields['M_CUSTOMER']);
                if ($customer === null) {
                    throw new VehicleFieldValidationException('Customer CODE is unknown or ambiguous.');
                }
                // Persist the canonical value returned by the master table, not client casing.
                $fields['M_CUSTOMER'] = $customer['CODE'];
            }

            if (array_key_exists('DRIVER_CODE', $fields)) {
                // The name always follows the code; a client-supplied name is ignored.
                $name = null;
                if ($fields['DRIVER_CODE'] !== null) {
                    $name = (new Driver($this->employeeConnection))->getVehicleDriverName($fields['DRIVER_CODE']);
                    if ($name === null) {
                        throw new VehicleFieldValidationException('Driver CODE is not a working driver.');
                    }
                }
                $fields['DRIVER_NAME'] = $name;
            }

            $assignments = [];
            foreach (array_keys($fields) as $index => $field) {
                // Field names are selected only from the validator's fixed allowlist.
                $assignments[] = $field . ' = :vehicle_field_' . $index;
            }
            $assignments[] = 'UDATE = :vehicle_updated_at';
            $sql = 'UPDATE kpattgroup_admin.vehicles_data SET ' . implode(', ', $assignments) . ' WHERE ID = :vehicle_id';
            $update = $this->writeConnection->prepare($sql);
            $index = 0;
            foreach ($fields as $value) {
                $parameter = ':vehicle_field_' . $index;
                $type = $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR;
                $update->bindValue($parameter, $value, $type);
                $index++;
            }
            $update->bindValue(':vehicle_updated_at', ($this->clock)(), PDO::PARAM_STR);
            $update->bindValue(':vehicle_id', $id, PDO::PARAM_INT);
            if (!$update->execute()) {
                throw new RuntimeException('Vehicle update statement failed.');
            }
            if (!$this->writeConnection->commit()) {
                throw new RuntimeException('Vehicle update commit failed.');
            }
            return true;
        } catch (Throwable $exception) {
            if ($this->writeConnection->inTransaction()) {
                try {
                    $this->writeConnection->rollBack();
                } catch (Throwable $rollbackException) {
                    throw new RuntimeException('Vehicle update transaction rollback failed.');
                }
            }
            throw $exception;
        }
    }
}
