<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleExpiryPolicy.php';
require_once __DIR__ . '/VehicleCustomerLookup.php';

/** Read-only, server-filtered repository for the internal Vehicle Information module. */
final class VehicleInformationRepository
{
    public const COMPANY_OWNER = 'บริษัท กุ้งพัฒนา ทรานสปอร์ต จำกัด';
    public const OTHER_OWNER = 'อื่น ๆ';
    public const ALL_FILTER = 'ALL';
    public const MISSING_GPS_FILTER = '__MISSING__';

    private PDO $vehicleConnection;
    private VehicleCustomerLookup $customerLookup;

    public function __construct(PDO $vehicleConnection, PDO $customerConnection)
    {
        $this->vehicleConnection = $vehicleConnection;
        $this->customerLookup = new VehicleCustomerLookup($customerConnection);
    }

    /** Retrieve one approved vehicle detail record without exposing document references. */
    public function getById(int $id): ?array
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Vehicle ID is invalid.');
        }

        $statement = $this->vehicleConnection->prepare(
            'SELECT ID, VH_CODE, VH_TYPE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, VH_REGIS_DATE, VH_GPS, ' .
            'VH_CHECKUP_DATE, VH_MIDYEAR_CHECKUP_DATE, INRC_NAME, INRC_POLICY_NO, INRC_EXP_DATE, ' .
            'ACT_NAME, ACT_POLICY_NO, ACT_EXP_DATE, TAX_NUMBER, TAX_PAY_DATE, TAX_EXP_DATE, TAX_REF_NO, ' .
            'DRIVER_CODE, DRIVER_CODE_OLD, DRIVER_NAME, OWNER_NAME, OWNER_ADDRESS, OWNER_DISTRICTS, ' .
            'OWNER_AMPHURES, OWNER_PROVINCES, OWNER_ZIPCODE, OWNER_TEL, UDATE, CDATE, INPUT_BY, M_CUSTOMER, ' .
            "CASE WHEN NULLIF(TRIM(COALESCE(VH_REGIS_FILENAME, '')), '') IS NULL THEN 0 ELSE 1 END AS HAS_REGISTRATION_DOCUMENT, " .
            "CASE WHEN NULLIF(TRIM(COALESCE(VH_CHECKUP_FILENAME, '')), '') IS NULL THEN 0 ELSE 1 END AS HAS_CHECKUP_DOCUMENT, " .
            "CASE WHEN NULLIF(TRIM(COALESCE(INRC_FILENAME, '')), '') IS NULL THEN 0 ELSE 1 END AS HAS_INSURANCE_DOCUMENT, " .
            "CASE WHEN NULLIF(TRIM(COALESCE(ACT_FILENAME, '')), '') IS NULL THEN 0 ELSE 1 END AS HAS_ACT_DOCUMENT, " .
            "CASE WHEN NULLIF(TRIM(COALESCE(TAX_FILENAME, '')), '') IS NULL THEN 0 ELSE 1 END AS HAS_TAX_DOCUMENT " .
            'FROM kpattgroup_admin.vehicles_data WHERE ID = :vehicle_id LIMIT 1'
        );
        $statement->bindValue(':vehicle_id', $id, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $customer = null;
        if (is_string($row['M_CUSTOMER'] ?? null) && trim($row['M_CUSTOMER']) !== '') {
            $customer = $this->customerLookup->detail($row['M_CUSTOMER']);
        }
        $detail = [];
        foreach ([
            'VH_CODE', 'VH_TYPE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE', 'VH_REGIS_DATE', 'VH_GPS',
            'VH_CHECKUP_DATE', 'VH_MIDYEAR_CHECKUP_DATE', 'INRC_NAME', 'INRC_POLICY_NO', 'INRC_EXP_DATE',
            'ACT_NAME', 'ACT_POLICY_NO', 'ACT_EXP_DATE', 'TAX_NUMBER', 'TAX_PAY_DATE', 'TAX_REF_NO',
            'DRIVER_CODE', 'DRIVER_CODE_OLD', 'DRIVER_NAME', 'OWNER_NAME', 'OWNER_ADDRESS',
            'OWNER_DISTRICTS', 'OWNER_AMPHURES', 'OWNER_PROVINCES', 'OWNER_ZIPCODE', 'OWNER_TEL',
            'UDATE', 'CDATE', 'INPUT_BY', 'M_CUSTOMER',
        ] as $field) {
            $detail[$field] = $this->nullableString($row[$field] ?? null);
        }
        $detail['INRC_EXP_DATE'] = VehicleExpiryPolicy::normalizeDate($row['INRC_EXP_DATE'] ?? null);
        $detail['ACT_EXP_DATE'] = VehicleExpiryPolicy::normalizeDate($row['ACT_EXP_DATE'] ?? null);
        $taxDate = VehicleExpiryPolicy::normalizeDate($row['TAX_EXP_DATE'] ?? null);
        $detail['ID'] = (int) $row['ID'];
        $detail['TAX_EXP_DATE'] = $taxDate;
        $detail['TAX_EXPIRY_STATUS'] = VehicleExpiryPolicy::evaluate($row['TAX_EXP_DATE'] ?? null);
        $detail['CUSTOMER_SHORT_NAME'] = $customer['SHORT_NAME'] ?? null;
        $detail['CUSTOMER_FULL_NAME'] = $customer['FULL_NAME'] ?? null;
        $detail['DOCUMENTS'] = [
            'registration' => (bool) $row['HAS_REGISTRATION_DOCUMENT'],
            'checkup' => (bool) $row['HAS_CHECKUP_DOCUMENT'],
            'insurance' => (bool) $row['HAS_INSURANCE_DOCUMENT'],
            'act' => (bool) $row['HAS_ACT_DOCUMENT'],
            'tax' => (bool) $row['HAS_TAX_DOCUMENT'],
        ];
        return $detail;
    }

    /** @return array{total: int, data: array<int, array<string, mixed>>} */
    public function search(array $filters, int $page, int $limit, ?DateTimeImmutable $today = null): array
    {
        if ($page < 1 || $limit < 1 || $limit > 1000 || $page > intdiv(PHP_INT_MAX, $limit) + 1) {
            throw new InvalidArgumentException('Pagination values are invalid.');
        }
        $today = ($today ?? VehicleExpiryPolicy::today())->setTimezone(new DateTimeZone(VehicleExpiryPolicy::TIMEZONE));
        $parameters = [];
        [$where, $parameters] = $this->buildWhere($filters, $today, $parameters);
        $count = $this->vehicleConnection->prepare(
            'SELECT COUNT(*) FROM kpattgroup_admin.vehicles_data v ' . $where
        );
        $this->bind($count, $parameters);
        $count->execute();
        $total = (int) $count->fetchColumn();

        $offset = ($page - 1) * $limit;
        if ($offset < 0 || $offset > PHP_INT_MAX - $limit) {
            throw new InvalidArgumentException('Pagination values are invalid.');
        }
        $sql = 'SELECT v.ID, v.VH_CODE, v.VH_TYPE, v.VH_REGIS_PLATE, v.VH_REGIS_PROVINCE, ' .
            VehicleExpiryPolicy::sqlNormalizedDate() . ' AS TAX_EXP_DATE, v.ACT_EXP_DATE, v.INRC_EXP_DATE, ' .
            "NULLIF(TRIM(v.VH_GPS), '') AS VH_GPS, v.OWNER_NAME, v.DRIVER_NAME, v.M_CUSTOMER, v.UDATE, " .
            "CASE WHEN v.VH_REGIS_FILENAME IS NOT NULL AND TRIM(v.VH_REGIS_FILENAME) <> '' THEN 1 ELSE 0 END AS HAS_REGISTRATION_DOCUMENT, " .
            "CASE WHEN v.INRC_FILENAME IS NOT NULL AND TRIM(v.INRC_FILENAME) <> '' THEN 1 ELSE 0 END AS HAS_INSURANCE_DOCUMENT, " .
            "CASE WHEN v.ACT_FILENAME IS NOT NULL AND TRIM(v.ACT_FILENAME) <> '' THEN 1 ELSE 0 END AS HAS_ACT_DOCUMENT, " .
            "CASE WHEN v.TAX_FILENAME IS NOT NULL AND TRIM(v.TAX_FILENAME) <> '' THEN 1 ELSE 0 END AS HAS_TAX_DOCUMENT " .
            'FROM kpattgroup_admin.vehicles_data v ' . $where . ' ORDER BY v.ID ASC LIMIT :vehicle_limit OFFSET :vehicle_offset';
        $statement = $this->vehicleConnection->prepare($sql);
        $this->bind($statement, $parameters);
        $statement->bindValue(':vehicle_limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':vehicle_offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $codes = [];
        foreach ($rows as $row) {
            if (is_string($row['M_CUSTOMER'] ?? null)) {
                $codes[] = $row['M_CUSTOMER'];
            }
        }
        $customerNames = $this->customerLookup->shortNames($codes);
        $data = [];
        foreach ($rows as $row) {
            $owner = $row['OWNER_NAME'] === null ? null : (string) $row['OWNER_NAME'];
            $customerCode = $row['M_CUSTOMER'] === null ? null : (string) $row['M_CUSTOMER'];
            $status = VehicleExpiryPolicy::evaluate($row['TAX_EXP_DATE'] ?? null, $today);
            $data[] = [
                'ID' => (int) $row['ID'],
                'VH_CODE' => $this->nullableString($row['VH_CODE'] ?? null),
                'VH_TYPE' => $this->nullableString($row['VH_TYPE'] ?? null),
                'VH_REGIS_PLATE' => $this->nullableString($row['VH_REGIS_PLATE'] ?? null),
                'VH_REGIS_PROVINCE' => $this->nullableString($row['VH_REGIS_PROVINCE'] ?? null),
                'TAX_EXP_DATE' => VehicleExpiryPolicy::normalizeDate($row['TAX_EXP_DATE'] ?? null),
                'ACT_EXP_DATE' => VehicleExpiryPolicy::normalizeDate($row['ACT_EXP_DATE'] ?? null),
                'INRC_EXP_DATE' => VehicleExpiryPolicy::normalizeDate($row['INRC_EXP_DATE'] ?? null),
                'TAX_EXPIRY_STATUS' => $status,
                'VH_GPS' => $this->nullableString($row['VH_GPS'] ?? null),
                'OWNER_NAME' => $owner,
                'OWNER_CATEGORY' => $this->ownerCategory($owner),
                'DRIVER_NAME' => $this->nullableString($row['DRIVER_NAME'] ?? null),
                'CUSTOMER_SHORT_NAME' => $customerCode === null || trim($customerCode) === ''
                    ? null
                    : ($customerNames[$customerCode] ?? null),
                'UDATE' => $this->nullableString($row['UDATE'] ?? null),
                'DOCUMENTS' => [
                    'registration' => (bool) $row['HAS_REGISTRATION_DOCUMENT'],
                    'insurance' => (bool) $row['HAS_INSURANCE_DOCUMENT'],
                    'act' => (bool) $row['HAS_ACT_DOCUMENT'],
                    'tax' => (bool) $row['HAS_TAX_DOCUMENT'],
                ],
            ];
        }
        return ['total' => $total, 'data' => $data];
    }

    /** Dynamic metadata is limited to the approved all-record vehicle scope. */
    public function filters(): array
    {
        $customerStatement = $this->vehicleConnection->prepare(
            "SELECT DISTINCT M_CUSTOMER FROM kpattgroup_admin.vehicles_data " .
            "WHERE M_CUSTOMER IS NOT NULL AND TRIM(M_CUSTOMER) <> '' ORDER BY M_CUSTOMER"
        );
        $customerStatement->execute();
        $customerCodes = array_map('strval', $customerStatement->fetchAll(PDO::FETCH_COLUMN));
        $customerNames = $this->customerLookup->shortNames($customerCodes);
        $customers = [];
        foreach ($customerCodes as $code) {
            $customers[] = ['value' => $code, 'label' => $customerNames[$code] ?? null];
        }

        $gpsStatement = $this->vehicleConnection->prepare(
            "SELECT DISTINCT NULLIF(TRIM(VH_GPS), '') AS GPS_VALUE " .
            'FROM kpattgroup_admin.vehicles_data ORDER BY GPS_VALUE'
        );
        $gpsStatement->execute();
        $gpsValues = $gpsStatement->fetchAll(PDO::FETCH_COLUMN);
        $hasMissingGps = in_array(null, $gpsValues, true);
        $gps = [];
        foreach ($gpsValues as $value) {
            if ($value !== null) {
                $gps[] = ['value' => (string) $value, 'label' => (string) $value];
            }
        }
        if ($hasMissingGps) {
            $gps[] = ['value' => self::MISSING_GPS_FILTER, 'label' => null, 'missing' => true];
        }

        return [
            'customer' => ['all' => self::ALL_FILTER, 'options' => $customers],
            'gps' => ['all' => self::ALL_FILTER, 'missing' => self::MISSING_GPS_FILTER, 'options' => $gps],
            'tax_status' => [
                'all' => self::ALL_FILTER,
                'options' => [
                    ['value' => 'MISSING', 'label' => 'Missing'],
                    ['value' => 'EXPIRED', 'label' => 'Expired'],
                    ['value' => '1_WEEK', 'label' => 'Expiring today through 7 days'],
                    ['value' => '30_DAYS', 'label' => 'Expiring in 8 through 30 days'],
                    ['value' => 'VALID', 'label' => 'Valid for more than 30 days'],
                ],
            ],
            'owner' => [
                'all' => self::ALL_FILTER,
                'options' => [
                    ['value' => 'COMPANY', 'label' => self::COMPANY_OWNER],
                    ['value' => 'OTHER', 'label' => self::OTHER_OWNER],
                ],
            ],
        ];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function buildWhere(array $filters, DateTimeImmutable $today, array &$parameters): array
    {
        $conditions = [];
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $escaped = strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $keywordConditions = [];
            foreach (['VH_CODE', 'VH_REGIS_PLATE', 'DRIVER_NAME', 'OWNER_NAME'] as $index => $field) {
                $name = ':keyword_' . $index;
                $keywordConditions[] = "v.{$field} LIKE {$name} ESCAPE '!'";
                $parameters[$name] = '%' . $escaped . '%';
            }
            $conditions[] = '(' . implode(' OR ', $keywordConditions) . ')';
        }

        $customer = (string) ($filters['customer'] ?? self::ALL_FILTER);
        if ($customer !== self::ALL_FILTER) {
            $conditions[] = 'v.M_CUSTOMER = :vehicle_customer';
            $parameters[':vehicle_customer'] = $customer;
        }

        $gps = (string) ($filters['gps'] ?? self::ALL_FILTER);
        if ($gps === self::MISSING_GPS_FILTER) {
            $conditions[] = "NULLIF(TRIM(v.VH_GPS), '') IS NULL";
        } elseif ($gps !== self::ALL_FILTER) {
            $conditions[] = "NULLIF(TRIM(v.VH_GPS), '') = :vehicle_gps";
            $parameters[':vehicle_gps'] = $gps;
        }

        $owner = (string) ($filters['owner'] ?? self::ALL_FILTER);
        if ($owner === 'COMPANY') {
            $conditions[] = 'TRIM(COALESCE(v.OWNER_NAME, \'\')) = :company_owner';
            $parameters[':company_owner'] = self::COMPANY_OWNER;
        } elseif ($owner === 'OTHER') {
            $conditions[] = 'TRIM(COALESCE(v.OWNER_NAME, \'\')) <> :other_owner_exclusion';
            $parameters[':other_owner_exclusion'] = self::COMPANY_OWNER;
        }

        $taxStatus = (string) ($filters['tax_status'] ?? self::ALL_FILTER);
        if ($taxStatus !== self::ALL_FILTER) {
            $normalized = VehicleExpiryPolicy::sqlNormalizedDate();
            if ($taxStatus === 'MISSING') {
                $conditions[] = "({$normalized}) IS NULL";
            } else {
                $dateDiff = '(DATEDIFF((' . $normalized . '), :tax_today_' . count($parameters) . '))';
                $parameters[':tax_today_' . count($parameters)] = $today->format('Y-m-d');
                if ($taxStatus === 'EXPIRED') {
                    $conditions[] = "({$normalized}) IS NOT NULL AND {$dateDiff} < 0";
                } elseif ($taxStatus === '1_WEEK') {
                    $conditions[] = "({$normalized}) IS NOT NULL AND {$dateDiff} BETWEEN 0 AND 7";
                } elseif ($taxStatus === '30_DAYS') {
                    $conditions[] = "({$normalized}) IS NOT NULL AND {$dateDiff} BETWEEN 8 AND 30";
                } elseif ($taxStatus === 'VALID') {
                    $conditions[] = "({$normalized}) IS NOT NULL AND {$dateDiff} > 30";
                }
            }
        }
        return ['WHERE ' . ($conditions === [] ? '1 = 1' : implode(' AND ', $conditions)), $parameters];
    }

    /** Compile the exact search predicates for other read-only Vehicle operations. */
    public function whereForFilters(array $filters, ?DateTimeImmutable $today = null): array
    {
        $parameters = [];
        return $this->buildWhere(
            $filters,
            ($today ?? VehicleExpiryPolicy::today())->setTimezone(new DateTimeZone(VehicleExpiryPolicy::TIMEZONE)),
            $parameters
        );
    }

    private function bind(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, PDO::PARAM_STR);
        }
    }

    private function ownerCategory(?string $owner): string
    {
        return $owner !== null && trim($owner) === self::COMPANY_OWNER ? 'COMPANY' : 'OTHER';
    }

    private function nullableString($value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
