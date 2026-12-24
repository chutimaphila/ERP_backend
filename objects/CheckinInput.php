<?php

declare(strict_types=1);

/** Validates check-in request bodies (docs/checkin-api.md). Throws InvalidArgumentException with a client-safe message. */
final class CheckinInput
{
    public const AUDIENCES = ['staff', 'driver', 'all'];
    /** EMPLOYEE_TYPE values of drivers: own (KPN) and subcontract (SUB) */
    public const DRIVER_EMPLOYEE_TYPES = ['KPN', 'SUB'];
    /** The ERP's code for "no regular factory" */
    public const NO_FACTORY = '-';
    private const MAX_FACTORIES = 100;

    /**
     * { title, sessionDate, location?, remarks?, audience: staff|driver|all, customerCodes?: [], driverTypes?: [] }
     * customerCodes and driverTypes only filter audience "driver"; "all" is everyone.
     * customerCodes: empty = every factory, "-" = drivers without a regular factory.
     * driverTypes: KPN and/or SUB, both or missing = no type filter (returned as []).
     * @param mixed $body
     * @return array{title:string, sessionDate:string, location:?string, remarks:?string, audience:string, customerCodes:list<string>, driverTypes:list<string>}
     */
    public static function session($body): array
    {
        $body = self::object($body);
        $audience = $body['audience'] ?? null;
        if (!in_array($audience, self::AUDIENCES, true)) {
            throw new InvalidArgumentException('audience must be staff, driver or all.');
        }
        $codes = $body['customerCodes'] ?? [];
        if (!is_array($codes) || count($codes) > self::MAX_FACTORIES) {
            throw new InvalidArgumentException('Invalid customerCodes.');
        }
        $clean = [];
        foreach ($codes as $code) {
            if (!is_string($code) || preg_match('/\A[A-Za-z0-9-]{1,5}\z/', trim($code)) !== 1) {
                throw new InvalidArgumentException('Invalid customerCodes.');
            }
            $clean[trim($code)] = true;
        }
        $types = $body['driverTypes'] ?? self::DRIVER_EMPLOYEE_TYPES;
        if (!is_array($types) || $types === []) {
            throw new InvalidArgumentException('Choose at least one driver type.');
        }
        $chosen = [];
        foreach ($types as $type) {
            if (!in_array($type, self::DRIVER_EMPLOYEE_TYPES, true)) {
                throw new InvalidArgumentException('Invalid driverTypes.');
            }
            $chosen[$type] = true;
        }
        $driversOnly = $audience === 'driver';
        return [
            'title' => self::requiredText($body['title'] ?? null, 'title', 255),
            'sessionDate' => self::date($body['sessionDate'] ?? null),
            'location' => self::optionalText($body['location'] ?? null, 'location', 255),
            'remarks' => self::optionalText($body['remarks'] ?? null, 'remarks', 2000),
            'audience' => $audience,
            // staff have no factory, and "all" means everyone, so filters apply to drivers only
            'customerCodes' => $driversOnly ? array_keys($clean) : [],
            'driverTypes' => $driversOnly && count($chosen) < count(self::DRIVER_EMPLOYEE_TYPES) ? array_keys($chosen) : [],
        ];
    }

    /**
     * Card number as a USB reader types it. Readers and the ERP may differ in leading zeros,
     * so both sides are compared without them.
     * @param mixed $value
     */
    public static function rfid($value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid rfid.');
        }
        $tag = preg_replace('/\s+/', '', $value);
        if (!is_string($tag) || preg_match('/\A[A-Za-z0-9]{1,64}\z/', $tag) !== 1) {
            throw new InvalidArgumentException('Invalid rfid.');
        }
        $tag = ltrim($tag, '0');
        if ($tag === '') {
            throw new InvalidArgumentException('Invalid rfid.');
        }
        return $tag;
    }

    /** @param mixed $value */
    public static function id($value, string $field = 'id'): int
    {
        if (is_string($value) && preg_match('/\A[0-9]{1,10}\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1 || $value > 4294967295) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        return $value;
    }

    /**
     * A list of distinct IDs, e.g. the users a round is shared with; empty is allowed.
     * @param mixed $value
     * @return list<int>
     */
    public static function ids($value, string $field, int $max): array
    {
        if (!is_array($value) || count($value) > $max || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        $ids = [];
        foreach ($value as $item) {
            $ids[self::id($item, $field)] = true;
        }
        return array_keys($ids);
    }

    /** @param mixed $value */
    public static function flag($value, string $field): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException("{$field} must be true or false.");
        }
        return $value;
    }

    /**
     * { title, location? }: the only round fields that may change after creation (names stay fixed).
     * @param mixed $body
     * @return array{title:string, location:?string}
     */
    public static function details($body): array
    {
        $body = self::object($body);
        return [
            'title' => self::requiredText($body['title'] ?? null, 'title', 255),
            'location' => self::optionalText($body['location'] ?? null, 'location', 255),
        ];
    }

    /**
     * Optional remark on a manual tick, e.g. "ลืมบัตร"; blank becomes null.
     * @param mixed $value
     */
    public static function remark($value): ?string
    {
        return self::optionalText($value, 'remark', 255);
    }

    /** @param mixed $value */
    public static function object($value): array
    {
        if (!is_array($value) || ($value !== [] && array_keys($value) === range(0, count($value) - 1))) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function date($value): string
    {
        if (!is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 2000 || (int) $m[1] > 2100) {
            throw new InvalidArgumentException('Invalid sessionDate.'); // Gregorian YYYY-MM-DD only
        }
        return $value;
    }

    /** @param mixed $value */
    private static function requiredText($value, string $field, int $max): string
    {
        $text = self::optionalText($value, $field, $max);
        if ($text === null) {
            throw new InvalidArgumentException("{$field} is required.");
        }
        return $text;
    }

    /** @param mixed $value */
    private static function optionalText($value, string $field, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$field} is too long.");
        }
        return $value === '' ? null : $value;
    }
}
