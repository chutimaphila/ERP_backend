<?php

declare(strict_types=1);

/** Read-only repository for the Vehicle Inspection lookup contract. */
final class VehicleInspectionRepository
{
    /** @var PDO */
    private $adminConnection;

    /** @var PDO */
    private $customerConnection;

    public function __construct(PDO $adminConnection, PDO $customerConnection)
    {
        $this->adminConnection = $adminConnection;
        $this->customerConnection = $customerConnection;
    }

    /**
     * Find one vehicle by its stored registration plate.
     *
     * @return array{vehicleId:string,registrationPlate:string,vehicleType:?string,driverName:?string,customerFactory:?string,customerShortName:?string,drivingLicenseType:?string}|null
     */
    public function findByRegistrationPlate(string $registrationPlate): ?array
    {
        if ($registrationPlate === '' || trim($registrationPlate) === '') {
            throw new InvalidArgumentException('Registration plate is required.');
        }

        // The equality predicate can use the unique plate index. The binary
        // comparison enforces exact stored bytes regardless of column collation.
        $vehicleStatement = $this->adminConnection->prepare(
            'SELECT ID, VH_REGIS_PLATE, VH_TYPE, DRIVER_CODE, DRIVER_NAME, M_CUSTOMER ' .
            'FROM vehicles_data ' .
            'WHERE VH_REGIS_PLATE = :registration_plate_indexed ' .
            'AND BINARY VH_REGIS_PLATE = BINARY :registration_plate_exact ' .
            'LIMIT 2'
        );
        $vehicleStatement->bindValue(':registration_plate_indexed', $registrationPlate, PDO::PARAM_STR);
        $vehicleStatement->bindValue(':registration_plate_exact', $registrationPlate, PDO::PARAM_STR);
        $vehicleStatement->execute();
        $vehicles = $vehicleStatement->fetchAll(PDO::FETCH_ASSOC);

        if ($vehicles === []) {
            return null;
        }
        if (count($vehicles) !== 1) {
            throw new UnexpectedValueException('Vehicle registration lookup is ambiguous.');
        }

        $vehicle = $vehicles[0];
        $vehicleId = $vehicle['ID'] ?? null;
        $storedPlate = $vehicle['VH_REGIS_PLATE'] ?? null;
        if (
            (!is_int($vehicleId) && !is_string($vehicleId)) ||
            (string) $vehicleId === '' ||
            !is_string($storedPlate) ||
            $storedPlate === ''
        ) {
            throw new UnexpectedValueException('Vehicle master data is invalid.');
        }

        $driverCode = $this->optionalString($vehicle['DRIVER_CODE'] ?? null);
        $driverName = $this->optionalString($vehicle['DRIVER_NAME'] ?? null);
        $customerCode = $this->optionalString($vehicle['M_CUSTOMER'] ?? null);

        $customer = $this->findCustomerNames($customerCode);

        return [
            'vehicleId' => (string) $vehicleId,
            'registrationPlate' => $storedPlate,
            'vehicleType' => $this->optionalString($vehicle['VH_TYPE'] ?? null),
            'driverName' => $driverName,
            'customerFactory' => $customer['customerFactory'],
            'customerShortName' => $customer['customerShortName'],
            'drivingLicenseType' => $this->findDrivingLicenseType($driverCode, $driverName),
        ];
    }

    /**
     * Current master data of one vehicle for the inspection detail page; not a snapshot of the inspection day.
     *
     * @return array{vehicleCode:?string,province:?string,driverName:?string,drivingLicenseType:?string}
     */
    public function profile(int $vehicleId): array
    {
        $statement = $this->adminConnection->prepare(
            'SELECT VH_CODE, VH_REGIS_PROVINCE, DRIVER_CODE, DRIVER_NAME FROM vehicles_data WHERE ID = :id'
        );
        $statement->bindValue(':id', $vehicleId, PDO::PARAM_INT);
        $statement->execute();
        $vehicle = $statement->fetchAll(PDO::FETCH_ASSOC)[0] ?? []; // deleted since: every field null
        $driverName = $this->optionalString($vehicle['DRIVER_NAME'] ?? null);

        return [
            'vehicleCode' => $this->optionalString($vehicle['VH_CODE'] ?? null),
            'province' => $this->optionalString($vehicle['VH_REGIS_PROVINCE'] ?? null),
            'driverName' => $driverName,
            'drivingLicenseType' => $this->findDrivingLicenseType(
                $this->optionalString($vehicle['DRIVER_CODE'] ?? null),
                $driverName
            ),
        ];
    }

