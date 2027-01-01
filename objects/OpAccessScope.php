<?php

declare(strict_types=1);

/** Which factories (customer_data.ID) the current user may see in the booking page. */
final class OpAccessScope
{
    // Bus Master (KPN DRIVER) name => ERP short name, where they differ (confirmed by the user 2027-01-01).
    // Bus Master's EXEDY is ERP's EFM, not ERP's EXEDY: never compare the two lists by spelling alone.
    private const BUS_MASTER_NAMES = [
        'DAUCH' => 'AAM', 'ESSILOR' => 'EOLT', 'EXEDY' => 'EFM', 'EXEDYTHAI' => 'EXEDY', 'LCMT' => 'LCB,LCMT', 'MICHELIN' => 'MICHELIN-RY',
        'MOLY' => 'MOLNLYCKE', 'POSCO RAYONG' => 'POSCO', 'TK' => 'THAI TOHKEN', 'WELL GROW' => 'POSCO',
    ];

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

    /**
     * @param list<string>|null $allowed result of allowedCompanies() or companiesWithHead()
     * @param string $company the factory as Bus Master (KPN DRIVER) names it
     */
    public static function companyAllowed(?array $allowed, string $company): bool
    {
        $name = strtoupper(trim($company));
        return self::erpCompanyAllowed($allowed, self::BUS_MASTER_NAMES[$name] ?? $name);
    }

    /** As companyAllowed(), for a factory named by its ERP short name (conduct score). */
    public static function erpCompanyAllowed(?array $allowed, string $shortName): bool
    {
        return $allowed === null || in_array(strtoupper(trim($shortName)), $allowed, true);
    }

    /**
     * ERP short names as Bus Master names them; one without a known pair stays as it is.
     * @param list<string> $allowed result of allowedCompanies()
     * @return list<string>
     */
    public static function busMasterNames(array $allowed): array
    {
        $names = [];
        foreach ($allowed as $shortName) {
            array_push($names, ...(array_map('strval', array_keys(self::BUS_MASTER_NAMES, $shortName, true)) ?: [$shortName]));
        }
        return $names;
    }
}
