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

    /**
     * Same scope as allowedCustomerIds, as upper-case short names (the trip pages name a factory by short name).
     * @return list<string>|null null = no restriction
     */
    public static function allowedCompanies(PDO $userDb, PDO $customerDb, array $sessionUser): ?array
    {
        $ids = self::allowedCustomerIds($userDb, $sessionUser, null);
        if ($ids === null) {
            return null;
        }
        if ($ids === []) {
            return [];
        }
        $statement = $customerDb->prepare(
            'SELECT SHORT_NAME FROM customer_data WHERE ID IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $statement->execute($ids);
        return array_values(array_unique(array_map(static function ($name): string {
            return strtoupper(trim((string) $name));
        }, $statement->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * For "สรุปเที่ยววิ่ง" and its comparison, confirm and cut included: as allowedCompanies(), but the head of Operation
     * has every factory (user decision 2027-01-01). The other trip pages keep allowedCompanies().
     * @param array<string, mixed> $user id, role and posit from the server-side session
     * @return list<string>|null null = no restriction
     */
    public static function companiesWithHead(PDO $userDb, PDO $customerDb, array $user): ?array
    {
        require_once __DIR__ . '/ArrangeStatus.php';
        $head = ArrangeStatus::isOperationHead($user['role'] ?? null, $user['posit'] ?? null, static function () use ($userDb): PDO { return $userDb; });
        return $head ? null : self::allowedCompanies($userDb, $customerDb, $user);
    }

    /** @param list<string>|null $allowed result of allowedCompanies() or companiesWithHead() */
    public static function companyAllowed(?array $allowed, string $company): bool
    {
        return $allowed === null || in_array(strtoupper(trim($company)), $allowed, true);
    }
}
