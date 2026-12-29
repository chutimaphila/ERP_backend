<?php

declare(strict_types=1);

require_once __DIR__ . '/PaymentDashboardStore.php';

/**
 * Who approves the payment requests of each department (docs/payment-request-api.md).
 * Head = the people with the highest position there, plus a stand-in: a Managing Director (user decision 2026-12-28).
 * A department with only Staff and no stand-in has none.
 * Director = the Managing Director in charge, chosen by the Managing Directors themselves; not chosen = any of them.
 * Departments are those of the spending dashboard: Admin and AdminHR are one (HR&GA).
 */
final class PaymentApprovers
{
    public const DIRECTOR_ROLE = 'Managing Director';
    /** Saved as the stand-in: new requests skip the head step, even where there is a head (user decision 2026-12-29). */
    public const SKIP_HEAD = 0;
    /** highest first; a position not listed here is Staff */
    public const SENIOR_POSITIONS = ['General Manager', 'Manager', 'Assist Manager', 'Supervisor'];

    private PDO $db;
    private PDO $userDb;
    /** @var ?array<string, list<array{userId:int, name:string, position:string}>> department => its named users */
    private ?array $people = null;
    /** @var ?array<string, array<string,mixed>> department => its newest pr_approvers row */
    private ?array $chosen = null;

    /** @param PDO $userDb reads kpattgroup_user.users */
    public function __construct(PDO $accountDb, PDO $userDb)
    {
        $this->db = $accountDb;
        $this->userDb = $userDb;
    }

    /** @param mixed $position */
    public static function isSenior($position): bool
    {
        return in_array(trim((string) $position), self::SENIOR_POSITIONS, true);
    }

    /** @return list<array{userId:int, name:string, position:string}> */
    public function heads(string $role): array
    {
        $department = PaymentDashboardStore::department($role);
        $heads = $this->topPeople($department);
        $standIn = $this->standIn($department);
        if ($standIn !== null && !in_array($standIn, $heads, true)) {
            $heads[] = $standIn;
        }
        return $heads;
    }

    public function skipsHead(string $role): bool
    {
        $standIn = $this->chosen()[PaymentDashboardStore::department($role)]['stand_in_user_id'] ?? null;
        return $standIn !== null && (int) $standIn === self::SKIP_HEAD;
    }

    /** @return list<array{userId:int, name:string, position:string}> the one in charge, or every Managing Director */
    public function directors(string $role): array
    {
        $directors = $this->people()[self::DIRECTOR_ROLE] ?? [];
        $director = $this->find($directors, $this->chosen()[PaymentDashboardStore::department($role)]['director_user_id'] ?? null);
        return $director === null ? $directors : [$director];
    }

    /**
     * The page of the Managing Director.
     * @param list<string> $roles the roles of config/authorization.php
     * @return array{directors:list<array>, departments:list<array>}
     */
    public function overview(array $roles): array
    {
        $directors = $this->people()[self::DIRECTOR_ROLE] ?? [];
        return [
            'directors' => $directors,
            'departments' => array_map(function (string $department) use ($directors): array {
                $row = $this->chosen()[$department] ?? null;
                $standIn = $this->standIn($department);
                $director = $this->find($directors, $row['director_user_id'] ?? null);
                return [
                    'department' => $department,
                    'heads' => $this->topPeople($department),
                    'standInUserId' => $this->skipsHead($department) ? self::SKIP_HEAD : ($standIn['userId'] ?? null),
                    'directorUserId' => $director['userId'] ?? null,
                    'changedBy' => $row['set_by_name'] ?? null,
                    'changedAt' => $row['created_at'] ?? null,
                ];
            }, $this->departments($roles)),
        ];
    }

    /**
     * Adds a row; the older ones stay as the history.
     * @param mixed $body { department, standInUserId: ?int (0 = SKIP_HEAD), directorUserId: ?int }
     * @param list<string> $roles
     */
    public function save($body, array $roles, array $actor, string $now): void
    {
        $department = is_array($body) ? ($body['department'] ?? null) : null;
        if (!is_string($department) || !in_array($department, $this->departments($roles), true)) {
            throw new InvalidArgumentException('Unknown department.');
        }
        $directors = $this->people()[self::DIRECTOR_ROLE] ?? [];
        $standIn = ($body['standInUserId'] ?? null) === self::SKIP_HEAD
            ? ['userId' => self::SKIP_HEAD, 'name' => null]
            : $this->choice($body['standInUserId'] ?? null, $directors, 'standInUserId');
        $director = $this->choice($body['directorUserId'] ?? null, $directors, 'directorUserId');
        $this->db->prepare(
            'INSERT INTO pr_approvers (department, stand_in_user_id, stand_in_name, director_user_id, director_name, set_by_user_id, set_by_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $department, $standIn['userId'] ?? null, $standIn['name'] ?? null, $director['userId'] ?? null, $director['name'] ?? null,
            $actor['id'], $actor['name'], $now,
        ]);
        $this->chosen = null;
    }

    /** @param mixed $value @param list<array> $people */
    private function choice($value, array $people, string $field): ?array
    {
        if ($value === null) {
            return null;
        }
        $person = is_int($value) ? $this->find($people, $value) : null;
        if ($person === null) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        return $person;
    }

    /** @param list<string> $roles @return list<string> */
    private function departments(array $roles): array
    {
        return array_values(array_unique(array_map([PaymentDashboardStore::class, 'department'], array_diff($roles, [self::DIRECTOR_ROLE]))));
    }

    /** @return list<array{userId:int, name:string, position:string}> */
    private function topPeople(string $department): array
    {
        if ($department === self::DIRECTOR_ROLE) {
            return [];
        }
        foreach (self::SENIOR_POSITIONS as $position) {
            $top = array_values(array_filter($this->people()[$department] ?? [], static function (array $person) use ($position): bool {
                return $person['position'] === $position;
            }));
            if ($top !== []) {
                return $top;
            }
        }
        return [];
    }

    /** Someone who is no longer a Managing Director no longer stands in. */
    private function standIn(string $department): ?array
    {
        return $this->find($this->people()[self::DIRECTOR_ROLE] ?? [], $this->chosen()[$department]['stand_in_user_id'] ?? null);
    }

    /** @param list<array> $people @param mixed $userId */
    private function find(array $people, $userId): ?array
    {
        foreach ($people as $person) {
            if ($userId !== null && $person['userId'] === (int) $userId) {
                return $person;
            }
        }
        return null;
    }

    /** Accounts without a name are unused leftovers: they cannot be anyone's head. */
    private function people(): array
    {
        if ($this->people === null) {
            $this->people = [];
            foreach ($this->userDb->query(
                "SELECT ID, TRIM(fullname) AS name, TRIM(role) AS role, TRIM(COALESCE(posit, '')) AS posit FROM kpattgroup_user.users WHERE TRIM(COALESCE(fullname, '')) <> '' ORDER BY name, ID"
            )->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $this->people[PaymentDashboardStore::department((string) $row['role'])][] = [
                    'userId' => (int) $row['ID'], 'name' => (string) $row['name'], 'position' => (string) $row['posit'],
                ];
            }
        }
        return $this->people;
    }

    private function chosen(): array
    {
        if ($this->chosen === null) {
            $rows = $this->db->query('SELECT * FROM pr_approvers WHERE id IN (SELECT MAX(id) FROM pr_approvers GROUP BY department)')->fetchAll(PDO::FETCH_ASSOC);
            $this->chosen = array_column($rows, null, 'department');
        }
        return $this->chosen;
    }
}
