<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleExpiryPolicy.php';

final class VehicleFieldValidationException extends InvalidArgumentException {}

/** Validates the explicit JSON contract for partial vehicle updates. */
final class VehicleUpdateValidator
{
    private const FIELDS = [
        'VH_CODE' => ['type' => 'string', 'length' => 15, 'nullable' => false],
        'VH_TYPE' => ['type' => 'string', 'length' => 50, 'nullable' => false],
        'VH_REGIS_DATE' => ['type' => 'date', 'nullable' => true],
        'VH_GPS' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'VH_CHECKUP_DATE' => ['type' => 'date', 'nullable' => true],
        'VH_MIDYEAR_CHECKUP_DATE' => ['type' => 'date', 'nullable' => true],
        'INRC_NAME' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'INRC_POLICY_NO' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'INRC_EXP_DATE' => ['type' => 'date', 'nullable' => true],
        'ACT_NAME' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'ACT_POLICY_NO' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'ACT_EXP_DATE' => ['type' => 'date', 'nullable' => true],
        'TAX_NUMBER' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'TAX_PAY_DATE' => ['type' => 'date', 'nullable' => true],
        'TAX_EXP_DATE' => ['type' => 'date', 'nullable' => true],
        'TAX_REF_NO' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'DRIVER_CODE' => ['type' => 'string', 'length' => 6, 'nullable' => true],
        'DRIVER_CODE_OLD' => ['type' => 'string', 'length' => 100, 'nullable' => true],
        'DRIVER_NAME' => ['type' => 'string', 'length' => 100, 'nullable' => true],
        'OWNER_NAME' => ['type' => 'string', 'length' => 100, 'nullable' => true],
        'OWNER_ADDRESS' => ['type' => 'string', 'length' => 100, 'nullable' => true],
        'OWNER_DISTRICTS' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'OWNER_AMPHURES' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'OWNER_PROVINCES' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'OWNER_ZIPCODE' => ['type' => 'string', 'length' => 10, 'nullable' => true],
        'OWNER_TEL' => ['type' => 'string', 'length' => 50, 'nullable' => true],
        'M_CUSTOMER' => ['type' => 'customer_code', 'length' => 5, 'nullable' => true],
    ];

    private const PROTECTED_FIELDS = [
        'ID', 'VH_REGIS_PLATE', 'VH_REGIS_PROVINCE',
        'VH_REGIS_FILENAME', 'VH_CHECKUP_FILENAME', 'INRC_FILENAME', 'ACT_FILENAME', 'TAX_FILENAME',
        'UDATE', 'CDATE', 'INPUT_BY',
    ];

    /** @return array{id:int,fields:array<string,mixed>} */
    public static function fromJson(string $json): array
    {
        try {
            $payload = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Request body must contain valid JSON.');
        }
        if (!$payload instanceof stdClass) {
            throw new InvalidArgumentException('Request body must be a JSON object.');
        }

        $properties = get_object_vars($payload);
        if (count($properties) !== 2 || !array_key_exists('id', $properties) || !array_key_exists('fields', $properties)) {
            throw new InvalidArgumentException('Request body must contain only id and fields.');
        }
        if (!$properties['fields'] instanceof stdClass) {
            throw new InvalidArgumentException('Fields must be a JSON object.');
        }

        return [
            'id' => self::parseId($properties['id']),
            'fields' => self::validateFields(get_object_vars($properties['fields'])),
        ];
    }

    /** @param mixed $value */
    public static function parseId($value): int
    {
        if (is_int($value)) {
            if ($value > 0) {
                return $value;
            }
            throw new InvalidArgumentException('Vehicle ID must be a positive integer.');
        }
        if (!is_string($value) || preg_match('/\A[0-9]{1,20}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Vehicle ID must be a positive integer.');
        }
        $canonical = ltrim($value, '0');
        if ($canonical === '' || strlen($canonical) > strlen((string) PHP_INT_MAX) ||
            (strlen($canonical) === strlen((string) PHP_INT_MAX) && strcmp($canonical, (string) PHP_INT_MAX) > 0)) {
            throw new InvalidArgumentException('Vehicle ID must be a positive integer.');
        }
        return (int) $canonical;
    }

    /** @return array<string,mixed> */
    public static function validateFields(array $fields): array
    {
        if (($fields['VH_GPS'] ?? null) === '__MISSING__') {
            $fields['VH_GPS'] = null;
        }
        if ($fields === []) {
            throw new VehicleFieldValidationException('At least one editable field is required.');
        }
        foreach ($fields as $field => $value) {
            if (!is_string($field)) {
                throw new VehicleFieldValidationException('Update field name is invalid.');
            }
            if (in_array($field, self::PROTECTED_FIELDS, true)) {
                throw new VehicleFieldValidationException('Field cannot be modified.');
            }
            if (!array_key_exists($field, self::FIELDS)) {
                throw new VehicleFieldValidationException('Update field is not allowed.');
            }

            $rule = self::FIELDS[$field];
            if ($value === null) {
                if (!$rule['nullable']) {
                    throw new VehicleFieldValidationException('Field cannot be null.');
                }
                continue;
            }
            if ($rule['type'] === 'date') {
                if (!is_string($value) || VehicleExpiryPolicy::normalizeDate($value) === null) {
                    throw new VehicleFieldValidationException('Date field must contain a valid SQL date.');
                }
                // normalizeDate quietly converts B.E. years; form input must already be C.E.
                $year = (int) substr($value, 0, 4);
                if ($year < 1900 || $year > 2100) {
                    throw new VehicleFieldValidationException('Use a C.E. year (1900-2100), not B.E.: ' . $field . '.');
                }
                continue;
            }
            if (!is_string($value) || preg_match('//u', $value) !== 1) {
                throw new VehicleFieldValidationException('String field contains an invalid value.');
            }
            if ($rule['type'] === 'customer_code' && trim($value) === '') {
                throw new VehicleFieldValidationException('Customer CODE is required.');
            }
            $matches = [];
            if (preg_match_all('/./us', $value, $matches) === false || count($matches[0]) > $rule['length']) {
                throw new VehicleFieldValidationException('String field exceeds its database length.');
            }
        }
        return $fields;
    }

    /** @return array<string,int> Canonical field names to trusted character lengths. */
    public static function editableFieldLengths(): array
    {
        $lengths = [];
        foreach (self::FIELDS as $field => $rule) {
            if ($rule['type'] === 'string' || $rule['type'] === 'customer_code') {
                $lengths[$field] = $rule['length'];
            }
        }
        return $lengths;
    }

    /** @return list<string> */
    public static function editableDateFields(): array
    {
        $fields = [];
        foreach (self::FIELDS as $field => $rule) {
            if ($rule['type'] === 'date') {
                $fields[] = $field;
            }
        }
        return $fields;
    }
}
