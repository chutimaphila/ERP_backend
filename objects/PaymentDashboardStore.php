<?php

declare(strict_types=1);

/**
 * Spending and budgets of the payment requests (docs/payment-dashboard-api.md).
 * Spending = what the accountant paid, in the month the request was completed.
 */
final class PaymentDashboardStore
{
    private const MIN_YEAR = 2020;
    private const MAX_YEAR = 2100;
    private const MAX_DEPARTMENTS = 50;
    /** role => the dashboard department it counts under; other roles keep their name (user decision 2026-12-27) */
    private const DEPARTMENT_OF_ROLE = ['Admin' => 'HR&GA', 'AdminHR' => 'HR&GA', 'AdminIT' => 'IT'];

    private PDO $db;
    /** @var list<string> */
    private array $departments;

    /** @param list<string> $departments the roles of config/authorization.php */
    public function __construct(PDO $paymentDb, array $departments)
    {
        $this->db = $paymentDb;
        $this->departments = array_values(array_unique(array_map([self::class, 'department'], $departments)));
    }

    public static function department(string $role): string
    {
        return self::DEPARTMENT_OF_ROLE[$role] ?? $role;
    }

    /** @param mixed $value */
    public static function year($value): int
    {
        if (is_string($value) && preg_match('/\A[0-9]{4}\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < self::MIN_YEAR || $value > self::MAX_YEAR) {
            throw new InvalidArgumentException('Invalid year.');
        }
        return $value;
    }

    /** @return array<string,mixed> the given year and the one before it; the page adds the figures up, so a department may have several rows */
    public function summary(int $year): array
    {
        // withheld tax is money the company spends too: it goes to the Revenue Department
        $statement = $this->db->prepare(
            'SELECT SUBSTR(l.created_at, 1, 7) AS paid_month, r.department, r.expense_type, SUM(COALESCE(r.paid_amount + COALESCE(r.wht_amount, 0), r.total)) AS amount ' .
            "FROM pr_requests r JOIN pr_logs l ON l.request_id = r.id AND l.action = 'complete' " .
            "WHERE r.status = 'done' AND l.created_at >= ? AND l.created_at < ? " .
            'GROUP BY SUBSTR(l.created_at, 1, 7), r.department, r.expense_type ORDER BY paid_month, r.department, r.expense_type'
        );
        $statement->execute([($year - 1) . '-01-01 00:00:00', ($year + 1) . '-01-01 00:00:00']);
        $spending = array_map(static function (array $row): array {
            return [
                'year' => (int) substr($row['paid_month'], 0, 4),
                'month' => (int) substr($row['paid_month'], 5, 2),
                'department' => self::department($row['department']),
                'expenseType' => $row['expense_type'],
                'amount' => self::money($row['amount']),
            ];
        }, $statement->fetchAll());

        $waiting = array_map(static function (array $row): array {
            return ['department' => self::department($row['department']), 'count' => (int) $row['requests'], 'total' => self::money($row['total'])];
        }, $this->db->query(
            "SELECT department, COUNT(*) AS requests, SUM(total) AS total FROM pr_requests WHERE status = 'reviewed' GROUP BY department ORDER BY department"
        )->fetchAll());

        $budgets = $this->budgets($year);
        // a department that was renamed or removed keeps its history
        $departments = array_merge(
            $this->departments,
            array_column($spending, 'department'),
            array_column($waiting, 'department'),
            array_column($budgets, 'department')
        );
        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'));
        $first = $this->db->query("SELECT MIN(created_at) FROM pr_logs WHERE action = 'complete'")->fetchColumn();
        return [
            'year' => $year,
            'today' => $today->format('Y-m-d'),
            'firstYear' => is_string($first) ? (int) substr($first, 0, 4) : (int) $today->format('Y'),
            'departments' => array_values(array_unique($departments)),
            'spending' => $spending,
            'budgets' => $budgets,
            'waiting' => $waiting,
        ];
    }

    /**
     * Replaces the year's budgets of every department in the body; other departments keep theirs.
     * @param mixed $body { year, budgets: [{ department, yearly, monthly: [12] }] }; blank or null = not set
     */
    public function saveBudgets($body, array $actor): void
    {
        if (!is_array($body)) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $year = self::year($body['year'] ?? null);
        $budgets = $body['budgets'] ?? null;
        if (!is_array($budgets) || $budgets === [] || count($budgets) > self::MAX_DEPARTMENTS) {
            throw new InvalidArgumentException('Invalid budgets.');
        }
        $known = array_merge($this->departments, array_column($this->budgets($year), 'department'));
        $rows = [];
        foreach ($budgets as $budget) {
            $department = is_array($budget) ? ($budget['department'] ?? null) : null;
            if (!is_string($department) || !in_array($department, $known, true) || isset($rows[$department])) {
                throw new InvalidArgumentException('Invalid department.');
            }
            $monthly = $budget['monthly'] ?? null;
            if (!is_array($monthly) || array_keys($monthly) !== range(0, 11)) {
                throw new InvalidArgumentException('monthly must hold 12 amounts.');
            }
            $rows[$department] = array_filter(
                array_map([self::class, 'amount'], array_merge([$budget['yearly'] ?? null], $monthly)),
                'is_string'
            );
        }

        $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            $delete = $this->db->prepare('DELETE FROM pr_budgets WHERE budget_year = ? AND department = ?');
            $insert = $this->db->prepare(
                'INSERT INTO pr_budgets (budget_year, department, budget_month, amount, updated_by_user_id, updated_by_name, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($rows as $department => $amounts) {
                $delete->execute([$year, $department]);
                foreach ($amounts as $month => $amount) {
                    $insert->execute([$year, $department, $month, $amount, $actor['id'], $actor['name'], $now]);
                }
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /** @return list<array{department:string, yearly:?string, monthly:list<?string>}> */
    private function budgets(int $year): array
    {
        $statement = $this->db->prepare('SELECT department, budget_month, amount FROM pr_budgets WHERE budget_year = ? ORDER BY department, budget_month');
        $statement->execute([$year]);
        $budgets = [];
        foreach ($statement->fetchAll() as $row) {
            $department = $row['department'];
            $budgets[$department] = $budgets[$department] ?? ['department' => $department, 'yearly' => null, 'monthly' => array_fill(0, 12, null)];
            $month = (int) $row['budget_month'];
            if ($month === 0) {
                $budgets[$department]['yearly'] = self::money($row['amount']);
            } else {
                $budgets[$department]['monthly'][$month - 1] = self::money($row['amount']);
            }
        }
        return array_values($budgets);
    }

    /** @param mixed $value a decimal string; blank = not set, "0" = a budget of zero */
    private static function amount($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid budget amount.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
