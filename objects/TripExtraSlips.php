<?php

declare(strict_types=1);

require_once __DIR__ . '/TripManagement.php';
require_once __DIR__ . '/TripExtraDrivers.php';

/**
 * "ใบส่งบัญชี" on the page ลิงก์รถเสริม (2026-12-28): OP types where to pay the outside driver of an extra vehicle and
 * prints the slip to hand to accounting. One slip per vehicle per day, kept by KPN DRIVER (the account number is encrypted
 * there); this Backend checks the request and the factory scope and forwards it with the server-side token.
 */
final class TripExtraSlips
{
    public const MAX_BODY_BYTES = 4096;

    private const DAY = ['company', 'date', 'busNo'];
    private const ACCOUNT = ['bank', 'accountNumber', 'accountName', 'phone'];
    /** 2026-12-30: the bank's branch code, the saved driver OP picked, and "attach that driver's bank book page" */
    private const EXTRA = ['branchCode', 'driverId', 'useBankBook'];

    /** KPN DRIVER message → [HTTP status, error code] for the page */
    private const ERRORS = [
        'not_found' => [404, 'EXTRA_SLIP_NOT_FOUND'],
        'no_trips' => [409, 'EXTRA_SLIP_NO_TRIPS'],
    ];

    /**
     * @param mixed $body decoded JSON
     * @return array{company: string, date: string, busNo: string}
     */
    public static function showRequest($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), self::DAY)) {
            throw new InvalidArgumentException('Invalid request body.');
        }

        return [
            'company' => TripManagement::company($body['company'] ?? null),
            'date' => TripManagement::date($body['date'] ?? null),
            'busNo' => TripManagement::busNo($body['busNo'] ?? null),
        ];
    }

    /**
     * @param mixed $body decoded JSON
     * @return array{company: string, date: string, busNo: string, bank: string, accountNumber: string, accountName: string, phone: string|null,
     *     branchCode: string|null, driverId: int|null, useBankBook: bool}
     */
    public static function saveRequest($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), array_merge(self::DAY, self::ACCOUNT, self::EXTRA))) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $day = self::showRequest(array_intersect_key($body, array_flip(self::DAY)));
        $phone = $body['phone'] ?? null;
        $branch = $body['branchCode'] ?? null;
        $driverId = $body['driverId'] ?? null;
        $useBankBook = $body['useBankBook'] ?? false;
        if ($driverId !== null && (!is_int($driverId) || $driverId < 1)) {
            throw new InvalidArgumentException('Invalid driver.');
        }
        if (!is_bool($useBankBook)) {
            throw new InvalidArgumentException('Invalid bank book choice.');
        }

        return $day + [
            'bank' => self::requiredText($body['bank'] ?? null, 50, 'bank'), // KPN DRIVER checks it against its list
            'accountNumber' => self::digits($body['accountNumber'] ?? null, '/\A\d{10,15}\z/', 'account number'),
            'accountName' => self::requiredText($body['accountName'] ?? null, 200, 'account name'),
            'phone' => $phone === null || $phone === '' ? null : self::digits($phone, '/\A0\d{8,9}\z/', 'phone number'),
            'branchCode' => $branch === null || $branch === '' ? null : self::digits($branch, '/\A\d{1,10}\z/', 'branch code'),
            'driverId' => $driverId,
            'useBankBook' => $useBankBook,
        ];
    }

    /**
     * That a slip was made, for the day's list · null = none, or an older KPN DRIVER. Never the account.
     *
     * @param mixed $value
     * @return array{tripCount: int, by: string|null, at: string|null}|null
     */
    public static function mark($value): ?array
    {
        if (!is_array($value) || !is_int($value['tripCount'] ?? null) || $value['tripCount'] < 1) {
            return null;
        }

        return ['tripCount' => $value['tripCount'], 'by' => self::text($value, 'by'), 'at' => self::text($value, 'at')];
    }

    /**
     * KPN DRIVER's answer → [HTTP status, error code, slip, saved driver (only after a save, 2026-12-30)].
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null}
     */
    public static function result(array $answer): array
    {
        if ($answer['status'] === 200) {
            $slip = $answer['data']['slip'] ?? null;
            $mark = self::mark($slip);
            $account = $mark === null ? null : self::text($slip, 'accountNumber');
            if ($account === null || self::text($slip, 'bank') === null || self::text($slip, 'accountName') === null) {
                throw new UnexpectedValueException('Invalid slip answer.');
            }

            return [200, '', [
                'company' => self::text($slip, 'company'),
                'date' => self::text($slip, 'date'),
                'busNo' => self::text($slip, 'busNo'),
                'bank' => self::text($slip, 'bank'),
                'accountNumber' => $account,
                'accountName' => self::text($slip, 'accountName'),
                'phone' => self::text($slip, 'phone'),
                'branchCode' => self::text($slip, 'branchCode'),
                'files' => TripExtraDrivers::files($slip['files'] ?? null),
                // the outside driver's end-of-day signature (2026-12-30) · null = not signed yet
                'signature' => TripSignatures::shown($slip['signature'] ?? null),
            ] + $mark, TripExtraDrivers::driver($answer['data']['driver'] ?? null)];
        }
        $message = $answer['data']['message'] ?? null;
        $error = is_string($message) ? (self::ERRORS[$message] ?? null) : null;

        return $error === null ? [422, 'INVALID_REQUEST', null, null] : [$error[0], $error[1], null, null];
    }

    /** @param mixed $value */
    private static function digits($value, string $pattern, string $what): string
    {
        $value = is_string($value) ? (string) preg_replace('/[\s-]+/', '', $value) : '';
        if (preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException('Invalid ' . $what . '.');
        }

        return $value;
    }

    /** @param mixed $value */
    private static function requiredText($value, int $max, string $what): string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Invalid ' . $what . '.');
        }
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value));
        if ($value === '' || mb_strlen($value) > $max) {
            throw new InvalidArgumentException('Invalid ' . $what . '.');
        }

        return $value;
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
