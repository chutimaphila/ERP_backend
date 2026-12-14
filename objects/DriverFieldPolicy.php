<?php

declare(strict_types=1);

require_once __DIR__ . '/Permission.php';

final class DriverFieldPolicy
{
    private const SENSITIVE_FIELDS = [
        'ID', 'RFID', 'BDATE', 'IDENNO', 'IDCARD_EXP',
        'ADDRESS', 'DISTRICTS', 'AMPHURES', 'PROVINCES', 'ZIPCODE',
        'BANK_ACCOUNT', 'BANK_NAME', 'BANK_OWNER', 'HEALTHCHECKUP_NAME',
        'CRIMINALRECORD_NAME', 'IDCARD_NAME', 'DRIVINGLICENSE_NAME',
    ];

    private const BANK_FIELDS = ['BANK_ACCOUNT', 'BANK_NAME', 'BANK_OWNER'];

    private const API_FIELDS = [
        'CODE',
        'EMPLOYEE_CODE',
        'TITLE_NAME',
        'FNAME',
        'LNAME',
        'EMPLOYEE_TYPE',
        'POSIT',
        'DRIVER_LC_NO',
        'DRIVER_LC_TYPE',
        'DRIVER_LC_EXP',
        'HEALTHCHECKUP_DATE',
        'REGISTOR',
        'M_CUSTOMER',
        'UDATE',
        'ID',
        'RFID',
        'EnglishTitlename',
        'EnglishFirstname',
        'EnglishLastname',
        'DEPT',
        'BDATE',
        'RESIGN',
        'IDENNO',
        'IDCARD_EXP',
        'TEL',
        'ADDRESS',
        'DISTRICTS',
        'AMPHURES',
        'PROVINCES',
        'ZIPCODE',
        'BANK_ACCOUNT',
        'BANK_NAME',
        'BANK_OWNER',
        'DRIVER_LC_ISSUE',
        'DRIVER_LC_ISSUE_LOCA',
        'HEALTHCHECKUP_NAME',
        'CRIMINALRECORD_NAME',
        'PROFILEIMAGE_NAME',
        'IDCARD_NAME',
        'DRIVINGLICENSE_NAME',
        'CUSTOMER_FULL_NAME',
        'CUSTOMER_SHORT_NAME',
        'vehicles',
    ];

    private const EMPLOYEE_FIELDS = [
        'CODE', 'EMPLOYEE_CODE', 'TITLE_NAME', 'FNAME', 'LNAME',
        'EMPLOYEE_TYPE', 'POSIT', 'DRIVER_LC_NO', 'DRIVER_LC_TYPE',
        'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE', 'REGISTOR', 'M_CUSTOMER', 'UDATE',
        'ID', 'RFID', 'EnglishTitlename', 'EnglishFirstname', 'EnglishLastname',
        'DEPT', 'BDATE', 'RESIGN', 'IDENNO', 'IDCARD_EXP', 'TEL', 'ADDRESS',
        'DISTRICTS', 'AMPHURES', 'PROVINCES', 'ZIPCODE', 'BANK_ACCOUNT',
        'BANK_NAME', 'BANK_OWNER', 'DRIVER_LC_ISSUE', 'DRIVER_LC_ISSUE_LOCA',
        'HEALTHCHECKUP_NAME', 'CRIMINALRECORD_NAME', 'PROFILEIMAGE_NAME',
        'IDCARD_NAME', 'DRIVINGLICENSE_NAME',
    ];

    private const CSV_COLUMNS = [
        'employee_type' => [
            'header' => 'Employee Type',
            'field' => 'EMPLOYEE_TYPE',
        ],
        'employee_code' => [
            'header' => 'Employee Code',
            'field' => 'EMPLOYEE_CODE',
        ],
        'title_name' => [
            'header' => 'Title',
            'field' => 'TITLE_NAME',
        ],
        'firstname' => [
            'header' => 'First Name',
            'field' => 'FNAME',
        ],
        'lastname' => [
            'header' => 'Last Name',
            'field' => 'LNAME',
        ],
        'position' => [
            'header' => 'Position',
            'field' => 'POSIT',
        ],
        'license_number' => [
            'header' => 'Driver License Number',
            'field' => 'DRIVER_LC_NO',
        ],
        'license_type' => [
            'header' => 'Driver License Type',
            'field' => 'DRIVER_LC_TYPE',
        ],
        'license_expiry_date' => [
            'header' => 'Driver License Expiry Date',
            'field' => 'DRIVER_LC_EXP',
        ],
        'healthcheckup_date' => [
            'header' => 'Health Checkup Date',
            'field' => 'HEALTHCHECKUP_DATE',
        ],
        'updated_at' => [
            'header' => 'Updated At',
            'field' => 'UDATE',
        ],
        'customer_full_name' => [
            'header' => 'Customer Name',
            'field' => 'CUSTOMER_FULL_NAME',
        ],
        'customer_short_name' => [
            'header' => 'Customer Short Name',
            'field' => 'CUSTOMER_SHORT_NAME',
        ],
        'vehicle_codes' => [
            'header' => 'Vehicle Codes',
            'field' => 'VH_CODE',
        ],
        'vehicle_registration_plates' => [
            'header' => 'Vehicle Registration Plates',
            'field' => 'VH_REGIS_PLATE',
        ],
        'vehicle_registration_provinces' => [
            'header' => 'Vehicle Registration Provinces',
            'field' => 'VH_REGIS_PROVINCE',
        ],
        'vehicle_types' => [
            'header' => 'Vehicle Types',
            'field' => 'VH_TYPE',
        ],
    ];

