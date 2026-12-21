<?php

declare(strict_types=1);

/** Batch-loads approved customer and vehicle fields for driver rows. */
final class DriverRelatedData
{
    private const BATCH_SIZE = 500;
    private PDO $customerConnection;
    private PDO $vehicleConnection;

    public function __construct(
        PDO $customerConnection,
        PDO $vehicleConnection
    ) {
        $this->customerConnection = $customerConnection;
        $this->vehicleConnection = $vehicleConnection;
    }

    public function enrich(array $drivers): array
    {
        $employeeCodes = [];
        foreach ($drivers as $driver) {
            if (isset($driver['EMPLOYEE_CODE']) && (string) $driver['EMPLOYEE_CODE'] !== '') {
                $employeeCodes[(string) $driver['EMPLOYEE_CODE']] = true;
            }
        }

        $drivers = $this->enrichCustomerInfo($drivers);
        $vehicles = $this->loadVehicles(array_keys($employeeCodes));

        foreach ($drivers as &$driver) {
            $employeeCode = (string) ($driver['EMPLOYEE_CODE'] ?? '');
            $candidateVehicles = $vehicles[$employeeCode] ?? [];
            $driver['vehicles'] = $this->matchVehicles($driver, $candidateVehicles);
        }
        unset($driver);
        return $drivers;
    }

    /** Enrich customer names without loading vehicle-related records. */
    public function enrichCustomerInfo(array $drivers): array
    {
        $customerCodes = [];
        foreach ($drivers as $driver) {
            if (isset($driver['M_CUSTOMER']) && (string) $driver['M_CUSTOMER'] !== '') {
                $customerCodes[(string) $driver['M_CUSTOMER']] = true;
            }
        }

        $customers = $this->loadCustomers(array_keys($customerCodes));
        foreach ($drivers as &$driver) {
            $customer = $customers[(string) ($driver['M_CUSTOMER'] ?? '')] ?? null;
            $driver['CUSTOMER_FULL_NAME'] = $customer['FULL_NAME'] ?? null;
            $driver['CUSTOMER_SHORT_NAME'] = $customer['SHORT_NAME'] ?? null;
        }
        unset($driver);

        return $drivers;
    }

    private function loadCustomers(array $codes): array
    {
        $result = [];
        foreach (array_chunk($codes, self::BATCH_SIZE) as $batch) {
            [$in, $params] = $this->placeholders($batch, 'customer');
            $stmt = $this->customerConnection->prepare(
                "SELECT CODE, FULL_NAME, SHORT_NAME FROM customer_data WHERE CODE IN ($in)"
            );
            $this->bindAndExecute($stmt, $params);
            $groups = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $groups[(string) $row['CODE']][] = [
                    'FULL_NAME' => $row['FULL_NAME'] === null ? null : (string) $row['FULL_NAME'],
                    'SHORT_NAME' => $row['SHORT_NAME'] === null ? null : (string) $row['SHORT_NAME'],
                ];
            }
            foreach ($batch as $code) {
                $rows = $groups[(string) $code] ?? [];
                if ($rows === []) {
                    $result[(string) $code] = ['FULL_NAME' => null, 'SHORT_NAME' => null];
                    continue;
                }
                $first = $rows[0];
                foreach ($rows as $row) {
                    if ($row !== $first) {
                        $first = ['FULL_NAME' => null, 'SHORT_NAME' => null];
                        break;
                    }
                }
                $result[(string) $code] = $first;
            }
        }
        return $result;
    }

    private function loadVehicles(array $codes): array
    {
        $result = [];
        foreach (array_chunk($codes, self::BATCH_SIZE) as $batch) {
            [$in, $params] = $this->placeholders($batch, 'employee');
            $stmt = $this->vehicleConnection->prepare(
                "SELECT DRIVER_CODE, DRIVER_NAME, VH_CODE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, VH_TYPE " .
                "FROM vehicles_data WHERE DRIVER_CODE IN ($in) " .
                "ORDER BY DRIVER_CODE, VH_CODE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, VH_TYPE"
            );
            $this->bindAndExecute($stmt, $params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $driverCode = (string) $row['DRIVER_CODE'];
                $result[$driverCode][] = [
                    'DRIVER_NAME' => $row['DRIVER_NAME'],
                    'VH_CODE' => $row['VH_CODE'],
                    'VH_REGIS_PLATE' => $row['VH_REGIS_PLATE'],
                    'VH_REGIS_PROVINCE' => $row['VH_REGIS_PROVINCE'],
                    'VH_TYPE' => $row['VH_TYPE'],
                ];
            }
        }
        return $result;
    }

    private function matchVehicles(array $driver, array $vehicles): array
    {
        $firstName = trim((string) ($driver['FNAME'] ?? ''));
        $lastName = trim((string) ($driver['LNAME'] ?? ''));
        if ($firstName === '' || $lastName === '') {
            return [];
        }

        // Stored names may carry a title and doubled spaces ("นาย  ชื่อ  นามสกุล").
        $namePattern = '/\A(?:(?:นางสาว|นาย|นาง|น\.ส\.|Mr\.|Mrs\.|Ms\.|Miss )\s*)?' .
            preg_quote($firstName, '/') . '\s+' . preg_quote($lastName, '/') . '\z/u';
        $matchedVehicles = [];
        foreach ($vehicles as $vehicle) {
            $vehicleDriverName = trim((string) ($vehicle['DRIVER_NAME'] ?? ''));
            if (preg_match($namePattern, $vehicleDriverName) !== 1) {
                continue;
            }

            $matchedVehicles[] = [
                'VH_CODE' => $vehicle['VH_CODE'],
                'VH_REGIS_PLATE' => $vehicle['VH_REGIS_PLATE'],
                'VH_REGIS_PROVINCE' => $vehicle['VH_REGIS_PROVINCE'],
                'VH_TYPE' => $vehicle['VH_TYPE'],
            ];
        }
        return $matchedVehicles;
    }

    private function placeholders(array $values, string $prefix): array
    {
        $names = [];
        $params = [];
        foreach (array_values($values) as $index => $value) {
            $name = ':' . $prefix . $index;
            $names[] = $name;
            $params[$name] = (string) $value;
        }
        return [implode(',', $names), $params];
    }

    private function bindAndExecute(PDOStatement $stmt, array $params): void
    {
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
    }
}
