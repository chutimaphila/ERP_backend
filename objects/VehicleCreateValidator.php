<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleExpiryPolicy.php';

final class VehicleCreateValidationException extends InvalidArgumentException {}

/** Validates the explicit vehicle creation request against the verified Local schema. */
final class VehicleCreateValidator
{
    private const FIELDS = [
        'VH_CODE' => ['type' => 'string', 'length' => 15, 'nullable' => false, 'required' => true],
        'VH_TYPE' => ['type' => 'string', 'length' => 50, 'nullable' => false],
        'VH_REGIS_PLATE' => ['type' => 'string', 'length' => 50, 'nullable' => false, 'required' => true],
        'VH_REGIS_PROVINCE' => ['type' => 'string', 'length' => 50, 'nullable' => false],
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
        'ID', 'UDATE', 'CDATE', 'INPUT_BY',
        'VH_REGIS_FILENAME', 'VH_CHECKUP_FILENAME', 'INRC_FILENAME', 'ACT_FILENAME', 'TAX_FILENAME',
    ];

    /** @return array<string,mixed> */
    public static function fromJson(string $json): array
    {
        try {
            $payload = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Request body must contain valid JSON.');
        }
        if (!$payload instanceof stdClass || count(get_object_vars($payload)) !== 1 || !isset($payload->fields) || !$payload->fields instanceof stdClass) {
            throw new InvalidArgumentException('Request body must contain only a fields object.');
        }
        return self::validateFields(get_object_vars($payload->fields));
    }

    /** @return array<string,mixed> */
    public static function validateFields(array $fields): array
    {
        if (($fields['VH_GPS'] ?? null) === '__MISSING__') {
            $fields['VH_GPS'] = null;
        }
        if ($fields === []) {
            throw new VehicleCreateValidationException('At least one vehicle field is required.');
        }
        foreach (self::FIELDS as $field => $rule) {
            if (!empty($rule['required']) && !array_key_exists($field, $fields)) {
                throw new VehicleCreateValidationException('Required field is missing: ' . $field . '.');
            }
        }
        foreach ($fields as $field => $value) {
            if (!is_string($field)) {
                throw new VehicleCreateValidationException('Field name is invalid.');
            }
            if (in_array($field, self::PROTECTED_FIELDS, true)) {
                throw new VehicleCreateValidationException('Field cannot be supplied.');
            }
            if (!isset(self::FIELDS[$field])) {
                throw new VehicleCreateValidationException('Field is not allowed.');
            }
            $rule = self::FIELDS[$field];
            if ($value === null) {
                if (!$rule['nullable']) {
                    throw new VehicleCreateValidationException('Field cannot be null: ' . $field . '.');
                }
                continue;
            }
            if ($rule['type'] === 'date') {
                if (!is_string($value) || VehicleExpiryPolicy::normalizeDate($value) === null) {
                    throw new VehicleCreateValidationException('Date field must contain a valid SQL date: ' . $field . '.');
                }
                // normalizeDate quietly converts B.E. years; form input must already be C.E.
                $year = (int) substr($value, 0, 4);
                if ($year < 1900 || $year > 2100) {
                    throw new VehicleCreateValidationException('Use a C.E. year (1900-2100), not B.E.: ' . $field . '.');
                }
                continue;
            }
            if (!is_string($value) || preg_match('//u', $value) !== 1) {
                throw new VehicleCreateValidationException('String field contains an invalid value: ' . $field . '.');
            }
            // VH_CODE must be sent but may be blank.
            if (!empty($rule['required']) && $field !== 'VH_CODE' && trim($value) === '') {
                throw new VehicleCreateValidationException('Field cannot be empty: ' . $field . '.');
            }
            if ($field === 'M_CUSTOMER' && trim($value) === '') {
                throw new VehicleCreateValidationException('Customer CODE cannot be empty.');
            }
            preg_match_all('/./us', $value, $characters);
            if (count($characters[0]) > $rule['length']) {
                throw new VehicleCreateValidationException('String field exceeds its database length: ' . $field . '.');
            }
        }
        return $fields;
    }

    /** @return array<string,array{type:string,length?:int,nullable:bool,required?:bool}> */
    public static function fieldRules(): array
    {
        return self::FIELDS;
    }
}
