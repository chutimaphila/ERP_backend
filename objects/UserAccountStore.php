<?php

declare(strict_types=1);

require_once __DIR__ . '/ArrangeStatus.php';
require_once __DIR__ . '/PaymentApprovers.php';
require_once __DIR__ . '/PaymentRequestInput.php';
require_once __DIR__ . '/PaymentRequestStore.php'; // PaymentRequestConflict
require_once __DIR__ . '/RoleAuthorizationPolicy.php';

/**
 * The accounts of the portal (docs/account-access-api.md): change department and position, delete, restore.
 * Only accounts with an email: the others are logins of the legacy ERP, which shares kpattgroup_user.users.
 * users is MyISAM, so nothing rolls back: the log row with the full copy is written first and removed when the change fails.
 */
final class UserAccountStore
{
    private const HAS_EMAIL = "TRIM(COALESCE(email, '')) <> ''";
    private const LOCK = 'user_account_change';

    private PDO $db;
    private PDO $accountDb;
    /** @var list<string> */
    private array $roles;

    /** @param PDO $userDb writes kpattgroup_user @param list<string> $roles the roles of config/authorization.php */
    public function __construct(PDO $userDb, PDO $accountDb, array $roles)
    {
        $this->db = $userDb;
        $this->accountDb = $accountDb;
        $this->roles = $roles;
    }

    /** @return list<string> */
    public static function positions(): array
    {
        return array_merge(PaymentApprovers::SENIOR_POSITIONS, ['Staff']);
    }

