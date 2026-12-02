<?php

declare(strict_types=1);

/** Read-only repository for the Vehicle Inspection lookup contract. */
final class VehicleInspectionRepository
{
    public function __construct(
        private PDO $adminConnection,
        private PDO $customerConnection
    ) {
    }

    /**
     * Find one vehicle by its stored registration plate.
     *
     * @return array{vehicleId:string,registrationPlate:string,driverName:?string,customerFactory:?string,customerShortName:?string,drivingLicenseType:?string}|null
     */
    public function findByRegistrationPlate(string $registrationPlate): ?array
    {
        if ($registrationPlate === '' || trim($registrationPlate) === '') {
            throw new InvalidArgumentException('Registration plate is required.');
        }

        // The equality predicate can use the unique plate index. The binary
        // comparison enforces exact stored bytes regardless of column collation.
        $vehicleStatement = $this->adminConnection->prepare(
            'SELECT ID, VH_REGIS_PLATE, DRIVER_CODE, DRIVER_NAME, M_CUSTOMER ' .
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
            'driverName' => $driverName,
            'customerFactory' => $customer['customerFactory'],
            'customerShortName' => $customer['customerShortName'],
            'drivingLicenseType' => $this->findDrivingLicenseType($driverCode, $driverName),
        ];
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

    private function optionalString(mixed $value): ?string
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
