<?php

declare(strict_types=1);

require_once __DIR__ . '/Permission.php';

/**
 * What each user of the Account department does with payment requests, set by the Managing Director
 * (account_duties in kpattgroup_account, docs/account-access-api.md). A duty counts only while the user's role is Account.
 */
final class AccountDutyStore
{
    public const ROLE = 'Account';
    public const DUTIES = ['review', 'pay', 'spending'];

    private PDO $db;

    public function __construct(PDO $accountDb)
    {
        $this->db = $accountDb;
    }

    /** @return list<string> */
    public function dutiesOf(int $userId, string $role): array
    {
        if ($role !== self::ROLE) {
            return [];
        }
        $statement = $this->db->prepare('SELECT duty FROM account_duties WHERE user_id = ? ORDER BY duty');
        $statement->execute([$userId]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<int, list<string>> user ID => duties */
    public function all(): array
    {
        $duties = [];
        foreach ($this->db->query('SELECT user_id, duty FROM account_duties ORDER BY user_id, duty')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $duties[(int) $row['user_id']][] = $row['duty'];
        }
        return $duties;
    }

    /** Makes $duties the user's only duties. The caller holds the transaction. @param list<string> $duties */
    public function replace(int $userId, array $duties, array $actor, string $now): void
    {
        $current = $this->dutiesOf($userId, self::ROLE);
        $delete = $this->db->prepare('DELETE FROM account_duties WHERE user_id = ? AND duty = ?');
        foreach (array_diff($current, $duties) as $duty) {
            $delete->execute([$userId, $duty]);
        }
        $insert = $this->db->prepare(
            'INSERT INTO account_duties (user_id, duty, granted_by_user_id, granted_by_name, granted_at) VALUES (?, ?, ?, ?, ?)'
        );
        foreach (array_diff($duties, $current) as $duty) {
            $insert->execute([$userId, $duty, $actor['id'], $actor['name'], $now]);
        }
    }

    /** The local profile session has no user ID, only the verified email. */
    public static function userIdByEmail(PDO $userDb, string $email): int
    {
        $statement = $userDb->prepare('SELECT ID FROM users WHERE LOWER(TRIM(email)) = ? LIMIT 2');
        $statement->execute([strtolower(trim($email))]);
        $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) !== 1) {
            throw new RuntimeException('Account profile mapping is not unique.');
        }
        return (int) $ids[0];
    }

    /**
     * The profile's permissions plus payment_dashboard.use for an Account user with the spending duty.
     * A failure only leaves it out: signing in must not depend on this database.
     * @param list<string> $permissions
     * @param mixed $role
     * @param callable():int $userId
     * @return list<string>
     */
    public static function withDutyPermissions(array $permissions, $role, callable $userId): array
    {
        if ($role !== self::ROLE) {
            return $permissions;
        }
        try {
            if (in_array('spending', (new self(Database::connectAccount()))->dutiesOf($userId(), $role), true)) {
                $permissions[] = Permission::PAYMENT_DASHBOARD_USE;
            }
        } catch (Throwable $exception) {
            error_log('[Account Duties] Lookup failed: ' . get_class($exception));
        }
        return $permissions;
    }
}
