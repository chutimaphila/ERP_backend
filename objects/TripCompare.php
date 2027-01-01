<?php

declare(strict_types=1);

require_once __DIR__ . '/TripSummary.php';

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
     * @return array{routes: list<array{route: ?string, days: array<string, array{planned:int, ran:int}>}>, waiting: int, rounds: list<array<string, mixed>>} waiting = planned rounds the driver may still scan;
     *     rounds = every counted round, so the page can split a number by vehicle
     */
    public static function table($trips, string $by, string $from, string $to): array
    {
        if (!is_array($trips)) {
            throw new UnexpectedValueException('Invalid trips answer.');
        }
        $routes = [];
        $waiting = 0;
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
            // the prefix keeps a numeric route name a string key
            $key = 'r' . $name;
            $routes[$key] = $routes[$key] ?? ['route' => $name === '' ? null : $name, 'days' => []];
            $cell = $routes[$key]['days'][$day] ?? ['planned' => 0, 'ran' => 0];
            $routes[$key]['days'][$day] = ['planned' => $cell['planned'] + (int) $planned, 'ran' => $cell['ran'] + (int) $ran];
            // a round without a readable vehicle stays in the list: the vehicles must add up to the route
            $rounds[] = ['route' => $routes[$key]['route'], 'day' => $day, 'planned' => $planned, 'ran' => $ran] + (TripSummary::rows([$trip])[0] ?? []);
            $waiting += (int) ($planned && in_array($status, ['pending', 'unlocked'], true));
        }
        return ['routes' => array_values($routes), 'waiting' => $waiting, 'rounds' => $rounds];
    }
}
