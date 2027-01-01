<?php

declare(strict_types=1);

require_once __DIR__ . '/TripSignatures.php';

/**
 * "จัดการเที่ยววิ่ง" (OPERATION CONTROL): the rounds of a factory's day with the drivers' scan confirmation, and
 * OP unlocking a round the driver forgot to scan. KPN DRIVER keeps the data; this Backend only checks the request,
 * forwards it with the server-side token and passes on the fields the page needs (no phone, no LINE id; of GPS only the scan's
 * two points: the phone and the vehicle at that moment, 2026-12-16).
 *
 * The rules live in KPN DRIVER (docs/trip-management-api.md): only a missed round, any day back, the driver scans
 * their own card within 24 hours: the person who held the vehicle at the round's time, or, when nobody did, whoever
 * is bound to the vehicle now (2026-12-14).
 *
 * Also (2026-12-14): OP confirms a round for the driver (the phone broke; counted for whoever held the vehicle at the
 * round's time) and OP cuts a round (it ran, but is not counted; can't be undone; the driver sees the reason).
 * Both need a reason and only work for a day in the factory's current billing cycle (KPN DRIVER checks it).
 */
final class TripManagement
{
    /** KPN DRIVER message → [HTTP status, error code] for the page */
    private const UNLOCK_ERRORS = [
        'not_found' => [404, 'TRIP_NOT_FOUND'],
        'too_old' => [422, 'TRIP_TOO_OLD'],
        'already_confirmed' => [409, 'TRIP_ALREADY_CONFIRMED'],
        'still_open' => [409, 'TRIP_STILL_OPEN'],
        'removed_from_plan' => [409, 'TRIP_REMOVED_FROM_PLAN'],
        'no_driver' => [409, 'TRIP_NO_DRIVER'],
        'cut' => [409, 'TRIP_CUT'],
    ];

    /** KPN DRIVER message of POST /trips/op-confirm and /trips/cut → [HTTP status, error code] for the page */
    private const ACTION_ERRORS = [
        'not_found' => [404, 'TRIP_NOT_FOUND'],
        'already_confirmed' => [409, 'TRIP_ALREADY_CONFIRMED'],
        'not_yet' => [409, 'TRIP_NOT_YET'],
        'cut' => [409, 'TRIP_CUT'],
        'removed_from_plan' => [409, 'TRIP_REMOVED_FROM_PLAN'],
        'outside_billing_cycle' => [409, 'TRIP_OUTSIDE_BILLING_CYCLE'],
        // KPN DRIVER couldn't read OP's signature picture (2026-12-30)
        'bad_signature' => [422, 'SIGNATURE_INVALID'],
    ];

    /** statuses OP may confirm for the driver (KPN DRIVER answers not_yet when the scan window hasn't opened) */
    private const CONFIRMABLE = ['missed', 'pending', 'unlocked'];
    private const FLAGS = ['away', 'no_phone_location', 'shared_code'];

    /** @param mixed $value */
    public static function company($value): string
    {
        if (!is_string($value) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9 .,_&()-]{0,99}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid factory.');
        }