    /**
     * Search vehicles by a literal substring of their registration plate.
     * Matching follows the column collation; result ordering is stable by plate and ID.
     *
     * @return array{records:array<int,array{vehicleId:string,registrationPlate:string,vehicleType:?string,customerShortName:?string}>,total:int}
     */
    public function searchByRegistrationPlate(string $keyword, int $limit = 50, int $offset = 0): array
    {
        if ($keyword === '' || trim($keyword) === '') {
            throw new InvalidArgumentException('Search keyword is required.');
        }
        $limit = max(1, min($limit, 1000));
        $offset = max(0, $offset);
        if ($offset > PHP_INT_MAX - $limit) {
            throw new InvalidArgumentException('Search offset is too large.');
        }

        $pattern = '%' . self::escapeLikeKeyword($keyword) . '%';
        $count = $this->adminConnection->prepare(
            "SELECT COUNT(*) FROM vehicles_data WHERE VH_REGIS_PLATE LIKE :plate_pattern ESCAPE '!'"
        );
        $count->bindValue(':plate_pattern', $pattern, PDO::PARAM_STR);
        $count->execute();
        $total = (int) $count->fetchColumn();

        $vehicles = $this->adminConnection->prepare(
            "SELECT ID, VH_REGIS_PLATE, VH_TYPE, M_CUSTOMER " .
            "FROM vehicles_data WHERE VH_REGIS_PLATE LIKE :plate_pattern ESCAPE '!' " .
            'ORDER BY VH_REGIS_PLATE ASC, ID ASC LIMIT :limit OFFSET :offset'
        );
        $vehicles->bindValue(':plate_pattern', $pattern, PDO::PARAM_STR);
        $vehicles->bindValue(':limit', $limit, PDO::PARAM_INT);
        $vehicles->bindValue(':offset', $offset, PDO::PARAM_INT);
        $vehicles->execute();
        $vehicleRows = $vehicles->fetchAll(PDO::FETCH_ASSOC);

        $customerCodes = [];
        foreach ($vehicleRows as $row) {
            $code = $this->optionalString($row['M_CUSTOMER'] ?? null);
            if ($code !== null) {
                $customerCodes[$code] = $code;
            }
        }
        $shortNames = $this->findCustomerShortNames(array_values($customerCodes));

        $records = [];
        foreach ($vehicleRows as $row) {
            $vehicleId = $row['ID'] ?? null;
            $plate = $row['VH_REGIS_PLATE'] ?? null;
            if (
                (!is_int($vehicleId) && !is_string($vehicleId)) ||
                (string) $vehicleId === '' ||
                !is_string($plate) || $plate === ''
            ) {
                throw new UnexpectedValueException('Vehicle master data is invalid.');
            }
            $code = $this->optionalString($row['M_CUSTOMER'] ?? null);
            $records[] = [
                'vehicleId' => (string) $vehicleId,
                'registrationPlate' => $plate,
                'vehicleType' => $this->optionalString($row['VH_TYPE'] ?? null),
                'customerShortName' => $code === null ? null : ($shortNames[$code] ?? null),
            ];
        }

        return ['records' => $records, 'total' => $total];
    }

