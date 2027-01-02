<?php

declare(strict_types=1);

require_once __DIR__ . '/TripSummary.php';
require_once __DIR__ . '/TripSubmissionStore.php';

/**
 * "ตารางเทียบจำนวนเที่ยว" (docs/trip-compare-api.md): per route and day, the rounds of the booking system's plan
 * (วางบิล) next to the rounds that ran (พขร.). The numbers go into invoices, so an unreadable row is an error, never skipped.
 *
 * Counting (user decision 2026-12-29): planned = every round still in the plan, one OP cut included; ran = status
 * "confirmed", by the driver's scan or by OP for the driver. A round that ran but left the plan counts only as ran.
 */
final class TripCompare
{
    /**
     * @param mixed $trips KPN DRIVER's /trips rows
     * @param string $by shift | date: which day an out round before 12:00 counts on
     * @return array{routes: list<array{route: ?string, days: array<string, array{planned:int, ran:int}>}>, waiting: int, waitingDays: array<string, int>, rounds: list<array<string, mixed>>} waiting = planned rounds the driver may still scan;
     *     rounds = every counted round, so the page can split a number by vehicle
     */
    public static function table($trips, string $by, string $from, string $to): array
    {
        if (!is_array($trips)) {
            throw new UnexpectedValueException('Invalid trips answer.');
        }
        $waiting = [];
        $rounds = [];
        foreach ($trips as $trip) {
            $date = is_array($trip) ? ($trip['date'] ?? null) : null;
            $status = is_array($trip) ? ($trip['status'] ?? null) : null;
            if (!is_string($date) || $date === '' || !is_string($status) || $status === '') {
                throw new UnexpectedValueException('Invalid trip row.');
            }
            $day = $by === 'shift' && is_string($trip['shiftDate'] ?? null) ? $trip['shiftDate'] : $date;
            $planned = ($trip['removedFromPlan'] ?? false) !== true;
            $ran = $status === 'confirmed';
            if ($day < $from || $day > $to || (!$planned && !$ran)) {
                continue;
            }
            $route = is_array($trip['route'] ?? null) ? $trip['route'] : [];
            $name = trim((string) ($route['name'] ?? '')) ?: trim((string) ($route['code'] ?? ''));
            // a round without a readable vehicle stays in the list: the vehicles must add up to the route
            $rounds[] = ['route' => $name === '' ? null : $name, 'day' => $day, 'planned' => $planned, 'ran' => $ran] + (TripSummary::rows([$trip])[0] ?? []);
            if ($planned && in_array($status, ['pending', 'unlocked'], true)) {
                $waiting[$day] = ($waiting[$day] ?? 0) + 1;
            }
        }
        return ['routes' => self::routes($rounds), 'waiting' => array_sum($waiting), 'waitingDays' => $waiting, 'rounds' => $rounds];
    }

    /**
     * @param list<array<string, mixed>> $rounds
     * @return list<array{route: ?string, days: array<string, array{planned:int, ran:int}>}>
     */
    private static function routes(array $rounds): array
    {
        $routes = [];
        foreach ($rounds as $round) {
            // the prefix keeps a numeric route name a string key
            $key = 'r' . $round['route'];
            $routes[$key] = $routes[$key] ?? ['route' => $round['route'], 'days' => []];
            $cell = $routes[$key]['days'][$round['day']] ?? ['planned' => 0, 'ran' => 0];
            $routes[$key]['days'][$round['day']] = ['planned' => $cell['planned'] + (int) $round['planned'], 'ran' => $cell['ran'] + (int) $round['ran']];
        }
        return array_values($routes);
    }

    /**
     * The days already sent show what was sent, whatever happened to their rounds since.
     * @param array<string, mixed> $table table()
     * @param list<array<string, mixed>> $vehicles
     * @param array<string, array<string, mixed>> $sent TripSubmissionStore::between()
     * @param list<array<string, mixed>> $edits TripEditStore::between()
     * @return array<string, mixed> the page's data
     */
    public static function withSubmissions(array $table, array $vehicles, array $sent, array $edits = []): array
    {
        $open = array_values(array_filter($table['rounds'], static function (array $round) use ($sent): bool { return !isset($sent[$round['day']]); }));
        $versions = [];
        foreach ($open as $round) {
            $versions[$round['day']][] = $round;
        }
        $waiting = array_diff_key($table['waitingDays'], $sent);
        $submissions = [];
        $known = array_column($vehicles, 'busNo', 'busNo');
        $sentRounds = [];
        foreach ($sent as $day => $submission) {
            array_push($sentRounds, ...self::withBus($submission['detail']));
            foreach ($submission['detail']['vehicles'] as $vehicle) {
                if (!isset($known[$vehicle['busNo']])) {
                    $known[$vehicle['busNo']] = $vehicle['busNo'];
                    $vehicles[] = $vehicle;
                }
            }
            unset($submission['detail']);
            $submissions[] = ['day' => $day] + $submission;
        }
        array_push($open, ...$sentRounds);
        $edits = array_values(array_filter($edits, static function (array $edit) use ($sent): bool { return isset($sent[$edit['day']]); }));
        $counts = self::vehicleCounts($sentRounds);
        foreach ($edits as $index => $edit) {
            $edits[$index]['sent'] = $counts[self::cellKey($edit['day'], $edit['route'], $edit['bus'])] ?? ['planned' => 0, 'ran' => 0];
        }
        return [
            'edits' => $edits, 'routes' => self::edited(self::routes($open), $edits), 'waiting' => array_sum($waiting), 'waitingDays' => (object) $waiting, 'rounds' => $open, 'vehicles' => $vehicles,
            'versions' => (object) array_map([self::class, 'version'], $versions), 'submissions' => $submissions,
        ];
    }