        return $value;
    }

    /** @param mixed $value */
    public static function date($value): string
    {
        if (!is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Invalid date.');
        }

        return $value;
    }

    /**
     * The vehicle's number as KPN DRIVER sends it. OP may type a plate in the queue system instead of a bus number
     * ("ฮธ5759", 2026-12-25), so: 1–20 printable characters, no space at either end.
     *
     * @param mixed $value
     */
    public static function busNo($value): string
    {
        if (!is_string($value) || trim($value) !== $value || preg_match('/\A[^\p{C}]{1,20}\z/u', $value) !== 1) {
            throw new InvalidArgumentException('Invalid bus number.');
        }

        return $value;
    }

    /**
     * The number an extra vehicle goes by at its factory, "รถเสริม 1", "รถเสริม 2", … (2026-12-25) · null = not an
     * extra vehicle, or an older KPN DRIVER.
     *
     * @param mixed $value
     */
    public static function extraNo($value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * How rounds are put on days (2026-12-18): `shift` = KPN DRIVER's shift day (an out round before the cut-off,
     * 12:00, belongs to the day before: the night shift that came in at 20:00), `date` = the calendar day of the round.
     * Nothing sent = `date`, as before.
     *
     * @param mixed $value
     */
    public static function by($value): string
    {
        if ($value === null || $value === '') {
            return 'date';
        }
        if ($value !== 'date' && $value !== 'shift') {
            throw new InvalidArgumentException('Invalid count mode.');
        }

        return $value;
    }

    /**
     * The body of POST /api/trip/unlock.
     *
     * @param mixed $body decoded JSON
     * @return array{company: string, date: string, busNo: string, roundTime: string, direction: string, reason: string|null}
     */
    public static function unlockRequest($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), ['company', 'date', 'busNo', 'roundTime', 'direction', 'reason'])) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $busNo = self::busNo($body['busNo'] ?? null);
        $roundTime = $body['roundTime'] ?? null;
        $direction = $body['direction'] ?? null;
        $reason = $body['reason'] ?? null;
        if (!is_string($roundTime) || preg_match('/\A(?:[01]?[0-9]|2[0-3]):[0-5][0-9]\z/', $roundTime) !== 1) {
            throw new InvalidArgumentException('Invalid round time.');
        }
        if ($direction !== 'in' && $direction !== 'out') {
            throw new InvalidArgumentException('Invalid direction.');
        }
        if ($reason !== null) {
            if (!is_string($reason) || preg_match('//u', $reason) !== 1) {
                throw new InvalidArgumentException('Invalid reason.');
            }
            $reason = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $reason));
            if (mb_strlen($reason) > 255) {
                throw new InvalidArgumentException('Reason is too long.');
            }
            $reason = $reason === '' ? null : $reason;
        }

        return [
            'company' => self::company($body['company'] ?? null),
            'date' => self::date($body['date'] ?? null),
            'busNo' => $busNo,
            'roundTime' => $roundTime,
            'direction' => $direction,
            'reason' => $reason,
        ];
    }

    /**
     * The body of POST /api/trip/confirm and /api/trip/cut: the same fields as unlock, with the reason required.
     *
     * @param mixed $body decoded JSON
     * @return array{company: string, date: string, busNo: string, roundTime: string, direction: string, reason: string}
     */
    public static function actionRequest($body): array
    {
        $request = self::unlockRequest($body);
        $reason = $request['reason'];
        if ($reason === null) {
            throw new InvalidArgumentException('Reason is required.');
        }

        return [
            'company' => $request['company'],
            'date' => $request['date'],
            'busNo' => $request['busNo'],
            'roundTime' => $request['roundTime'],
            'direction' => $request['direction'],
            'reason' => $reason,
        ];
    }

    /**
     * Who pressed "ปลดล็อก": the signed-in user's display name (else their id), at most 100 characters.
     *
     * @param array<string, mixed> $sessionUser
     */
    public static function unlockedBy(array $sessionUser): string
    {
        $name = $sessionUser['displayName'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            $name = isset($sessionUser['id']) && is_scalar($sessionUser['id']) ? 'ERP user ' . $sessionUser['id'] : 'ERP user';
        }
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $name));

        return mb_substr($name, 0, 100);
    }

    /**
     * KPN DRIVER's /trips rows → the page's rows (only the fields shown) + canUnlock.
     *
     * @param mixed $trips
     * @return list<array<string, mixed>>
     */
    public static function rows($trips, string $today): array
    {
        if (!is_array($trips)) {
            throw new UnexpectedValueException('Invalid trips answer.');
        }
        $rows = [];
        foreach ($trips as $trip) {
            if (!is_array($trip)) {
                continue;
            }
            $status = self::text($trip, 'status');
            $date = self::text($trip, 'date');
            $driver = self::person($trip['driver'] ?? null);
            $removed = ($trip['removedFromPlan'] ?? false) === true;
            $unlock = is_array($trip['unlock'] ?? null) ? $trip['unlock'] : null;
            $route = is_array($trip['route'] ?? null) ? $trip['route'] : [];
            $rows[] = [
                'date' => $date,
                // the shift day KPN DRIVER puts the round on (2026-12-18); null from an older KPN DRIVER
                'shiftDate' => self::nullableText($trip, 'shiftDate'),
                'busNo' => self::text($trip, 'busNo'),
                'roundTime' => self::text($trip, 'roundTime'),
                'direction' => self::text($trip, 'direction'),
                'route' => self::nullableText($route, 'name') ?? self::nullableText($route, 'code'),
                'passengerCount' => is_int($trip['passengerCount'] ?? null) ? $trip['passengerCount'] : null,
                'out' => self::nullableText($trip, 'out'),
                'arrive' => self::nullableText($trip, 'arrive'),
                'from' => self::nullableText($trip, 'from'),
                'to' => self::nullableText($trip, 'to'),
                'removedFromPlan' => $removed,
                'driver' => $driver,
                'status' => $status,
                'scanUntil' => self::nullableText($trip, 'scanUntil'),
                'confirmedAt' => self::nullableText($trip, 'confirmedAt'),
                'confirmedAtThai' => self::nullableText($trip, 'confirmedAtThai'),
                'confirmedBy' => self::person($trip['confirmedBy'] ?? null),
                'location' => self::location($trip['location'] ?? null),
                // scan warnings from KPN DRIVER (2026-12-15): warn only, the trip still counts
                'flags' => self::flags($trip['flags'] ?? null),
                'unlock' => $unlock === null ? null : [
                    'at' => self::nullableText($unlock, 'at'),
                    'by' => self::nullableText($unlock, 'by'),
                    'until' => self::nullableText($unlock, 'until'),
                    'reason' => self::nullableText($unlock, 'reason'),
                    'active' => ($unlock['active'] ?? false) === true,
                ],
                // OP confirmed it for the driver / OP cut it (2026-12-14)
                'opConfirm' => self::opConfirm($trip['opConfirm'] ?? null),
                'cut' => self::opAction($trip['cut'] ?? null),
                // an extra vehicle (รถเสริม, 2026-12-22): the bus column reads "รถเสริม 2"; its link's driver name / plate
                'extraVehicle' => ($trip['extraVehicle'] ?? false) === true,
                'extraNo' => self::extraNo($trip['extraNo'] ?? null),
                'extraLink' => self::extraLink($trip['extraLink'] ?? null),
                // any missed round of today or before (2026-12-14: no day limit, a round with no driver too)
                'canUnlock' => $status === 'missed' && !$removed && $date !== '' && $date <= $today,
                // KPN DRIVER still refuses a day outside the current billing cycle, or a round before its scan window
                'canConfirm' => in_array($status, self::CONFIRMABLE, true) && !$removed && $date !== '' && $date <= $today,
                'canCut' => $status !== 'cut' && $status !== '' && !$removed && $date !== '' && $date <= $today,
            ];
        }

        return $rows;
    }

    /**
     * KPN DRIVER's answer to POST /trips/unlock → [HTTP status, code, data] for the page.
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: array|null}
     */
    public static function unlockResult(array $answer): array
    {
        if ($answer['status'] === 200 || $answer['status'] === 201) {
            $unlock = is_array($answer['data']['unlock'] ?? null) ? $answer['data']['unlock'] : [];

            return [200, 'TRIP_UNLOCKED', [
                'duplicate' => ($answer['data']['duplicate'] ?? false) === true,
                'until' => self::nullableText($unlock, 'until'),
                'driver' => self::person($answer['data']['driver'] ?? null),
            ]];
        }
        $message = $answer['data']['message'] ?? null;
        if (is_string($message) && isset(self::UNLOCK_ERRORS[$message])) {
            return [self::UNLOCK_ERRORS[$message][0], self::UNLOCK_ERRORS[$message][1], null];
        }

        return [422, 'INVALID_REQUEST', null];
    }

    /**
     * KPN DRIVER's answer to POST /trips/op-confirm → [HTTP status, code, data] for the page.
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: array|null}
     */
    public static function confirmResult(array $answer): array
    {
        if ($answer['status'] === 200 || $answer['status'] === 201) {
            return [200, 'TRIP_CONFIRMED', [
                'opConfirm' => self::opConfirm($answer['data']['opConfirm'] ?? null),
                'driver' => self::person($answer['data']['driver'] ?? null),
                'signature' => TripSignatures::shown($answer['data']['signature'] ?? null),
            ]];
        }

        return self::actionError($answer);
    }

    /**
     * KPN DRIVER's answer to POST /trips/cut → [HTTP status, code, data] for the page.
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: array|null}
     */
    public static function cutResult(array $answer): array
    {
        if ($answer['status'] === 200 || $answer['status'] === 201) {
            return [200, 'TRIP_CUT_DONE', ['cut' => self::opAction($answer['data']['cut'] ?? null)]];
        }

        return self::actionError($answer);
    }

    /**
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: null}
     */
    private static function actionError(array $answer): array
    {
        $message = $answer['data']['message'] ?? null;
        if (is_string($message) && isset(self::ACTION_ERRORS[$message])) {
            return [self::ACTION_ERRORS[$message][0], self::ACTION_ERRORS[$message][1], null];
        }

        return [422, 'INVALID_REQUEST', null];
    }

    /**
     * KPN DRIVER's reason why one of many rounds was not confirmed → our error code (TripBilling, 2026-12-24)
     *
     * @param mixed $message
     */
    public static function actionErrorCode($message): string
    {
        return is_string($message) && isset(self::ACTION_ERRORS[$message]) ? self::ACTION_ERRORS[$message][1] : 'INVALID_REQUEST';
    }

    /**
     * { at, by, reason } of an OP confirmation or cut · null = none
     *
     * @param mixed $value
     * @return array{at: string|null, by: string|null, reason: string|null}|null
     */
    private static function opAction($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        return ['at' => self::nullableText($value, 'at'), 'by' => self::nullableText($value, 'by'), 'reason' => self::nullableText($value, 'reason')];
    }

    /**
     * OP's confirm for the driver + OP's own signature kept with the round (2026-12-30) · signature null = confirmed
     * before signing was asked.
     *
     * @param mixed $value
     */
    private static function opConfirm($value): ?array
    {
        $action = self::opAction($value);

        return $action === null ? null : $action + ['signature' => TripSignatures::shown($value['signature'] ?? null)];
    }

    /**
     * Where the round was scanned: the phone, and the vehicle's GPS at that moment (2026-12-16, for the map in the
     * round's panel). Only these two points of the scan; never a track.
     *
     * @param mixed $value
     * @return array{status: string|null, distanceM: int|null, nearMeters: int|null, phone: array|null, vehicle: array|null}|null
     */
    private static function location($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $phone = self::point($value['phone'] ?? null);
        $vehicle = self::point($value['vehicle'] ?? null);
        $accuracy = is_array($value['phone'] ?? null) ? ($value['phone']['accuracyM'] ?? null) : null;

        return [
            'status' => self::nullableText($value, 'status'),
            'distanceM' => is_int($value['distanceM'] ?? null) ? $value['distanceM'] : null,
            'nearMeters' => is_int($value['nearMeters'] ?? null) ? $value['nearMeters'] : null,
            'phone' => $phone === null ? null : $phone + ['accuracyM' => is_int($accuracy) && $accuracy >= 0 ? $accuracy : null],
            'vehicle' => $vehicle === null ? null : $vehicle + ['at' => self::nullableText($value['vehicle'], 'at')],
        ];
    }

    /**
     * @param mixed $value
     * @return array{lat: float, lng: float}|null
     */
    private static function point($value): ?array
    {
        $lat = is_array($value) ? ($value['lat'] ?? null) : null;
        $lng = is_array($value) ? ($value['lng'] ?? null) : null;
        if (!(is_int($lat) || is_float($lat)) || !(is_int($lng) || is_float($lng))
            || !is_finite((float) $lat) || !is_finite((float) $lng) || abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }

        return ['lat' => (float) $lat, 'lng' => (float) $lng];
    }
    /**
     * KPN DRIVER's scan warnings, known values only: away (more than 300 m from the vehicle), no_phone_location,
     * shared_code (the employee code was used on another LINE account within 7 days).
     *
     * @param mixed $value
     * @return list<string>
     */
    private static function flags($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_intersect(self::FLAGS, array_filter($value, 'is_string')));
    }

    private static function person($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        return ['name' => self::nullableText($value, 'name'), 'employeeCode' => self::nullableText($value, 'employeeCode')];
    }

    /**
     * The link OP made for an extra vehicle's day: who drives it (as OP typed) · null = no link. Never the code.
     *
     * @param mixed $value
     * @return array{id: int, driverName: string|null, plate: string|null}|null
     */
    public static function extraLink($value): ?array
    {
        if (!is_array($value) || !is_int($value['id'] ?? null)) {
            return null;
        }

        return ['id' => $value['id'], 'driverName' => self::nullableText($value, 'driverName'), 'plate' => self::nullableText($value, 'plate')];
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /** @param array<mixed> $row */
    private static function nullableText(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