    public static function apiFields(): array
    {
        return self::API_FIELDS;
    }

    public static function employeeFields(): array
    {
        return self::EMPLOYEE_FIELDS;
    }

    /** Return the API projection authorized by the Backend-calculated permission list. */
    public static function fieldsForPermissions(array $permissions): array
    {
        if (in_array(Permission::DRIVER_SENSITIVE_READ, $permissions, true)) {
            return self::API_FIELDS;
        }

        $canReadBank = in_array(Permission::DRIVER_BANK_READ, $permissions, true);
        return array_values(array_filter(self::API_FIELDS, static function (string $field) use ($canReadBank): bool {
            return !in_array($field, self::SENSITIVE_FIELDS, true)
                || ($canReadBank && in_array($field, self::BANK_FIELDS, true));
        }));
    }

    public static function csvFields(): array
    {
        return array_values(array_column(self::CSV_COLUMNS, 'field'));
    }

    public static function csvColumns(): array
    {
        return self::CSV_COLUMNS;
    }

    public static function toApiResponse(array $row, array $permissions = []): array
    {
        self::assertCode($row['CODE'] ?? null);
        self::assertEmployeeCode($row['EMPLOYEE_CODE'] ?? null);

        $response = [];
        foreach (self::fieldsForPermissions($permissions) as $field) {
            if ($field === 'CUSTOMER_FULL_NAME' || $field === 'CUSTOMER_SHORT_NAME' || $field === 'vehicles') {
                continue;
            }
            $response[$field] = array_key_exists($field, $row)
                ? $row[$field]
                : null;
        }
        $response['CUSTOMER_FULL_NAME'] = $row['CUSTOMER_FULL_NAME'] ?? null;
        $response['CUSTOMER_SHORT_NAME'] = $row['CUSTOMER_SHORT_NAME'] ?? null;
        $response['vehicles'] = $row['vehicles'] ?? [];

        return $response;
    }

    /** Add document availability flags to protected Driver Detail only. */
    public static function toDetailApiResponse(array $row, array $permissions = []): array
    {
        $response = self::toApiResponse($row, $permissions);
        if (in_array(Permission::DRIVER_SENSITIVE_READ, $permissions, true)) {
            $response['documents'] = [
                'criminalRecord' => [
                    'available' => self::hasDocumentReference($row['CRIMINALRECORD_NAME'] ?? null),
                ],
                'drivingLicense' => [
                    'available' => self::hasDocumentReference($row['DRIVINGLICENSE_NAME'] ?? null),
                ],
            ];
        }
        return $response;
    }

    /** @param mixed $reference */
    private static function hasDocumentReference($reference): bool
    {
        return is_string($reference) && trim($reference) !== '';
    }

    public static function toCsvRow(array $row): array
    {
        self::assertEmployeeCode($row['EMPLOYEE_CODE'] ?? null);

        $csvRow = [];
        foreach (self::csvFields() as $field) {
            if (in_array($field, ['VH_CODE', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE', 'VH_TYPE'], true)) {
                $values = [];
                foreach (($row['vehicles'] ?? []) as $vehicle) {
                    $values[] = $vehicle[$field] ?? null;
                }
                $csvRow[$field] = $values === [] ? null : implode('; ', array_map(
                    static fn($value): string => $value === null ? '' : (string) $value,
                    $values
                ));
            } else {
                $csvRow[$field] = array_key_exists($field, $row) ? $row[$field] : null;
            }
        }

        return $csvRow;
    }

    /** @param mixed $value */
    public static function csvValue($value): string
    {
        $text = $value === null ? '' : (string) $value;
        if (preg_match('/^[\s\x00-\x1F]*[=+\-@]/u', $text) === 1) {
            return "'" . $text;
        }

        return $text;
    }

    /** @param mixed $code */
    private static function assertCode($code): void
    {
        if (!is_string($code)) {
            throw new InvalidArgumentException('Invalid driver identifier.');
        }

        $lookupCode = trim($code);
        if (
            $lookupCode === '' ||
            strlen($lookupCode) > 64 ||
            preg_match('/^[a-zA-Z0-9\-_]+$/', $lookupCode) !== 1
        ) {
            throw new InvalidArgumentException('Invalid driver identifier.');
        }
    }

    /** @param mixed $employeeCode */
    private static function assertEmployeeCode($employeeCode): void
    {
        if (
            !is_string($employeeCode) &&
            !is_int($employeeCode) &&
            !is_float($employeeCode)
        ) {
            throw new InvalidArgumentException('Invalid employee identifier.');
        }

        if (trim((string) $employeeCode) === '') {
            throw new InvalidArgumentException('Invalid employee identifier.');
        }
    }
}