    /** @return array{roles:list<string>, positions:list<string>, users:list<array>, deleted:list<array>} */
    public function overview(array $actor): array
    {
        $changes = array_column($this->db->query(
            'SELECT * FROM user_account_log WHERE id IN (SELECT MAX(id) FROM user_account_log GROUP BY user_id)'
        )->fetchAll(PDO::FETCH_ASSOC), null, 'user_id');
        $open = $this->openRequests();
        $users = [];
        foreach ($this->db->query('SELECT ID, fullname, email, role, posit FROM users WHERE ' . self::HAS_EMAIL . ' ORDER BY role, fullname, ID')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['ID'];
            $users[$id] = self::person($row) + [
                'userId' => $id,
                'isSelf' => $id === $actor['id'],
                'openRequests' => $open[$id] ?? 0,
                'changedBy' => $changes[$id]['actor_name'] ?? null,
                'changedAt' => $changes[$id]['created_at'] ?? null,
            ];
        }
        $deleted = [];
        foreach ($this->db->query("SELECT * FROM user_account_log WHERE action = 'delete' AND snapshot IS NOT NULL ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $log) {
            // still there: the delete was cut off half way
            if (!isset($users[(int) $log['user_id']])) {
                $deleted[] = self::person(self::snapshot($log)) + ['logId' => (int) $log['id'], 'deletedBy' => $log['actor_name'], 'deletedAt' => $log['created_at']];
            }
        }
        return ['roles' => $this->roles, 'positions' => self::positions(), 'users' => array_values($users), 'deleted' => $deleted];
    }

    /**
     * What a person of each department and position in use may open (Staff where nobody is yet), the same way the profile works it out.
     * Without the duties of single Account users.
     * @return list<array{role:string, position:string, permissions:list<string>}>
     */
    public function previews(RoleAuthorizationPolicy $policy): array
    {
        $held = $this->db->query(
            'SELECT DISTINCT TRIM(role) AS role, TRIM(posit) AS posit FROM users WHERE ' . self::HAS_EMAIL . " AND TRIM(COALESCE(fullname, '')) <> '' AND TRIM(COALESCE(posit, '')) <> '' ORDER BY posit"
        )->fetchAll(PDO::FETCH_ASSOC);
        $previews = [];
        foreach ($this->roles as $role) {
            // a department without people yet is shown as Staff
            $positions = array_column(array_filter($held, static function (array $row) use ($role): bool { return $row['role'] === $role; }), 'posit') ?: ['Staff'];
            foreach ($positions as $position) {
                $previews[] = ['role' => $role, 'position' => $position, 'permissions' => ArrangeStatus::withHeadPermission(
                    $policy->permissionsFor($role, $position), $role, $position, function (): PDO { return $this->db; }
                )];
            }
        }
        return $previews;
    }

    /** @param mixed $body { action: update, userId, role, position } | { action: delete, userId } | { action: restore, logId } */
    public function act($body, array $actor): void
    {
        $action = is_array($body) ? ($body['action'] ?? null) : null;
        if (!in_array($action, ['update', 'delete', 'restore'], true)) {
            throw new InvalidArgumentException('Invalid action.');
        }
        $this->locked(function () use ($action, $body, $actor): void {
            if ($action === 'restore') {
                $this->restore(PaymentRequestInput::id($body['logId'] ?? null, 'logId'), $actor);
                return;
            }
            $row = $this->changeable(PaymentRequestInput::id($body['userId'] ?? null, 'userId'));
            if ($action === 'delete') {
                if ((int) $row['ID'] === $actor['id']) {
                    throw new PaymentRequestForbidden('You cannot delete your own account.');
                }
                $this->assertMayLeave($row);
                $this->delete($row, $actor);
                return;
            }
            $this->update($row, $body['role'] ?? null, $body['position'] ?? null, $actor);
        });
    }

    /** @param mixed $role @param mixed $position */
    private function update(array $row, $role, $position, array $actor): void
    {
        // an old value outside the lists may stay while the other field changes
        if (!in_array($role, $this->roles, true) && $role !== trim($row['role'])) {
            throw new InvalidArgumentException('Unknown department.');
        }
        if (!in_array($position, self::positions(), true) && $position !== trim($row['posit'])) {
            throw new InvalidArgumentException('Unknown position.');
        }
        if ($role !== trim($row['role'])) {
            $this->assertMayLeave($row);
        } elseif ($position === trim($row['posit'])) {
            return;
        }
        $this->logged('update', $row, ['role' => $role, 'posit' => $position], null, $actor, function () use ($row, $role, $position): void {
            $this->db->prepare('UPDATE users SET role = ?, posit = ?, UDATE = ? WHERE ID = ?')->execute([$role, $position, self::now(), $row['ID']]);
        });
    }

    private function delete(array $row, array $actor): void
    {
        $copy = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->logged('delete', $row, null, $copy, $actor, function () use ($row): void {
            $this->db->prepare('DELETE FROM users WHERE ID = ?')->execute([$row['ID']]);
        });
    }

    private function restore(int $logId, array $actor): void
    {
        $statement = $this->db->prepare("SELECT * FROM user_account_log WHERE id = ? AND action = 'delete' AND snapshot IS NOT NULL");
        $statement->execute([$logId]);
        $log = $statement->fetch(PDO::FETCH_ASSOC);
        if ($log === false) {
            throw new PaymentRequestConflict('Already restored.');
        }
        $row = self::snapshot($log);
        // the legacy ERP may have registered the person again after the delete
        $taken = $this->db->prepare('SELECT 1 FROM users WHERE ID = ? OR LOWER(TRIM(email)) = ? OR (code = ? AND username = ?) LIMIT 1');
        $taken->execute([$row['ID'], strtolower(trim($row['email'])), $row['code'], $row['username']]);
        if ($taken->fetchColumn() !== false) {
            throw new PaymentRequestConflict('The account exists again.');
        }
        $columns = array_keys($row);
        if (preg_grep('/\A\w+\z/', $columns) !== $columns) {
            throw new UnexpectedValueException('Invalid account copy.');
        }
        $this->logged('restore', $row, ['role' => $row['role'], 'posit' => $row['posit']], null, $actor, function () use ($row, $columns): void {
            $this->db->prepare('INSERT INTO users (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
                ->execute(array_values($row));
        });
        // the copy holds the password hash: keep it only while it is needed
        $this->db->prepare('UPDATE user_account_log SET snapshot = NULL WHERE id = ?')->execute([$logId]);
    }

    private function changeable(int $userId): array
    {
        $statement = $this->db->prepare('SELECT * FROM users WHERE ID = ? AND ' . self::HAS_EMAIL);
        $statement->execute([$userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new PaymentRequestNotFound('Account not found.');
        }
        return $row;
    }

    /** Leaving the department must not strand unpaid requests or leave the company without a Managing Director. */
    private function assertMayLeave(array $row): void
    {
        if (isset($this->openRequests()[(int) $row['ID']])) {
            throw new PaymentRequestConflict('Hand over the unpaid requests first.');
        }
        if (trim($row['role']) === PaymentApprovers::DIRECTOR_ROLE) {
            $others = $this->db->prepare('SELECT COUNT(*) FROM users WHERE TRIM(role) = ? AND ID <> ? AND ' . self::HAS_EMAIL . " AND TRIM(COALESCE(fullname, '')) <> ''");
            $others->execute([PaymentApprovers::DIRECTOR_ROLE, $row['ID']]);
            if ((int) $others->fetchColumn() === 0) {
                throw new PaymentRequestConflict('The last Managing Director must stay.');
            }
        }
    }

    /** @return array<int,int> user => unpaid requests they hold */
    private function openRequests(): array
    {
        return array_map('intval', $this->accountDb->query(
            "SELECT accountant_user_id, COUNT(*) FROM pr_requests WHERE status IN ('approved', 'processing') AND accountant_user_id IS NOT NULL GROUP BY accountant_user_id"
        )->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @param ?array{role:string, posit:string} $after */
    private function logged(string $action, array $row, ?array $after, ?string $snapshot, array $actor, callable $write): void
    {
        $this->db->prepare(
            'INSERT INTO user_account_log (user_id, action, role_before, posit_before, role_after, posit_after, snapshot, actor_user_id, actor_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $row['ID'], $action, $action === 'restore' ? null : $row['role'], $action === 'restore' ? null : $row['posit'],
            $after['role'] ?? null, $after['posit'] ?? null, $snapshot, $actor['id'], $actor['name'], self::now(),
        ]);
        $logId = $this->db->lastInsertId();
        try {
            $write();
        } catch (Throwable $exception) {
            $this->db->prepare('DELETE FROM user_account_log WHERE id = ?')->execute([$logId]);
            throw $exception;
        }
    }

    /** One change at a time, so two directors cannot remove each other. */
    private function locked(callable $action): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $action();
            return;
        }
        if ((int) $this->db->query("SELECT GET_LOCK('" . self::LOCK . "', 5)")->fetchColumn() !== 1) {
            throw new PaymentRequestConflict('Another change is running.');
        }
        try {
            $action();
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . self::LOCK . "')")->fetchColumn();
        }
    }

    private static function snapshot(array $log): array
    {
        return json_decode($log['snapshot'], true, 4, JSON_THROW_ON_ERROR);
    }

    /** @return array{name:string, email:string, role:string, position:string} */
    private static function person(array $row): array
    {
        return ['name' => trim((string) $row['fullname']), 'email' => trim($row['email']), 'role' => trim($row['role']), 'position' => trim($row['posit'])];
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
