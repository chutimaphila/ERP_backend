<?php

declare(strict_types=1);

require_once __DIR__ . '/Driver.php';
require_once __DIR__ . '/VehicleCustomerLookup.php';
require_once __DIR__ . '/VehicleDocumentStorage.php';
require_once __DIR__ . '/LegacyDocumentStorage.php';
require_once __DIR__ . '/VehicleCreateValidator.php';

/** Atomic insert of an explicitly allowlisted vehicle through the dedicated write PDO. */
final class VehicleCreateRepository
{
    private PDO $writeConnection;
    private ?VehicleCustomerLookup $customerLookup;
    private $clock;
    private ?PDO $employeeConnection;

    public function __construct(PDO $writeConnection, ?PDO $customerConnection, ?callable $clock = null, ?PDO $employeeConnection = null)
    {
        $this->employeeConnection = $employeeConnection;
        $this->writeConnection = $writeConnection;
        $this->customerLookup = $customerConnection ? new VehicleCustomerLookup($customerConnection) : null;
        $this->clock = $clock ?? static function (): string {
            return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
        };
    }

    /** Return the generated vehicle ID. */
    public function create(array $fields, array $references = []): int
    {
        $fields = VehicleCreateValidator::validateFields($fields);
        if (array_key_exists('M_CUSTOMER', $fields) && $fields['M_CUSTOMER'] !== null) {
            $customer = $this->customerLookup->detail($fields['M_CUSTOMER']);
            if ($customer === null) {
                throw new VehicleCreateValidationException('Customer CODE is unknown or ambiguous.');
            }
            $fields['M_CUSTOMER'] = $customer['CODE'];
        }

        if (isset($fields['DRIVER_CODE'])) {
            // The name always follows the code; a client-supplied name is ignored.
            $fields['DRIVER_NAME'] = (new Driver($this->employeeConnection))->getVehicleDriverName($fields['DRIVER_CODE']);
            if ($fields['DRIVER_NAME'] === null) {
                throw new VehicleCreateValidationException('Driver CODE is not a working driver.');
            }
        }

        foreach ($references as $column => $reference) {
            if (!in_array($column, VehicleDocumentStorage::COLUMNS, true)
                || !is_string($reference) || (!VehicleDocumentStorage::isPrivateReference($reference) && !LegacyDocumentStorage::validReference('vehicles', $column, $reference))) {
                throw new InvalidArgumentException('Invalid stored document reference.');
            }
            $fields[$column] = $reference;
        }
        // NOT NULL without a default in vehicles_data; the legacy ERP stores '' when there is no file.
        $fields += ['VH_REGIS_FILENAME' => ''];
        // VH_TYPE and VH_REGIS_PROVINCE are NOT NULL too; only the plate is mandatory, so a blank is stored as ''.
        $fields += ['VH_TYPE' => '', 'VH_REGIS_PROVINCE' => ''];
        if (!$this->writeConnection->beginTransaction()) {
            throw new RuntimeException('Unable to begin vehicle creation transaction.');
        }
        try {
            $fields['UDATE'] = ($this->clock)();
            $fields['CDATE'] = $fields['UDATE'];
            $columns = array_keys($fields);
            $placeholders = [];
            foreach ($columns as $index => $field) {
                $placeholders[] = ':vehicle_field_' . $index;
            }
            $sql = 'INSERT INTO kpattgroup_admin.vehicles_data (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            $statement = $this->writeConnection->prepare($sql);
            $index = 0;
            foreach ($fields as $value) {
                $type = $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR;
                $statement->bindValue(':vehicle_field_' . $index, $value, $type);
                $index++;
            }
            if (!$statement->execute()) {
                throw new RuntimeException('Vehicle insert statement failed.');
            }
            $id = $this->writeConnection->lastInsertId();
            $maxId = (string) PHP_INT_MAX;
            if (!is_string($id) || preg_match('/\A[1-9][0-9]*\z/', $id) !== 1 ||
                strlen($id) > strlen($maxId) ||
                (strlen($id) === strlen($maxId) && strcmp($id, $maxId) > 0)) {
                throw new RuntimeException('Vehicle insert did not return a valid generated ID.');
            }
            if (!$this->writeConnection->commit()) {
                throw new RuntimeException('Vehicle create commit failed.');
            }
            return (int) $id;
        } catch (Throwable $exception) {
            if ($this->writeConnection->inTransaction()) {
                try {
                    $this->writeConnection->rollBack();
                } catch (Throwable $rollbackException) {
                    throw new RuntimeException('Vehicle create transaction rollback failed.');
                }
            }
            throw $exception;
        }
    }
}
