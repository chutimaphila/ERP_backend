<?php

declare(strict_types=1);

/** Reads Operation users, factories and their access; replaces one user's access set. */
final class OpAccessRepository
{
    private PDO $userRead;
    private PDO $customerRead;
    private ?PDO $write;

    /** @param PDO|null $write only for replace(); needs SELECT/INSERT/UPDATE on user_customer_access only */
    public function __construct(PDO $userRead, PDO $customerRead, ?PDO $write = null)
    {
        $this->userRead = $userRead;
        $this->customerRead = $customerRead;
        $this->write = $write;
    }

    /**
     * Factories that share a short name (e.g. UNIVANCE with two customer codes) are one factory:
     * the lowest ID represents the group and a save writes access for every member.
     * @param list<array> $customers rows with ID and SHORT_NAME, ordered by SHORT_NAME, ID
     * @return array{0: array<int,int>, 1: array<int,list<int>>} member id => representative id, representative id => member ids
     */
    private static function groupFactories(array $customers): array
    {
        $byName = [];
        $representative = [];
        $members = [];
        foreach ($customers as $row) {
            $id = (int) $row['ID'];
            $name = strtoupper(trim((string) $row['SHORT_NAME']));
            $key = $name === '' ? 'id:' . $id : $name;
            $byName[$key] = $byName[$key] ?? $id;
            $representative[$id] = $byName[$key];
            $members[$byName[$key]][] = $id;
        }
        return [$representative, $members];
    }

    /** @return array{users: list<array>, customers: list<array>} */
    public function overview(): array
    {
        $users = $this->userRead->query(
            "SELECT ID, fullname, email, posit FROM users WHERE role = 'Operation' " .
            // Legacy M365 auto-registration can leave blank rows (no name, no email); hide them.
            "AND registered_by = 'auto365auth' AND TRIM(COALESCE(fullname, '')) <> '' " .
            "ORDER BY fullname, ID"
        )->fetchAll(PDO::FETCH_ASSOC);
        $access = [];
        $rows = $this->userRead->query(
            'SELECT user_id, customer_id FROM user_customer_access WHERE is_active = 1'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $access[(int) $row['user_id']][] = (int) $row['customer_id'];
        }
        $customers = $this->customerRead->query(
            'SELECT ID, SHORT_NAME, FULL_NAME, PROVINCE FROM customer_data ORDER BY SHORT_NAME, ID'
        )->fetchAll(PDO::FETCH_ASSOC);
        [$representative, $members] = self::groupFactories($customers);
        $customers = array_values(array_filter($customers, static function (array $row) use ($representative): bool {
            return $representative[(int) $row['ID']] === (int) $row['ID'];
        }));

        return [
            'users' => array_map(static function (array $user) use ($access, $representative): array {
                $id = (int) $user['ID'];
                return [
                    'id' => $id,
                    'fullname' => $user['fullname'] === null ? null : (string) $user['fullname'],
                    'email' => $user['email'] === null ? null : (string) $user['email'],
                    'posit' => $user['posit'] === null ? null : (string) $user['posit'],
                    'customer_ids' => array_values(array_unique(array_map(static function (int $customerId) use ($representative): int {
                        return $representative[$customerId] ?? $customerId;
                    }, $access[$id] ?? []))),
                ];
            }, $users),
            'customers' => array_map(static function (array $row): array {
                return [
                    'id' => (int) $row['ID'],
                    'short_name' => $row['SHORT_NAME'] === null ? null : (string) $row['SHORT_NAME'],
                    'full_name' => $row['FULL_NAME'] === null ? null : (string) $row['FULL_NAME'],
                    'province' => $row['PROVINCE'] === null ? null : (string) $row['PROVINCE'],
                ];
            }, $customers),
        ];
    }

    /**
     * Make exactly $customerIds the user's active factories (rows are deactivated, never deleted).
     * @param list<int> $customerIds
     * @throws InvalidArgumentException unknown Operation user or factory
     */
    public function replace(int $userId, array $customerIds): void
    {
        $statement = $this->userRead->prepare("SELECT 1 FROM users WHERE ID = :id AND role = 'Operation' AND registered_by = 'auto365auth'");
        $statement->execute([':id' => $userId]);
        if ($statement->fetchColumn() === false) {
            throw new InvalidArgumentException('Operation user not found.');
        }
        $all = $this->customerRead->query('SELECT ID, SHORT_NAME FROM customer_data ORDER BY SHORT_NAME, ID')
            ->fetchAll(PDO::FETCH_ASSOC);
        $members = self::groupFactories($all)[1];
        $expanded = [];
        foreach ($customerIds as $customerId) {
            foreach ($members[$customerId] ?? [$customerId] as $memberId) {
                $expanded[$memberId] = $memberId;
            }
        }
        $customerIds = array_values($expanded);
        if ($customerIds !== []) {
            $marks = implode(',', array_fill(0, count($customerIds), '?'));
            $statement = $this->customerRead->prepare("SELECT COUNT(*) FROM customer_data WHERE ID IN ($marks)");
            $statement->execute($customerIds);
            if ((int) $statement->fetchColumn() !== count($customerIds)) {
                throw new InvalidArgumentException('Unknown factory in customer_ids.');
            }
        }

        if ($this->write === null) {
            throw new LogicException('Write connection is required.');
        }
        $this->write->beginTransaction();
        try {
            $statement = $this->write->prepare('SELECT customer_id, is_active FROM user_customer_access WHERE user_id = :u');
            $statement->execute([':u' => $userId]);
            $existing = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existing[(int) $row['customer_id']] = (int) $row['is_active'] === 1;
            }
            $insert = $this->write->prepare('INSERT INTO user_customer_access (user_id, customer_id) VALUES (:u, :c)');
            $setActive = $this->write->prepare('UPDATE user_customer_access SET is_active = :a WHERE user_id = :u AND customer_id = :c');
            foreach ($customerIds as $customerId) {
                if (!array_key_exists($customerId, $existing)) {
                    $insert->execute([':u' => $userId, ':c' => $customerId]);
                } elseif (!$existing[$customerId]) {
                    $setActive->execute([':a' => 1, ':u' => $userId, ':c' => $customerId]);
                }
            }
            foreach ($existing as $customerId => $active) {
                if ($active && !in_array($customerId, $customerIds, true)) {
                    $setActive->execute([':a' => 0, ':u' => $userId, ':c' => $customerId]);
                }
            }
            $this->write->commit();
        } catch (Throwable $exception) {
            $this->write->rollBack();
            throw $exception;
        }
    }
}
