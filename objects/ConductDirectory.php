<?php

declare(strict_types=1);

require_once __DIR__ . '/OpAccessScope.php';
require_once __DIR__ . '/VehicleCustomerLookup.php';

/**
 * Who the "คะแนนความประพฤติ" page lists: the ERP's working drivers (employee_mt, the same positions as Driver Support,
 * not resigned), each under the factory of their customer code (customer_data.SHORT_NAME, upper-case, the name OP scope
 * uses). Read-only. A code whose customer is missing or ambiguous lands under no factory and is listed only to users
 * without a factory restriction (company = null).
 */
final class ConductDirectory
{
    private const DRIVER_POSITIONS = ['Driver', 'Driver Subcontract', 'Driver Addon', 'Driver Standy'];

    /** @var list<array{employeeCode: string, name: string, company: string|null}> */
    private array $drivers;

    /** @param list<array{employeeCode: string, name: string, company: string|null}> $drivers */
    private function __construct(array $drivers)
    {
        $this->drivers = $drivers;
    }

    /** Reads every working driver (employee_mt in kpattgroup_admin, customer_data in kpattgroup_mk). */
    public static function load(PDO $employeeDb, PDO $customerDb): self
    {
        $placeholders = [];
        $parameters = [];
        foreach (self::DRIVER_POSITIONS as $index => $position) {
            $placeholders[] = ':position' . $index;
            $parameters[':position' . $index] = $position;
        }
        $statement = $employeeDb->prepare(
            'SELECT EMPLOYEE_CODE, TITLE_NAME, FNAME, LNAME, M_CUSTOMER FROM employee_mt WHERE TRIM(POSIT) IN ('
            . implode(', ', $placeholders) . ') AND RESIGN IS NULL'
        );
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, PDO::PARAM_STR);
        }
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $codes = [];
        foreach ($rows as $row) {
            $codes[] = trim((string) ($row['M_CUSTOMER'] ?? ''));
        }
        $shortNames = (new VehicleCustomerLookup($customerDb))->shortNames($codes);

        return self::fromRows($rows, $shortNames);
    }

    /**
     * @param list<array<string, mixed>> $rows employee_mt rows
     * @param array<string, string|null> $shortNames customer code → short name (null = missing or ambiguous)
     */
    public static function fromRows(array $rows, array $shortNames): self
    {
        $drivers = [];
        foreach ($rows as $row) {
            $code = strtoupper(trim((string) ($row['EMPLOYEE_CODE'] ?? '')));
            if (preg_match('/\A[A-Z0-9-]{2,20}\z/', $code) !== 1 || isset($drivers[$code])) {
                continue;
            }
            $name = trim(preg_replace('/\s+/u', ' ', implode(' ', [
                trim((string) ($row['TITLE_NAME'] ?? '')) . trim((string) ($row['FNAME'] ?? '')),
                trim((string) ($row['LNAME'] ?? '')),
            ])) ?? '');
            $short = $shortNames[trim((string) ($row['M_CUSTOMER'] ?? ''))] ?? null;
            $company = is_string($short) && trim($short) !== '' ? strtoupper(trim($short)) : null;
            $drivers[$code] = ['employeeCode' => $code, 'name' => $name === '' ? '-' : $name, 'company' => $company];
        }
        ksort($drivers, SORT_STRING);

        return new self(array_values($drivers));
    }

    /**
     * Factories with their number of drivers, by name, limited to the user's scope.
     *
     * @param list<string>|null $allowed OpAccessScope::allowedCompanies() (null = every factory)
     * @return list<array{company: string, drivers: int}>
     */
    public function factories(?array $allowed): array
    {
        $counts = [];
        foreach ($this->drivers as $driver) {
            if ($driver['company'] !== null && OpAccessScope::erpCompanyAllowed($allowed, $driver['company'])) {
                $counts[$driver['company']] = ($counts[$driver['company']] ?? 0) + 1;
            }
        }
        ksort($counts, SORT_STRING);
        $list = [];
        foreach ($counts as $company => $count) {
            $list[] = ['company' => (string) $company, 'drivers' => $count];
        }

        return $list;
    }

    /** @return list<array{employeeCode: string, name: string}> */
    public function driversOf(string $company): array
    {
        $company = strtoupper(trim($company));
        $list = [];
        foreach ($this->drivers as $driver) {
            if ($driver['company'] === $company) {
                $list[] = ['employeeCode' => $driver['employeeCode'], 'name' => $driver['name']];
            }
        }

        return $list;
    }

    /** @return array{employeeCode: string, name: string, company: string|null}|null null = not a working driver */
    public function find(string $employeeCode): ?array
    {
        $code = strtoupper(trim($employeeCode));
        foreach ($this->drivers as $driver) {
            if ($driver['employeeCode'] === $code) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * May this user act on this driver? A driver under no factory only for users without a factory restriction.
     *
     * @param array{company: string|null} $driver
     * @param list<string>|null $allowed
     */
    public static function driverAllowed(array $driver, ?array $allowed): bool
    {
        return $driver['company'] === null ? $allowed === null : OpAccessScope::erpCompanyAllowed($allowed, $driver['company']);
    }
}
