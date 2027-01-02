<?php

declare(strict_types=1);

require_once __DIR__ . '/TripCompare.php';

/**
 * Account corrects the totals Operation sent, per vehicle of a route and day, with a 3-digit code from the Managing Director
 * (user decision 2027-01-02). What Operation sent stays in trip_submissions; every correction is a new row.
 */
final class TripEditStore
{
    private PDO $db;

    public function __construct(PDO $accountDb)
    {
        $this->db = $accountDb;
    }

    /**
     * A new code; the one before stops working. Kept readable: the director can always look it up (user decision 2027-01-02).
     * @param array{id:int, name:string} $actor
     */
    public function newCode(array $actor): string
    {
        $old = $this->currentCode();
        do {
            $code = str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
        } while ($old !== null && $code === $old['code']);
        $this->db->prepare('INSERT INTO trip_edit_codes (code, created_by_user_id, created_by_name, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$code, $actor['id'], $actor['name'], self::now()]);
        return $code;
    }

    /** @return array<string, mixed>|null the newest code's row */
    public function currentCode(): ?array
    {
        return $this->db->query('SELECT id, code, created_by_name, created_at FROM trip_edit_codes ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<array<string, mixed>> the newest correction of each vehicle, route and day */
    public function between(string $company, string $from, string $to): array
    {
        $statement = $this->db->prepare(
            'SELECT day, route, bus, planned, ran, reason, edited_by_name, edited_at FROM trip_submission_edits WHERE company = ? AND day BETWEEN ? AND ? ORDER BY id'
        );
        $statement->execute([strtoupper(trim($company)), $from, $to]);
        $edits = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $edits[TripCompare::cellKey($row['day'], $row['route'], $row['bus'])] = [
                'day' => $row['day'], 'route' => $row['route'], 'bus' => $row['bus'], 'planned' => (int) $row['planned'], 'ran' => (int) $row['ran'],
                'reason' => $row['reason'], 'by' => $row['edited_by_name'], 'at' => $row['edited_at'],
            ];
        }
        return array_values($edits);
    }

    /**
     * @param mixed $body decoded JSON { company, code, reason, cells: [{ day, route, bus, from: { planned, ran }, to: { planned, ran } }] };
     *     from = the numbers on screen
     * @return array{company:string, code:string, reason:string, cells:list<array<string, mixed>>}
     */
    public static function request($body): array
    {
        if (!is_array($body) || array_diff(array_keys($body), ['company', 'code', 'reason', 'cells']) || !is_string($body['code'] ?? null)
            || preg_match('/\A[0-9]{3}\z/', $body['code']) !== 1 || !is_string($body['reason'] ?? null)
            || !is_array($body['cells'] ?? null) || $body['cells'] === [] || count($body['cells']) > 1000) {
            throw new InvalidArgumentException('Invalid correction.');
        }
        $reason = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $body['reason']));
        if ($reason === '' || mb_strlen($reason) > 300) {
            throw new InvalidArgumentException('Invalid reason.');
        }
        $counts = static function ($value): array {
            foreach (['planned', 'ran'] as $key) {
                if (!is_array($value) || !is_int($value[$key] ?? null) || $value[$key] < 0 || $value[$key] > 999) {
                    throw new InvalidArgumentException('Invalid number.');
                }
            }
            return ['planned' => $value['planned'], 'ran' => $value['ran']];
        };
        $cells = [];
        foreach ($body['cells'] as $cell) {
            if (!is_array($cell)) {
                throw new InvalidArgumentException('Invalid cell.');
            }
            $names = [];
            foreach (['route' => 255, 'bus' => 100] as $field => $length) {
                $names[$field] = $cell[$field] ?? null;
                if ($names[$field] !== null && (!is_string($names[$field]) || $names[$field] === '' || mb_strlen($names[$field]) > $length || !mb_check_encoding($names[$field], 'UTF-8'))) {
                    throw new InvalidArgumentException("Invalid {$field}.");
                }
            }
            $day = TripManagement::date($cell['day'] ?? null);
            $key = TripCompare::cellKey($day, $names['route'], $names['bus']);
            $from = $counts($cell['from'] ?? null);
            $to = $counts($cell['to'] ?? null);
            if (isset($cells[$key]) || $from === $to) {
                throw new InvalidArgumentException('Invalid cell.');
            }
            $cells[$key] = ['day' => $day] + $names + ['from' => $from, 'to' => $to];
        }
        $days = array_column($cells, 'day');
        TripSummary::period(min($days), max($days));
        return ['company' => TripManagement::company($body['company'] ?? null), 'code' => $body['code'], 'reason' => $reason, 'cells' => array_values($cells)];
    }

    /**
     * All cells or none.
     * @param array<string, mixed> $request request()
     * @param array{id:int, name:string} $actor
     * @throws TripSubmissionConflict
     */
    public function save(array $request, array $actor): void
    {
        // shortcut: no limit on wrong codes (user decision 2027-01-02), add one if codes get guessed
        $code = $this->currentCode();
        if ($code === null || !hash_equals($code['code'], $request['code'])) {
            throw new TripSubmissionConflict($code === null ? 'TRIP_EDIT_CODE_MISSING' : 'TRIP_EDIT_CODE_WRONG');
        }
        $company = strtoupper(trim($request['company']));
        $days = array_column($request['cells'], 'day');
        $this->db->beginTransaction();
        try {
            // changes nothing, but makes a second correction of these days wait for this one
            $this->db->prepare('UPDATE trip_submissions SET company = company WHERE company = ? AND day BETWEEN ? AND ?')->execute([$company, min($days), max($days)]);
            // a vehicle may have no round on the day itself; it must be on the route in the sent days around it
            $sent = (new TripSubmissionStore($this->db))->between($company, self::shifted(min($days), '-31 days'), self::shifted(max($days), '+31 days'));
            $counts = [];
            $known = [];
            foreach ($sent as $submission) {
                $rounds = TripCompare::withBus($submission['detail']);
                $counts += TripCompare::vehicleCounts($rounds);
                foreach ($rounds as $round) {
                    $known[TripCompare::cellKey('', $round['route'], $round['bus'])] = true;
                }
            }
            foreach ($this->between($company, min($days), max($days)) as $edit) {
                $counts[TripCompare::cellKey($edit['day'], $edit['route'], $edit['bus'])] = ['planned' => $edit['planned'], 'ran' => $edit['ran']];
            }
            $insert = $this->db->prepare(
                'INSERT INTO trip_submission_edits (company, day, route, bus, planned_before, ran_before, planned, ran, reason, code_id, edited_by_user_id, edited_by_name, edited_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($request['cells'] as $cell) {
                if (!isset($sent[$cell['day']]) || !isset($known[TripCompare::cellKey('', $cell['route'], $cell['bus'])])) {
                    throw new TripSubmissionConflict('TRIP_DAY_NOT_SENT');
                }
                $now = $counts[TripCompare::cellKey($cell['day'], $cell['route'], $cell['bus'])] ?? ['planned' => 0, 'ran' => 0];
                if ([$now['planned'], $now['ran']] !== [$cell['from']['planned'], $cell['from']['ran']]) {
                    throw new TripSubmissionConflict('TRIP_NUMBERS_EDITED');
                }
                $insert->execute([
                    $company, $cell['day'], $cell['route'], $cell['bus'], $now['planned'], $now['ran'], $cell['to']['planned'], $cell['to']['ran'],
                    $request['reason'], $code['id'], $actor['id'], $actor['name'], self::now(),
                ]);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    private static function shifted(string $day, string $by): string
    {
        return (new DateTimeImmutable($day))->modify($by)->format('Y-m-d');
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