    /** One number Account can correct: a vehicle of a route on a day. */
    public static function cellKey(string $day, ?string $route, ?string $bus): string
    {
        return json_encode([$day, $route, $bus], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $detail of one sent day
     * @return list<array<string, mixed>> its rounds with `bus`, the number the page shows, always from the day's own vehicles:
     *     corrections are kept by it, so it must not change with the period or the viewer
     */
    public static function withBus(array $detail): array
    {
        $codes = array_column(array_filter($detail['vehicles'] ?? [], static function (array $vehicle): bool { return isset($vehicle['code']); }), 'code', 'busNo');
        return array_map(static function (array $round) use ($codes): array {
            $busNo = $round['busNo'] ?? null;
            return $round + ['bus' => $busNo === null ? null : (string) ($codes[$busNo] ?? $busNo)];
        }, $detail['rounds']);
    }

    /**
     * @param list<array<string, mixed>> $rounds withBus()
     * @return array<string, array{planned:int, ran:int}> by cellKey()
     */
    public static function vehicleCounts(array $rounds): array
    {
        $counts = [];
        foreach ($rounds as $round) {
            $key = self::cellKey($round['day'], $round['route'], $round['bus']);
            $cell = $counts[$key] ?? ['planned' => 0, 'ran' => 0];
            $counts[$key] = ['planned' => $cell['planned'] + (int) $round['planned'], 'ran' => $cell['ran'] + (int) $round['ran']];
        }
        return $counts;
    }

    /**
     * A route stays the sum of its vehicles: each corrected vehicle moves it by the difference. `edit` = the route as sent.
     * @param list<array<string, mixed>> $routes routes()
     * @param list<array<string, mixed>> $edits with `sent`
     * @return list<array<string, mixed>>
     */
    private static function edited(array $routes, array $edits): array
    {
        foreach ($edits as $edit) {
            $index = array_search($edit['route'], array_column($routes, 'route'), true);
            if ($index === false) {
                // the route has rounds only outside the days shown
                $index = count($routes);
                $routes[] = ['route' => $edit['route'], 'days' => []];
            }
            $cell = $routes[$index]['days'][$edit['day']] ?? ['planned' => 0, 'ran' => 0];
            $routes[$index]['days'][$edit['day']] = [
                'planned' => $cell['planned'] + $edit['planned'] - $edit['sent']['planned'],
                'ran' => $cell['ran'] + $edit['ran'] - $edit['sent']['ran'],
                'edit' => $cell['edit'] ?? ['planned' => $cell['planned'], 'ran' => $cell['ran']],
            ];
        }
        return $routes;
    }

    /**
     * Changes with any number of the day, also when the totals stay equal. What is sent must be what was on screen.
     * @param list<array<string, mixed>> $rounds the rounds of one day
     */
    public static function version(array $rounds): string
    {
        $lines = array_map(static function (array $round): string {
            return json_encode([$round['route'], $round['date'] ?? null, $round['busNo'] ?? null, $round['roundTime'] ?? null, $round['direction'] ?? null, $round['planned'], $round['ran']], JSON_THROW_ON_ERROR);
        }, $rounds);
        sort($lines);
        return md5(implode("\n", $lines));
    }

    /**
     * @param mixed $body decoded JSON { company, by, days: [{ day, version }] };
     *     version '' = a day without rounds
     * @return array{company:string, by:string, versions:array<string, string>}
     */
    public static function submissionRequest($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), ['company', 'by', 'days']) || !is_string($body['by'] ?? null)
            || !is_array($body['days'] ?? null) || $body['days'] === []) {
            throw new InvalidArgumentException('Invalid submission.');
        }
        $versions = [];
        foreach ($body['days'] as $row) {
            $day = TripManagement::date(is_array($row) ? $row['day'] ?? null : null);
            if (!is_string($row['version'] ?? null) || isset($versions[$day])) {
                throw new InvalidArgumentException('Invalid day.');
            }
            $versions[$day] = $row['version'];
        }
        TripSummary::period(min(array_keys($versions)), max(array_keys($versions)));
        return ['company' => TripManagement::company($body['company'] ?? null), 'by' => TripManagement::by($body['by']), 'versions' => $versions];
    }

    /**
     * What to keep for each day of the request.
     * @param array<string, mixed> $request submissionRequest()
     * @param array<string, mixed> $table table() of the same days, read just now
     * @param list<array<string, mixed>> $vehicles
     * @param list<array<string, mixed>> $cycles the factory's billing cycles
     * @return array<string, array<string, mixed>>
     * @throws TripSubmissionConflict
     */
    public static function submission(array $request, array $table, array $vehicles, array $cycles, string $today): array
    {
        $days = [];
        foreach ($request['versions'] as $day => $version) {
            if ($day >= $today || ($table['waitingDays'][$day] ?? 0) > 0) {
                throw new TripSubmissionConflict('TRIP_DAY_STILL_OPEN');
            }
            $rounds = array_values(array_filter($table['rounds'], static function (array $round) use ($day): bool { return $round['day'] === $day; }));
            if ($version !== ($rounds === [] ? '' : self::version($rounds))) {
                throw new TripSubmissionConflict('TRIP_NUMBERS_CHANGED');
            }
            $cycle = array_values(array_filter($cycles, static function (array $cycle) use ($day): bool { return $cycle['start'] <= $day && $day <= $cycle['end']; }))[0] ?? null;
            if ($cycle === null) {
                throw new TripSubmissionConflict('TRIP_BILLING_CYCLE_UNKNOWN');
            }
            $ran = count(array_filter(array_column($rounds, 'ran')));
            $used = array_column($rounds, 'busNo', 'busNo');
            $days[$day] = [
                'cycle' => $cycle, 'planned' => count(array_filter(array_column($rounds, 'planned'))), 'ran' => $ran, 'sent' => $ran,
                'detail' => [
                    'rounds' => $rounds,
                    'vehicles' => array_values(array_filter($vehicles, static function (array $vehicle) use ($used): bool { return isset($used[$vehicle['busNo']]); })),
                ],
            ];
        }
        return $days;
    }

    /**
     * The plan may hold another factory's vehicle, often by its plate ("1นก1234" for bus U05), which the factory's own list
     * doesn't have: its bus number, plate and driver from the ERP's vehicles_data.
     * @param list<array<string, mixed>> $rounds
     * @param list<array<string, mixed>> $vehicles the factory's vehicles
     * @return list<array<string, mixed>> $vehicles and the ones found; code = the bus number to show instead of busNo
     */
    public static function withBorrowedVehicles(array $rounds, array $vehicles, PDO $adminDb): array
    {
        $missing = array_diff(array_unique(array_column(array_filter($rounds, static function (array $round): bool {
            return ($round['extraVehicle'] ?? false) !== true;
        }), 'busNo')), array_column($vehicles, 'busNo'));
        if ($missing === []) {
            return $vehicles;
        }
        $plain = static function (string $text): string { return mb_strtoupper((string) preg_replace('/[\s.-]+/u', '', $text)); };
        $byPlate = [];
        $byCode = [];
        foreach ($adminDb->query('SELECT VH_CODE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, DRIVER_CODE, DRIVER_NAME FROM vehicles_data')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byPlate[$plain((string) $row['VH_REGIS_PLATE'])][] = $row;
            $byCode[$plain((string) $row['VH_CODE'])][] = $row;
        }
        $text = static function ($value): ?string { $value = trim((string) $value); return $value === '' ? null : $value; };
        foreach ($missing as $busNo) {
            $found = $byPlate[$plain($busNo)] ?? $byCode[$plain($busNo)] ?? [];
            if (count($found) !== 1) {
                continue; // never guess between two vehicles
            }
            $name = $text($found[0]['DRIVER_NAME']);
            $vehicles[] = [
                'busNo' => $busNo, 'code' => $text($found[0]['VH_CODE']), 'plate' => $text($found[0]['VH_REGIS_PLATE']), 'plateProvince' => $text($found[0]['VH_REGIS_PROVINCE']),
                'extraVehicle' => false, 'driver' => $name === null ? null : ['name' => $name, 'employeeCode' => $text($found[0]['DRIVER_CODE'])],
            ];
        }
        return $vehicles;
    }
}
