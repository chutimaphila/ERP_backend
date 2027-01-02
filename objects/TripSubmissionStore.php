<?php

declare(strict_types=1);

/** The submission is refused; the message is the error code for the page. */
final class TripSubmissionConflict extends RuntimeException
{
}

/**
 * Trip totals Operation sent to Account, one row per factory and day (kpattgroup_account.trip_submissions).
 * A row is written once: nothing here changes or deletes one. Account's corrections are in TripEditStore.
 */
final class TripSubmissionStore
{
    private PDO $db;

    public function __construct(PDO $accountDb)
    {
        $this->db = $accountDb;
    }

    /** @return list<string> factories with at least one day sent */
    public function companies(): array
    {
        return $this->db->query('SELECT DISTINCT company FROM trip_submissions ORDER BY company')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<string, array<string, mixed>> day => what was sent */
    public function between(string $company, string $from, string $to): array
    {
        $statement = $this->db->prepare(
            'SELECT day, count_by, planned, ran, sent, detail, submitted_by_name, submitted_at FROM trip_submissions WHERE company = ? AND day BETWEEN ? AND ? ORDER BY day'
        );
        $statement->execute([self::company($company), $from, $to]);
        $days = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $detail = json_decode($row['detail'], true);
            if (!is_array($detail) || !is_array($detail['rounds'] ?? null)) {
                throw new UnexpectedValueException('Unreadable trip submission.');
            }
            $days[$row['day']] = [
                'by' => $row['count_by'], 'planned' => (int) $row['planned'], 'ran' => (int) $row['ran'], 'sent' => (int) $row['sent'],
                'submittedBy' => $row['submitted_by_name'], 'submittedAt' => $row['submitted_at'],
                'detail' => $detail + ['vehicles' => []],
            ];
        }
        return $days;
    }

    /** @return array<string, string> day sent => how it was counted */
    public function sentDays(string $company, string $from, string $to): array
    {
        $statement = $this->db->prepare('SELECT day, count_by FROM trip_submissions WHERE company = ? AND day BETWEEN ? AND ?');
        $statement->execute([self::company($company), $from, $to]);
        return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * Whether the round counts on a day already sent. By shift, a round out before 12:00 belongs to the day before (KPN DRIVER's rule).
     * @param array<string, string> $sentDays sentDays()
     */
    public static function isSent(array $sentDays, string $date, string $roundTime, string $direction): bool
    {
        $shiftDay = $direction === 'out' && (int) $roundTime < 12 ? self::dayBefore($date) : $date;
        return ($sentDays[$date] ?? null) === 'date' || ($sentDays[$shiftDay] ?? null) === 'shift';
    }

    public static function dayBefore(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }

    /** How the billing cycle of $day is counted since its first submission; null = nothing sent yet. */
    public function countMode(string $company, string $day): ?string
    {
        $statement = $this->db->prepare('SELECT count_by FROM trip_submissions WHERE company = ? AND ? BETWEEN cycle_start AND cycle_end LIMIT 1');
        $statement->execute([self::company($company), $day]);
        $mode = $statement->fetchColumn();
        return is_string($mode) ? $mode : null;
    }

    /**
     * All days or none.
     * @param array<string, array<string, mixed>> $days TripCompare::submission(), each with its cycle { start, end }
     * @param array{id:int, name:string} $actor
     */
    public function submit(string $company, string $by, array $days, array $actor): void
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            $exists = $this->db->prepare('SELECT 1 FROM trip_submissions WHERE company = ? AND day = ?');
            $insert = $this->db->prepare(
                'INSERT INTO trip_submissions (company, day, count_by, cycle_start, cycle_end, planned, ran, sent, detail, submitted_by_user_id, submitted_by_name, submitted_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($days as $day => $sent) {
                $exists->execute([self::company($company), $day]);
                if ($exists->fetchColumn() !== false) {
                    throw new TripSubmissionConflict('TRIP_DAY_ALREADY_SENT');
                }
                if (($this->countMode($company, $day) ?? $by) !== $by) {
                    throw new TripSubmissionConflict('TRIP_COUNT_MODE_FIXED');
                }
                try {
                    $insert->execute([
                        self::company($company), $day, $by, $sent['cycle']['start'], $sent['cycle']['end'], $sent['planned'], $sent['ran'], $sent['sent'],
                        json_encode($sent['detail'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $actor['id'], $actor['name'], $now,
                    ]);
                } catch (PDOException $exception) {
                    // someone else sent the day a moment ago
                    throw $exception->getCode() === '23000' ? new TripSubmissionConflict('TRIP_DAY_ALREADY_SENT') : $exception;
                }
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    private static function company(string $company): string
    {
        return strtoupper(trim($company));
    }
}
