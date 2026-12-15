<?php

declare(strict_types=1);

/** Which factories (customer_data.ID) the current user may see in the booking page. */
final class OpAccessScope
{
    /**
     * @param array|null $sessionUser    verified session user (id, role) or null
     * @param string|null $localEmail    verified email of a local Microsoft profile session, or null
     * @return list<int>|null null = no restriction; [] = Operation user with no factory assigned
     */
    public static function allowedCustomerIds(PDO $userDb, ?array $sessionUser, ?string $localEmail): ?array
    {
        $userId = null;
        $role = null;
        if (isset($sessionUser['id'], $sessionUser['role'])) {
            $userId = (int) $sessionUser['id'];
            $role = (string) $sessionUser['role'];
        } elseif ($localEmail !== null) {
            $statement = $userDb->prepare('SELECT ID, role FROM users WHERE LOWER(TRIM(email)) = :e LIMIT 2');
            $statement->execute([':e' => strtolower(trim($localEmail))]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1) {
                throw new RuntimeException('Account profile mapping is not unique.');
            }
            $userId = (int) $rows[0]['ID'];
            $role = (string) $rows[0]['role'];
        }
        // shortcut: no identity at all only happens in loopback-only local development, which
        // already allows unauthenticated reads; production always has a verified session user.
        if ($userId === null || $role !== 'Operation') {
            return null;
        }

        $statement = $userDb->prepare('SELECT customer_id FROM user_customer_access WHERE user_id = :u AND is_active = 1');
        $statement->execute([':u' => $userId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }
}
