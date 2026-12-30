<?php

declare(strict_types=1);

require_once __DIR__ . '/TripManagement.php';

/**
 * "ยืนยันรอบบิล" on "สรุปเที่ยววิ่ง" (OPERATION CONTROL, 2026-12-24): one billing cycle of a factory, person by person.
 * Within 3 days after the cycle's last day each driver confirms their number of trips in the KPN DRIVER app; OP sees
 * who did, and confirms the forgotten rounds for them, many at a time. KPN DRIVER keeps the data and does the counting;
 * this Backend checks the request and passes on only the fields the page needs (no phone, no LINE id, no GPS).
 */
final class TripBilling
{
    /** KPN DRIVER takes at most 100 rounds per call. */
    public const MAX_ROUNDS = 100;

    /** Body of POST /api/trip/confirm-many: 100 rounds + a 255-character reason + OP's saved signature (2026-12-30). */
    public const MAX_BODY_BYTES = 32768 + UserSignatureRequest::MAX_BODY_BYTES;

    private const CYCLE_STATES = ['running', 'open', 'closed'];
    private const PERSON_STATES = ['confirmed', 'changed', 'running', 'waiting', 'missed', 'other_factory', 'not_in_app', 'no_driver', 'none'];
    private const TRIP_STATUSES = ['confirmed', 'missed', 'pending', 'unlocked', 'cut'];

    /**
     * The first day of the cycle to show · null = KPN DRIVER picks it.
     *
     * @param mixed $value
     */
    public static function start($value): ?string
    {
        return $value === null || $value === '' ? null : TripManagement::date($value);
    }

