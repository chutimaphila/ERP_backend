<?php

declare(strict_types=1);

require_once __DIR__ . '/DriverRelatedData.php';

/** Read-only data access for the Driver Support integration. */
final class DriverSupportRepository
{
    private PDO $connection;
    private ?DriverRelatedData $customerLookup;

    private const DRIVER_POSITIONS = [
        'Driver',
        'Driver Subcontract',
        'Driver Addon',
        'Driver Standy',
    ];

    private const DRIVER_FIELDS = [
        'EMPLOYEE_CODE',
        'TITLE_NAME',
        'FNAME',
        'LNAME',
        'M_CUSTOMER',
        'RESIGN',
        'DRIVER_LC_EXP',
        'HEALTHCHECKUP_DATE',
    ];

    private const VEHICLE_FIELDS = [
        'VH_CODE',
        'DRIVER_CODE',
        'INRC_NAME',
        'INRC_POLICY_NO',
        'INRC_EXP_DATE',
        'ACT_POLICY_NO',
        'ACT_EXP_DATE',
        'TAX_EXP_DATE',
        'VH_CHECKUP_DATE',
    ];

    private const VEHICLE_STRING_FIELDS = [
        'VH_CODE',
        'DRIVER_CODE',
        'INRC_NAME',
        'INRC_POLICY_NO',
        'ACT_POLICY_NO',
    ];

    private const VEHICLE_DATE_FIELDS = [
        'INRC_EXP_DATE',
        'ACT_EXP_DATE',
        'TAX_EXP_DATE',
        'VH_CHECKUP_DATE',
    ];

    private const DRIVER_DATE_FIELDS = [
        'DRIVER_LC_EXP',
        'HEALTHCHECKUP_DATE',
    ];

    public function __construct(
        PDO $connection,
        ?PDO $customerConnection = null
    ) {
        $this->connection = $connection;
        $this->customerLookup = $customerConnection === null
            ? null
            : new DriverRelatedData($customerConnection, $connection);
    }

    /** @return array<string, mixed>|null */
    public function findEligibleDriverByEmployeeCode(string $employeeCode): ?array
    {
        $positions = [];
        $parameters = [':employee_code' => trim($employeeCode)];
        foreach (self::DRIVER_POSITIONS as $index => $position) {
            $placeholder = ':position' . $index;
            $positions[] = $placeholder;
            $parameters[$placeholder] = $position;
        }

        $sql = 'SELECT ' . implode(', ', self::DRIVER_FIELDS) .
            ' FROM employee_mt WHERE TRIM(POSIT) IN (' . implode(', ', $positions) .
            ') AND RESIGN IS NULL AND EMPLOYEE_CODE = :employee_code';
        $statement = $this->connection->prepare($sql);
        $this->bindParameters($statement, $parameters);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return null;
        }
        if (count($rows) !== 1) {
            throw new UnexpectedValueException('Driver lookup returned multiple records.');
        }
        $row = $rows[0];

        $row['EMPLOYEE_CODE'] = (string) $row['EMPLOYEE_CODE'];
        foreach (self::DRIVER_DATE_FIELDS as $field) {
            $row[$field] = $this->formatDate($row[$field] ?? null, $field);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    public function enrichCustomerInformation(array $driver): array
    {
        $driver['CUSTOMER_FULL_NAME'] = null;
        $driver['CUSTOMER_SHORT_NAME'] = null;
        $customerCode = $driver['M_CUSTOMER'] ?? null;
        if ($customerCode === null || (string) $customerCode === '') {
            return $driver;
        }
        if ($this->customerLookup === null) {
            throw new LogicException('Customer lookup is unavailable.');
        }

        return $this->customerLookup->enrichCustomerInfo([$driver])[0];
    }

    /** @return array<string, mixed>|null */
    public function findVehicleByLicensePlate(string $licensePlate): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT ' . implode(', ', self::VEHICLE_FIELDS) .
            ' FROM vehicles_data WHERE VH_REGIS_PLATE = :license_plate'
        );
        $statement->bindValue(':license_plate', $licensePlate, PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return null;
        }
        if (count($rows) !== 1) {
            throw new UnexpectedValueException('Vehicle lookup returned multiple records.');
        }

        return $this->mapVehicle($rows[0]);
    }

    /** @return list<array<string, mixed>> */
    public function findVehiclesByDriverCode(string $employeeCode): array
    {
        $statement = $this->connection->prepare(
            'SELECT ' . implode(', ', self::VEHICLE_FIELDS) . ', VH_REGIS_PLATE' .
            ' FROM vehicles_data WHERE DRIVER_CODE = :employee_code' .
            ' ORDER BY VH_CODE ASC, VH_REGIS_PLATE ASC'
        );
        $statement->bindValue(':employee_code', $employeeCode, PDO::PARAM_STR);
        $statement->execute();

        $vehicles = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $vehicle = $this->mapVehicle($row);
            $vehicle['LICENSE_PLATE'] = $row['VH_REGIS_PLATE'] === null
                ? null
                : (string) $row['VH_REGIS_PLATE'];
            $vehicles[] = $vehicle;
        }

        return $vehicles;
    }

    private function mapVehicle(array $row): array
    {
        $vehicle = [];
        foreach (self::VEHICLE_FIELDS as $field) {
            if (in_array($field, self::VEHICLE_STRING_FIELDS, true)) {
                $vehicle[$field] = $row[$field] === null ? null : (string) $row[$field];
            } elseif (in_array($field, self::VEHICLE_DATE_FIELDS, true)) {
                $vehicle[$field] = $this->formatDate($row[$field] ?? null, $field);
            }
        }

        return $vehicle;
    }

    private function formatDate($value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            throw new UnexpectedValueException('Invalid date value in ' . $field . '.');
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false ||
            ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) ||
            $date->format('Y-m-d') !== $value
        ) {
            throw new UnexpectedValueException('Invalid date value in ' . $field . '.');
        }

        return $date->format('Y-m-d');
    }

    private function bindParameters(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, PDO::PARAM_STR);
        }
    }
}
