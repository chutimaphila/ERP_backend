<?php

declare(strict_types=1);

require_once __DIR__ . '/TripManagement.php';
require_once __DIR__ . '/TripExtraSlips.php';

/**
 * "ลิงก์รถเสริม" (OPERATION CONTROL, 2026-12-22): an extra vehicle (รถเสริม) is driven by an outside driver with no
 * employee code and no LINE. OP makes a link + 3-digit code for one vehicle's day and sends both to the driver; the
 * driver opens the link on any phone, types the code and presses "ยืนยันวิ่งแล้ว" on each round. KPN DRIVER keeps the
 * links, the codes and the rounds (docs/trip-management-api.md); this Backend checks the request and the factory scope,
 * forwards it with the server-side token and passes on only the fields the page needs.
 *
 * The code lets anyone holding the link confirm the vehicle's rounds, so it is shown only to a user who may confirm
 * rounds (trip.confirm) of that factory, and only through POST (Origin + CSRF).
 */
final class TripExtraLinks
{
    private const STATUSES = ['upcoming', 'open', 'confirmed', 'missed', 'cut'];
    private const STATES = ['active', 'locked', 'revoked', 'expired'];

    /** KPN DRIVER message → [HTTP status, error code] for the page */
    private const ERRORS = [
        'not_found' => [404, 'EXTRA_NOT_FOUND'],
        'too_old' => [422, 'EXTRA_TOO_OLD'],
        'revoked' => [409, 'EXTRA_LINK_REVOKED'],
    ];

    /**
     * The body of POST /api/trip/extra-link: one vehicle's day, and optionally the driver's name and plate (shown to
     * the driver and on the trip pages).
     *
     * @param mixed $body decoded JSON
     * @return array{company: string, date: string, busNo: string, driverName: string|null, plate: string|null}
     */
    public static function createRequest($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), ['company', 'date', 'busNo', 'driverName', 'plate'])) {
            throw new InvalidArgumentException('Invalid request body.');
        }

        return [
            'company' => TripManagement::company($body['company'] ?? null),
            'date' => TripManagement::date($body['date'] ?? null),
            'busNo' => TripManagement::busNo($body['busNo'] ?? null),
            'driverName' => self::optionalText($body['driverName'] ?? null, 200, 'driver name'),
            'plate' => self::optionalText($body['plate'] ?? null, 30, 'plate'),
        ];
    }

    /**
     * The body of POST /api/trip/extra-link/show and /api/trip/extra-link/revoke.
     *
     * @param mixed $body decoded JSON
     */
    public static function idRequest($body): int
    {
        if (!is_array($body) || array_keys($body) !== ['id']) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $id = $body['id'];
        if (!is_int($id) || $id < 1 || $id > 2147483647) {
            throw new InvalidArgumentException('Invalid link.');
        }

        return $id;
    }

    /**
     * KPN DRIVER's GET /extra-vehicles → the day's extra vehicles for the page.
     *
     * @param mixed $vehicles
     * @return list<array<string, mixed>>
     */
    public static function vehicles($vehicles): array
    {
        if (!is_array($vehicles)) {
            throw new UnexpectedValueException('Invalid extra vehicles answer.');
        }
        $list = [];
        foreach ($vehicles as $vehicle) {
            $busNo = is_array($vehicle) ? self::text($vehicle, 'busNo') : null;
            if ($busNo === null) {
                continue;
            }
            $rounds = [];
            foreach (is_array($vehicle['rounds'] ?? null) ? $vehicle['rounds'] : [] as $round) {
                $status = is_array($round) ? ($round['status'] ?? null) : null;
                $direction = is_array($round) ? ($round['direction'] ?? null) : null;
                if (!in_array($status, self::STATUSES, true) || ($direction !== 'in' && $direction !== 'out')) {
                    continue;
                }
                $rounds[] = [
                    'roundTime' => self::text($round, 'roundTime'),
                    'direction' => $direction,
                    'route' => self::text($round, 'route'),
                    'from' => self::text($round, 'from'),
                    'to' => self::text($round, 'to'),
                    'passengerCount' => self::count($round, 'passengerCount'),
                    'status' => $status,
                    'confirmedAt' => self::text($round, 'confirmedAt'),
                ];
            }
            $list[] = [
                'busNo' => $busNo,
                'extraNo' => TripManagement::extraNo($vehicle['extraNo'] ?? null),
                'passengerCount' => self::count($vehicle, 'passengerCount'),
                'confirmed' => self::count($vehicle, 'confirmed'),
                'total' => self::count($vehicle, 'total'),
                'rounds' => $rounds,
                'link' => self::link($vehicle['link'] ?? null),
                'slip' => TripExtraSlips::mark($vehicle['slip'] ?? null), // ใบส่งบัญชี (2026-12-28)
            ];
        }

        return $list;
    }

    /**
     * A link as the page shows it · null = none. Never the code (only createResult / showResult carry it).
     *
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    public static function link($value): ?array
    {
        if (!is_array($value) || !is_int($value['id'] ?? null)) {
            return null;
        }
        $state = $value['state'] ?? null;

        return [
            'id' => $value['id'],
            'company' => self::text($value, 'company'),
            'date' => self::text($value, 'date'),
            'busNo' => self::text($value, 'busNo'),
            'driverName' => self::text($value, 'driverName'),
            'plate' => self::text($value, 'plate'),
            'state' => in_array($state, self::STATES, true) ? $state : 'expired',
            'validUntil' => self::text($value, 'validUntil'),
            'lastLoginAt' => self::text($value, 'lastLoginAt'),
            'createdBy' => self::text($value, 'createdBy'),
            'createdAt' => self::text($value, 'createdAt'),
            // the driver signed the end of the day through this link (2026-12-30)
            'signed' => ($value['signed'] ?? null) === true,
        ];
    }

    /**
     * KPN DRIVER's answer to POST /extra-vehicles/link or GET /extra-vehicles/link/{id} → [HTTP status, code, data].
     * data = { link, code, url } on success.
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: array|null}
     */
    public static function linkResult(array $answer, string $doneCode): array
    {
        if ($answer['status'] === 200 || $answer['status'] === 201) {
            $link = self::link($answer['data']['link'] ?? null);
            $code = $answer['data']['code'] ?? null;
            $url = $answer['data']['url'] ?? null;
            if ($link === null || !is_string($code) || preg_match('/\A\d{3}\z/', $code) !== 1
                || !is_string($url) || preg_match('#\Ahttps?://#', $url) !== 1) {
                throw new UnexpectedValueException('Invalid link answer.');
            }

            return [200, $doneCode, ['link' => $link, 'code' => $code, 'url' => $url]];
        }
        $message = $answer['data']['message'] ?? null;
        if (is_string($message) && isset(self::ERRORS[$message])) {
            return [self::ERRORS[$message][0], self::ERRORS[$message][1], null];
        }

        return [422, 'INVALID_REQUEST', null];
    }

    /**
     * @param mixed $value
     */
    private static function optionalText($value, int $max, string $what): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Invalid ' . $what . '.');
        }
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value));
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException('The ' . $what . ' is too long.');
        }

        return $value === '' ? null : $value;
    }

    /** @param array<mixed> $row */
    private static function count(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        return is_int($value) && $value >= 0 ? $value : 0;
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