    /**
     * Body of POST /api/trip/confirm-many: one factory, one required reason, 1–100 rounds.
     *
     * @param mixed $body decoded JSON
     * @return array{company: string, reason: string, rounds: list<array{date: string, busNo: string, roundTime: string, direction: string}>}
     */
    public static function confirmRequest($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), ['company', 'reason', 'rounds'])) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $list = $body['rounds'] ?? null;
        if (!is_array($list) || $list === [] || array_keys($list) !== range(0, count($list) - 1) || count($list) > self::MAX_ROUNDS) {
            throw new InvalidArgumentException('Choose 1 to ' . self::MAX_ROUNDS . ' rounds.');
        }
        $company = TripManagement::company($body['company'] ?? null);
        $reason = '';
        $rounds = [];
        foreach ($list as $round) {
            if (!is_array($round) || array_diff(array_keys($round), ['date', 'busNo', 'roundTime', 'direction'])) {
                throw new InvalidArgumentException('Invalid round.');
            }
            // the same rules as confirming one round
            $request = TripManagement::actionRequest($round + ['company' => $company, 'reason' => $body['reason'] ?? null]);
            $reason = $request['reason'];
            $rounds[] = ['date' => $request['date'], 'busNo' => $request['busNo'], 'roundTime' => $request['roundTime'], 'direction' => $request['direction']];
        }

        return ['company' => $company, 'reason' => $reason, 'rounds' => $rounds];
    }

    /**
     * KPN DRIVER's answer to POST /trips/op-confirm-many → the page's data: how many were confirmed, and the error code
     * of each round that was not.
     *
     * @param array<mixed> $data
     * @return array{confirmed: int, failed: list<array{date: string|null, busNo: string|null, roundTime: string|null, direction: string|null, code: string}>}
     */
    public static function confirmResult(array $data): array
    {
        if (!is_int($data['confirmed'] ?? null) || !is_array($data['results'] ?? null)) {
            throw new UnexpectedValueException('Invalid confirm answer.');
        }
        $failed = [];
        foreach ($data['results'] as $result) {
            if (!is_array($result) || ($result['error'] ?? null) === null) {
                continue;
            }
            $failed[] = [
                'date' => self::text($result, 'date'),
                'busNo' => self::text($result, 'busNo'),
                'roundTime' => self::text($result, 'roundTime'),
                'direction' => self::text($result, 'direction'),
                'code' => TripManagement::actionErrorCode($result['error']),
            ];
        }

        return ['confirmed' => $data['confirmed'], 'failed' => $failed];
    }

    /**
     * KPN DRIVER's /billing answer → the page's data.
     *
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    public static function page(array $data): array
    {
        $cycle = self::cycle($data['cycle'] ?? null);
        if ($cycle === null || !is_array($data['cycles'] ?? null) || !is_array($data['drivers'] ?? null)) {
            throw new UnexpectedValueException('Invalid billing answer.');
        }
        $extra = is_array($data['extra'] ?? null) ? $data['extra'] : [];

        return [
            'today' => self::text($data, 'today'),
            // calendar = the factory has no cut-off days in the queue system: calendar months
            'source' => ($data['source'] ?? null) === 'factory' ? 'factory' : 'calendar',
            // false = the cut-off days can't be read right now: the months shown may not be the factory's cycles
            'available' => ($data['available'] ?? null) === true,
            'cycles' => array_values(array_filter(array_map([self::class, 'cycle'], $data['cycles']))),
            'cycle' => $cycle,
            'drivers' => array_values(array_filter(array_map([self::class, 'driver'], $data['drivers']))),
            // extra vehicles (รถเสริม) have no employee: only their totals
            'extra' => ['received' => self::number($extra, 'received'), 'counted' => self::number($extra, 'counted')],
        ];
    }

    /**
     * @param mixed $value
     * @return array{start: string, end: string, until: string, state: string, editable: bool}|null
     */
    private static function cycle($value): ?array
    {
        if (!is_array($value) || !in_array($value['state'] ?? null, self::CYCLE_STATES, true)) {
            return null;
        }
        try {
            $days = ['start' => TripManagement::date($value['start'] ?? null), 'end' => TripManagement::date($value['end'] ?? null), 'until' => TripManagement::date($value['until'] ?? null)];
        } catch (InvalidArgumentException $exception) {
            return null;
        }

        return $days + ['state' => $value['state'], 'editable' => ($value['editable'] ?? false) === true];
    }

    /**
     * @param mixed $row
     * @return array<string, mixed>|null
     */
    private static function driver($row): ?array
    {
        if (!is_array($row) || !in_array($row['state'] ?? null, self::PERSON_STATES, true)) {
            return null;
        }
        $confirmed = is_array($row['confirmed'] ?? null) ? $row['confirmed'] : null;

        return [
            'name' => self::text($row, 'name'),
            'employeeCode' => self::text($row, 'employeeCode'),
            'busNos' => array_values(array_filter(is_array($row['busNos'] ?? null) ? $row['busNos'] : [], 'is_string')),
            'received' => self::number($row, 'received'),
            'counted' => self::number($row, 'counted'),
            'unconfirmed' => self::number($row, 'unconfirmed'),
            'state' => $row['state'],
            'confirmed' => $confirmed === null ? null : [
                'count' => self::number($confirmed, 'count'), 'at' => self::text($confirmed, 'at'),
                // the driver's finger signature on the cycle (2026-12-30) · null = confirmed before signing was asked
                'signature' => TripSignatures::shown($confirmed['signature'] ?? null),
            ],
            // the driver's number covers every factory they drove for
            'appCount' => is_int($row['appCount'] ?? null) ? $row['appCount'] : null,
            'confirmsAt' => self::text($row, 'confirmsAt'),
            'trips' => array_values(array_filter(array_map([self::class, 'trip'], is_array($row['trips'] ?? null) ? $row['trips'] : []))),
        ];
    }

    /**
     * @param mixed $row
     * @return array<string, string|null>|null
     */
    private static function trip($row): ?array
    {
        if (!is_array($row) || !in_array($row['status'] ?? null, self::TRIP_STATUSES, true)) {
            return null;
        }
        $direction = $row['direction'] ?? null;
        $trip = [
            'date' => self::text($row, 'date'),
            'shiftDate' => self::text($row, 'shiftDate'),
            'busNo' => self::text($row, 'busNo'),
            'roundTime' => self::text($row, 'roundTime'),
            'direction' => $direction,
            'route' => self::text($row, 'route'),
            'status' => $row['status'],
            'by' => in_array($row['by'] ?? null, ['driver', 'op'], true) ? $row['by'] : null,
        ];

        return $trip['date'] === null || $trip['busNo'] === null || $trip['roundTime'] === null || ($direction !== 'in' && $direction !== 'out') ? null : $trip;
    }

    /** @param array<mixed> $row */
    private static function number(array $row, string $key): int
    {
        return is_int($row[$key] ?? null) ? $row[$key] : 0;
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
