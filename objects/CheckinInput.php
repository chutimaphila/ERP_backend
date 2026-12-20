<?php

declare(strict_types=1);

/** Validates check-in request bodies (docs/checkin-api.md). Throws InvalidArgumentException with a client-safe message. */
final class CheckinInput
{
    public const AUDIENCES = ['staff', 'driver', 'all'];
    private const MAX_FACTORIES = 100;

    /**
     * { title, sessionDate, location?, remarks?, audience: staff|driver|all, customerCodes?: [] }
     * customerCodes only filters drivers; empty or missing = every factory.
     * @param mixed $body
     * @return array{title:string, sessionDate:string, location:?string, remarks:?string, audience:string, customerCodes:list<string>}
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
        return [
            'title' => self::requiredText($body['title'] ?? null, 'title', 255),
            'sessionDate' => self::date($body['sessionDate'] ?? null),
            'location' => self::optionalText($body['location'] ?? null, 'location', 255),
            'remarks' => self::optionalText($body['remarks'] ?? null, 'remarks', 2000),
            'audience' => $audience,
            // staff have no factory, so the filter is meaningless without drivers
            'customerCodes' => $audience === 'staff' ? [] : array_keys($clean),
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

    /** @param mixed $value */
    public static function flag($value, string $field): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException("{$field} must be true or false.");
        }
        return $value;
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
