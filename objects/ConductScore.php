<?php

declare(strict_types=1);

/**
 * "คะแนนความประพฤติ" (OPERATION CONTROL): OP takes points off a driver for an incident, or gives some back.
 * KPN DRIVER keeps the score (docs/conduct-score-api.md): 50 points = the driver's 10, a balance never above 50 or below 0,
 * the driver sees each entry's reason (never who recorded it). This Backend only checks the request, keeps OP to the
 * factories assigned to them, forwards it with the server-side token and passes on the fields the page needs.
 */
final class ConductScore
{
    public const FULL_POINTS = 50;
    public const BATCH = 200;

    private const KINDS = ['deduct', 'add'];

    /** KPN DRIVER message → [HTTP status, error code] for the page */
    private const ERRORS = [
        'not_found' => [404, 'CONDUCT_ENTRY_NOT_FOUND'],
    ];

    /** @param mixed $value */
    public static function employeeCode($value): string
    {
        if (!is_string($value) || preg_match('/\A[A-Za-z0-9-]{2,20}\z/', trim($value)) !== 1) {
            throw new InvalidArgumentException('Invalid employee code.');
        }

        return strtoupper(trim($value));
    }

    /**
     * The body of POST /api/conduct/record. requestId is a random id made by the page once per dialog, so a resend
     * after a network error is counted once (KPN DRIVER answers it as a duplicate).
     *
     * @param mixed $body decoded JSON
     * @return array{employeeCode: string, kind: string, points: int, reason: string, date: string, ref: string}
     */
    public static function recordRequest($body, string $today): array
    {
        if (!is_array($body) || array_diff(array_keys($body), ['employeeCode', 'kind', 'points', 'reason', 'date', 'requestId'])) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $kind = $body['kind'] ?? null;
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Invalid kind.');
        }
        $points = $body['points'] ?? null;
        if (!is_int($points) || $points < 1 || $points > self::FULL_POINTS) {
            throw new InvalidArgumentException('Points must be 1-' . self::FULL_POINTS . '.');
        }
        $reason = $body['reason'] ?? null;
        if (!is_string($reason) || preg_match('//u', $reason) !== 1) {
            throw new InvalidArgumentException('Invalid reason.');
        }
        $reason = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $reason));
        if ($reason === '') {
            throw new InvalidArgumentException('Reason is required.');
        }
        if (mb_strlen($reason) > 255) {
            throw new InvalidArgumentException('Reason is too long.');
        }
        $date = $body['date'] ?? null;
        if (!is_string($date) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Invalid date.');
        }
        if ($date > $today) {
            throw new InvalidArgumentException('The date cannot be in the future.');
        }
        $requestId = $body['requestId'] ?? null;
        if (!is_string($requestId) || preg_match('/\A[a-f0-9]{32}\z/', $requestId) !== 1) {
            throw new InvalidArgumentException('Invalid request id.');
        }

        return [
            'employeeCode' => self::employeeCode($body['employeeCode'] ?? null),
            'kind' => $kind,
            'points' => $points,
            'reason' => $reason,
            'date' => $date,
            'ref' => 'erp-' . $requestId,
        ];
    }

    /**
     * The body of POST /api/conduct/cancel.
     *
     * @param mixed $body decoded JSON
     * @return array{employeeCode: string, ref: string}
     */
    public static function cancelRequest($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), ['employeeCode', 'ref'])) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $ref = $body['ref'] ?? null;
        if (!is_string($ref) || preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/', $ref) !== 1) {
            throw new InvalidArgumentException('Invalid entry.');
        }

        return ['employeeCode' => self::employeeCode($body['employeeCode'] ?? null), 'ref' => $ref];
    }

    /**
     * The page's driver list: the factory's drivers (from the ERP) with their score (from KPN DRIVER; a person with no
     * entry yet has full points). Lowest score first, then by employee code.
     *
     * @param list<array{employeeCode: string, name: string}> $drivers
     * @param list<mixed> $people KPN DRIVER's GET /conduct/scores people (every batch)
     * @return list<array<string, mixed>>
     */
    public static function driverRows(array $drivers, array $people): array
    {
        $byCode = [];
        foreach ($people as $person) {
            if (is_array($person) && isset($person['employeeCode']) && is_string($person['employeeCode'])) {
                $byCode[strtoupper($person['employeeCode'])] = $person;
            }
        }
        $rows = [];
        foreach ($drivers as $driver) {
            $person = $byCode[$driver['employeeCode']] ?? [];
            $points = self::points($person['points'] ?? null, self::FULL_POINTS);
            $rows[] = [
                'employeeCode' => $driver['employeeCode'],
                'name' => $driver['name'],
                'points' => $points,
                'deducted' => self::count($person['deducted'] ?? null),
                'added' => self::count($person['added'] ?? null),
                'lastDate' => self::date($person['lastDate'] ?? null),
            ];
        }
        usort($rows, static function (array $a, array $b): int {
            return [$a['points'], $a['employeeCode']] <=> [$b['points'], $b['employeeCode']];
        });

        return $rows;
    }

    /**
     * KPN DRIVER's GET /conduct?employeeCode= → { points, entries } (newest first; who recorded it is shown to OP only).
     *
     * @param mixed $data
     * @return array{points: int, entries: list<array<string, mixed>>}
     */
    public static function history($data): array
    {
        $entries = [];
        foreach ((is_array($data) && is_array($data['entries'] ?? null)) ? $data['entries'] : [] as $entry) {
            $row = self::entry($entry);
            if ($row !== null) {
                $entries[] = $row;
            }
        }
        usort($entries, static function (array $a, array $b): int {
            return [$b['date'], $b['createdAt']] <=> [$a['date'], $a['createdAt']];
        });

        return [
            'points' => self::points(is_array($data) ? ($data['points'] ?? null) : null, self::FULL_POINTS),
            'entries' => $entries,
        ];
    }

    /**
     * KPN DRIVER's GET /conduct/cases → the suggested incidents (suggestions only; OP may type any points).
     *
     * @param mixed $data
     * @return list<array{key: string, label: string, kind: string, min: int, max: int}>
     */
    public static function cases($data): array
    {
        $cases = [];
        foreach ((is_array($data) && is_array($data['cases'] ?? null)) ? $data['cases'] : [] as $case) {
            if (!is_array($case)) {
                continue;
            }
            $key = $case['key'] ?? null;
            $label = $case['label'] ?? null;
            $min = $case['minPoints'] ?? ($case['points'] ?? null);
            $max = $case['maxPoints'] ?? ($case['points'] ?? null);
            if (!is_string($key) || !is_string($label) || !is_int($min) || !is_int($max) || $min < 1 || $max < $min || $max > self::FULL_POINTS) {
                continue;
            }
            $cases[] = [
                'key' => $key,
                'label' => $label,
                'kind' => ($case['kind'] ?? 'deduct') === 'add' ? 'add' : 'deduct',
                'min' => $min,
                'max' => $max,
            ];
        }

        return $cases;
    }

    /**
     * POST /conduct's answer → [HTTP status, code, data] for the page.
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: array<string, mixed>|null}
     */
    public static function recordResult(array $answer): array
    {
        if ($answer['status'] === 200 || $answer['status'] === 201) {
            return [200, 'CONDUCT_RECORDED', [
                'duplicate' => ($answer['data']['duplicate'] ?? false) === true,
                'points' => self::points($answer['data']['points'] ?? null, self::FULL_POINTS),
                'entry' => self::entry($answer['data']['entry'] ?? null),
            ]];
        }

        return self::error($answer);
    }

    /**
     * POST /conduct/cancel's answer → [HTTP status, code, data] for the page.
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: array<string, mixed>|null}
     */
    public static function cancelResult(array $answer): array
    {
        if ($answer['status'] === 200) {
            return [200, 'CONDUCT_CANCELLED', ['points' => self::points($answer['data']['points'] ?? null, self::FULL_POINTS)]];
        }

        return self::error($answer);
    }

    /**
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string, 2: null}
     */
    private static function error(array $answer): array
    {
        $message = $answer['data']['message'] ?? null;
        if (is_string($message) && isset(self::ERRORS[$message])) {
            return [self::ERRORS[$message][0], self::ERRORS[$message][1], null];
        }

        return [422, 'INVALID_REQUEST', null];
    }

    /**
     * @param mixed $entry
     * @return array<string, mixed>|null
     */
    private static function entry($entry): ?array
    {
        if (!is_array($entry) || !is_string($entry['ref'] ?? null) || !is_int($entry['points'] ?? null)) {
            return null;
        }

        return [
            'ref' => $entry['ref'],
            'kind' => ($entry['kind'] ?? null) === 'add' ? 'add' : 'deduct',
            'points' => $entry['points'],
            'reason' => is_string($entry['reason'] ?? null) ? $entry['reason'] : '',
            'date' => self::date($entry['date'] ?? null),
            'givenBy' => is_string($entry['givenBy'] ?? null) ? $entry['givenBy'] : null,
            'createdAt' => is_string($entry['createdAt'] ?? null) ? $entry['createdAt'] : null,
        ];
    }

    /** @param mixed $value */
    private static function points($value, int $default): int
    {
        return is_int($value) && $value >= 0 && $value <= self::FULL_POINTS ? $value : $default;
    }

    /** @param mixed $value */
    private static function count($value): int
    {
        return is_int($value) && $value >= 0 ? $value : 0;
    }

    /** @param mixed $value */
    private static function date($value): ?string
    {
        return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1 ? $value : null;
    }
}
