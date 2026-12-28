<?php

declare(strict_types=1);

require_once __DIR__ . '/TripManagement.php';

/**
 * "สรุปเที่ยววิ่ง" (OPERATION CONTROL): every round of a factory over a period (a billing cycle, a calendar month for
 * now), for the drill-down tables (factory: route × vehicle → vehicle: route × day → route: round × day). KPN DRIVER
 * keeps the data; this Backend checks the request, forwards it with the server-side token and passes on only the
 * fields the tables need (no phone, no LINE id, no GPS points).
 *
 * A round counts as run when its status is "confirmed": scanned by the driver, or confirmed by OP for the driver.
 * A round OP cut ("cut") never counts. The page does the counting.
 */
final class TripSummary
{
    /** KPN DRIVER answers at most 31 days per call. */
    public const MAX_DAYS = 31;

    private const STATUSES = ['confirmed', 'missed', 'pending', 'unlocked', 'cut'];

    /**
     * from + to (Y-m-d): from ≤ to, at most 31 days.
     *
     * @param mixed $from
     * @param mixed $to
     * @return array{from: string, to: string}
     */
    public static function period($from, $to): array
    {
        $from = TripManagement::date($from);
        $to = TripManagement::date($to);
        if ($from > $to) {
            throw new InvalidArgumentException('The period ends before it starts.');
        }
        $days = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        if ($days > self::MAX_DAYS) {
            throw new InvalidArgumentException('The period is longer than 31 days.');
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * KPN DRIVER's /trips rows → the rounds of the summary. A round taken out of the plan is left out unless it was
     * confirmed before that (it still ran).
     *
     * @param mixed $trips
     * @return list<array<string, mixed>>
     */
    public static function rows($trips): array
    {
        if (!is_array($trips)) {
            throw new UnexpectedValueException('Invalid trips answer.');
        }
        $rows = [];
        foreach ($trips as $trip) {
            if (!is_array($trip)) {
                continue;
            }
            $date = self::text($trip, 'date');
            $busNo = self::text($trip, 'busNo');
            $roundTime = self::text($trip, 'roundTime');
            $direction = $trip['direction'] ?? null;
            $status = $trip['status'] ?? null;
            if ($date === null || $busNo === null || $roundTime === null
                || ($direction !== 'in' && $direction !== 'out') || !in_array($status, self::STATUSES, true)) {
                continue;
            }
            if (($trip['removedFromPlan'] ?? false) === true && $status !== 'confirmed') {
                continue;
            }
            $route = is_array($trip['route'] ?? null) ? $trip['route'] : [];
            $rows[] = [
                'date' => $date,
                // the shift day KPN DRIVER puts the round on (2026-12-18); null from an older KPN DRIVER
                'shiftDate' => self::text($trip, 'shiftDate'),
                'busNo' => $busNo,
                'roundTime' => $roundTime,
                'direction' => $direction,
                'route' => self::text($route, 'name') ?? self::text($route, 'code'),
                'status' => $status,
                'driver' => self::person($trip['driver'] ?? null),
                'confirmedBy' => self::person($trip['confirmedBy'] ?? null),
                'confirmedAtThai' => self::text($trip, 'confirmedAtThai'),
                'opConfirm' => self::action($trip['opConfirm'] ?? null),
                'cut' => self::action($trip['cut'] ?? null),
                // an extra vehicle (รถเสริม): each has its own column after the last bus, "รถเสริม 1", "รถเสริม 2" (2026-12-25)
                'extraVehicle' => ($trip['extraVehicle'] ?? false) === true,
                'extraNo' => TripManagement::extraNo($trip['extraNo'] ?? null),
                'extraLink' => TripManagement::extraLink($trip['extraLink'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * KPN DRIVER's /drivers answer → every vehicle of the factory (so a vehicle with no round still gets a column),
     * sorted by bus number, with its plate (Bus Master's) for the sheet header. Only the driver bound now; the tables
     * name the driver of each round from the rounds.
     *
     * @param mixed $drivers
     * @return list<array{busNo: string, plate: string|null, plateProvince: string|null, extraVehicle: bool, driver: array{name: string|null, employeeCode: string|null}|null}>
     */
    public static function vehicles($drivers): array
    {
        if (!is_array($drivers)) {
            throw new UnexpectedValueException('Invalid drivers answer.');
        }
        $vehicles = [];
        foreach ($drivers as $row) {
            $busNo = is_array($row) ? self::text($row, 'busNo') : null;
            if ($busNo === null || isset($vehicles[$busNo])) {
                continue;
            }
            $vehicles[$busNo] = [
                'busNo' => $busNo,
                'plate' => self::text($row, 'plate'),
                'plateProvince' => self::text($row, 'plateProvince'),
                // an extra vehicle gets its column from its rounds ("รถเสริม 1", after the last bus), none without a round
                'extraVehicle' => ($row['extraVehicle'] ?? false) === true,
                'driver' => self::person($row['driver'] ?? null),
            ];
        }
        uksort($vehicles, 'strnatcasecmp');

        return array_values($vehicles);
    }

    /**
     * @param mixed $value
     * @return array{name: string|null, employeeCode: string|null}|null
     */
    private static function person($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $person = ['name' => self::text($value, 'name'), 'employeeCode' => self::text($value, 'employeeCode')];

        return $person['name'] === null && $person['employeeCode'] === null ? null : $person;
    }

    /**
     * An OP confirm or cut: who and why (the time is not needed by the tables).
     *
     * @param mixed $value
     * @return array{by: string|null, reason: string|null}|null
     */
    private static function action($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        return ['by' => self::text($value, 'by'), 'reason' => self::text($value, 'reason')];
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