    private static function escapeLikeKeyword(string $keyword): string
    {
        return strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /** @param array<int,string> $customerCodes @return array<string,?string> */
    private function findCustomerShortNames(array $customerCodes): array
    {
        if ($customerCodes === []) {
            return [];
        }
        $placeholders = [];
        foreach ($customerCodes as $index => $code) {
            $placeholders[] = ':customer_' . $index;
        }
        $statement = $this->customerConnection->prepare(
            'SELECT CODE, SHORT_NAME FROM customer_data WHERE CODE IN (' . implode(', ', $placeholders) . ')'
        );
        foreach ($customerCodes as $index => $code) {
            $statement->bindValue(':customer_' . $index, $code, PDO::PARAM_STR);
        }
        $statement->execute();
        $values = [];
        $ambiguous = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $code = $this->optionalString($row['CODE'] ?? null);
            if ($code === null) {
                continue;
            }
            $name = $this->optionalString($row['SHORT_NAME'] ?? null);
            if (!array_key_exists($code, $values)) {
                $values[$code] = $name;
            } elseif ($values[$code] !== $name) {
                $ambiguous[$code] = true;
            }
        }
        foreach (array_keys($ambiguous) as $code) {
            $values[$code] = null;
        }
        return $values;
    }

    private function findDrivingLicenseType(?string $driverCode, ?string $vehicleDriverName): ?string
    {
        if ($driverCode === null || $vehicleDriverName === null) {
            return null;
        }

        $statement = $this->adminConnection->prepare(
            'SELECT EMPLOYEE_CODE, FNAME, LNAME, DRIVER_LC_TYPE ' .
            'FROM employee_mt WHERE EMPLOYEE_CODE = :employee_code LIMIT 2'
        );
        $statement->bindValue(':employee_code', $driverCode, PDO::PARAM_STR);
        $statement->execute();
        $employees = $statement->fetchAll(PDO::FETCH_ASSOC);

        if (count($employees) !== 1) {
            return null;
        }

        $employee = $employees[0];
        $firstName = $this->optionalString($employee['FNAME'] ?? null);
        $lastName = $this->optionalString($employee['LNAME'] ?? null);
        if ($firstName === null || $lastName === null) {
            return null;
        }

        // Match the existing DriverRelatedData behavior: trim each name and
        // compare the exact FNAME + single-space + LNAME value to DRIVER_NAME.
        $employeeDisplayName = $firstName . ' ' . $lastName;
        if (trim($vehicleDriverName) !== $employeeDisplayName) {
            return null;
        }

        return $this->optionalString($employee['DRIVER_LC_TYPE'] ?? null);
    }

    /** @return array{customerFactory:?string,customerShortName:?string} */
    private function findCustomerNames(?string $customerCode): array
    {
        $emptyNames = ['customerFactory' => null, 'customerShortName' => null];
        if ($customerCode === null) {
            return $emptyNames;
        }

        $statement = $this->customerConnection->prepare(
            'SELECT FULL_NAME, SHORT_NAME FROM customer_data WHERE CODE = :customer_code'
        );
        $statement->bindValue(':customer_code', $customerCode, PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return $emptyNames;
        }

        $resolvedName = null;
        $resolvedShortName = null;
        $firstName = true;
        $firstShortName = true;
        $ambiguousName = false;
        $ambiguousShortName = false;

        foreach ($rows as $row) {
            $name = $this->optionalString($row['FULL_NAME'] ?? null);
            $shortName = $this->optionalString($row['SHORT_NAME'] ?? null);

            if ($firstName) {
                $resolvedName = $name;
                $firstName = false;
            } elseif ($name !== $resolvedName) {
                $ambiguousName = true;
            }

            if ($firstShortName) {
                $resolvedShortName = $shortName;
                $firstShortName = false;
            } elseif ($shortName !== $resolvedShortName) {
                $ambiguousShortName = true;
            }
        }

        return [
            'customerFactory' => $ambiguousName ? null : $resolvedName,
            'customerShortName' => $ambiguousShortName ? null : $resolvedShortName,
        ];
    }

    private function optionalString($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new UnexpectedValueException('ERP master data contains an invalid value.');
        }

        $string = (string) $value;
        return trim($string) === '' ? null : $string;
    }
}
