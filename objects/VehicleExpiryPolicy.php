<?php

declare(strict_types=1);

/** Date-only vehicle tax status policy aligned with Frontend Driver Information. */
final class VehicleExpiryPolicy
{
    public const TIMEZONE = 'Asia/Bangkok';

    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone(self::TIMEZONE));
    }

    /** Convert a strict SQL date to Gregorian ISO format; invalid/zero dates are missing. */
    public static function normalizeDate($value): ?string
    {
        if (!is_string($value) || $value === '' || $value === '0000-00-00' ||
            preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $matches) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        if ($year > 2400) {
            $year -= 543;
        }
        if ($year < 1 || $year > 9999) {
            return null;
        }

        $normalized = sprintf('%04d-%s-%s', $year, $matches[2], $matches[3]);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $normalized, new DateTimeZone(self::TIMEZONE));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) ||
            $date->format('Y-m-d') !== $normalized) {
            return null;
        }

        return $normalized;
    }

    /** @return array{code: string, alertLevel: string, daysLeft: ?int} */
    public static function evaluate($value, ?DateTimeImmutable $today = null): array
    {
        $normalized = self::normalizeDate($value);
        if ($normalized === null) {
            return ['code' => 'MISSING', 'alertLevel' => 'MISSING', 'daysLeft' => null];
        }

        $zone = new DateTimeZone(self::TIMEZONE);
        $expiry = new DateTimeImmutable($normalized, $zone);
        $today = ($today ?? self::today())->setTimezone($zone)->setTime(0, 0, 0);
        $days = (int) $today->diff($expiry)->format('%r%a');
        if ($days < 0) {
            return ['code' => 'EXPIRED', 'alertLevel' => 'EXPIRED', 'daysLeft' => $days];
        }
        if ($days <= 7) {
            return ['code' => 'EXPIRING_SOON', 'alertLevel' => '1_WEEK', 'daysLeft' => $days];
        }
        if ($days <= 30) {
            return ['code' => 'EXPIRING_SOON', 'alertLevel' => '30_DAYS', 'daysLeft' => $days];
        }
        return ['code' => 'VALID', 'alertLevel' => 'NONE', 'daysLeft' => $days];
    }

    public static function sqlNormalizedDate(string $column = 'v.TAX_EXP_DATE'): string
    {
        $year = "(YEAR({$column}) - 543)";
        $normalizedYearIsNotLeap = "(MOD({$year}, 4) <> 0 OR (MOD({$year}, 100) = 0 AND MOD({$year}, 400) <> 0))";
        return "CASE WHEN {$column} IS NULL OR CAST({$column} AS CHAR) = '0000-00-00' THEN NULL " .
            "WHEN YEAR({$column}) > 2400 AND YEAR({$column}) - 543 < 1 THEN NULL " .
            "WHEN YEAR({$column}) > 2400 AND MONTH({$column}) = 2 AND DAYOFMONTH({$column}) = 29 AND {$normalizedYearIsNotLeap} THEN NULL " .
            "WHEN YEAR({$column}) > 2400 THEN DATE_SUB({$column}, INTERVAL 543 YEAR) " .
            "ELSE {$column} END";
    }
}
