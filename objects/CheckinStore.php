<?php

declare(strict_types=1);

require_once __DIR__ . '/Driver.php';

final class CheckinNotFound extends RuntimeException {}
final class CheckinConflict extends RuntimeException {}
final class CheckinForbidden extends RuntimeException {}

/**
 * Check-in rounds in kpattgroup_checkin (docs/checkin-api.md).
 * Employee and factory data are read from kpattgroup_admin.employee_mt and kpattgroup_mk.customer_data
 * through the same connection (same server and account), so a scan can match the card in one query.
 */
final class CheckinStore
{
    private const EMPLOYEE_TABLE = 'kpattgroup_admin.employee_mt';
    private const CUSTOMER_TABLE = 'kpattgroup_mk.customer_data';
    private const NAME_SQL = "TRIM(CONCAT(COALESCE(TRIM(TITLE_NAME), ''), COALESCE(TRIM(FNAME), ''), ' ', COALESCE(TRIM(LNAME), '')))";
    private const RFID_SQL = "TRIM(LEADING '0' FROM TRIM(RFID))";
    private const USER_TABLE = 'kpattgroup_user.users';
    private const PARTICIPANT_SQL = "SELECT p.*, NULLIF(TRIM(e.DEPT), '') AS department FROM ck_participants p " .
        'LEFT JOIN ' . self::EMPLOYEE_TABLE . ' e ON e.ID = p.employee_id';
    /** Roles that may change each other's rounds; everyone else only their own. */
    private const SHARED_EDITOR_ROLES = ['Admin', 'AdminHR'];

    private PDO $db;

    public function __construct(PDO $checkinDb)
    {
        $this->db = $checkinDb;
    }

    /**
     * Factories for the create form. driverCounts splits driverCount by EMPLOYEE_TYPE (KPN, SUB).
     * @return list<array{code:string, shortName:?string, fullName:?string, driverCount:int, driverCounts:array<string,int>}>
     */
    public function factories(): array
    {
        $grouped = $this->db->query(
            'SELECT TRIM(M_CUSTOMER) AS code, TRIM(EMPLOYEE_TYPE) AS type, COUNT(*) AS total FROM ' . self::EMPLOYEE_TABLE .
            ' WHERE RESIGN IS NULL AND TRIM(POSIT) IN (' . self::driverTypes() . ') GROUP BY TRIM(M_CUSTOMER), TRIM(EMPLOYEE_TYPE)'
        )->fetchAll();
        $counts = [];
        foreach ($grouped as $row) {
            // blank, NULL and "-" all mean "no regular factory" in the ERP
            $code = in_array((string) $row['code'], ['', CheckinInput::NO_FACTORY], true) ? CheckinInput::NO_FACTORY : (string) $row['code'];
            $type = in_array($row['type'], CheckinInput::DRIVER_EMPLOYEE_TYPES, true) ? $row['type'] : 'other';
            $counts[$code][$type] = ($counts[$code][$type] ?? 0) + (int) $row['total'];
        }
        $entry = static function (string $code, ?string $short, ?string $full) use ($counts): array {
            $byType = $counts[$code] ?? [];
            return [
                'code' => $code,
                'shortName' => $short,
                'fullName' => $full,
                'driverCount' => array_sum($byType),
                'driverCounts' => ['KPN' => $byType['KPN'] ?? 0, 'SUB' => $byType['SUB'] ?? 0],
            ];
        };
        $factories = [$entry(CheckinInput::NO_FACTORY, null, null)];
        $rows = $this->db->query('SELECT TRIM(CODE) AS code, SHORT_NAME, FULL_NAME FROM ' . self::CUSTOMER_TABLE . ' ORDER BY CODE')->fetchAll();
        foreach ($rows as $row) {
            $factories[] = $entry((string) $row['code'], $row['SHORT_NAME'], $row['FULL_NAME']);
        }
        return $factories;
    }

    /** @return list<array<string, mixed>> every round, newest date first, with progress counts */
    public function listSessions(array $actor): array
    {
        // shortcut: no paging; add a date range filter when rounds reach the thousands.
        $rows = $this->db->query(
            'SELECT s.*, COUNT(p.id) AS total, COUNT(p.checked_in_at) AS checked FROM ck_sessions s ' .
            'LEFT JOIN ck_participants p ON p.session_id = s.id GROUP BY s.id ORDER BY s.session_date DESC, s.id DESC'
        )->fetchAll();
        $roles = $this->userRoles(array_column($rows, 'created_by_user_id'));
        $shared = $this->db->prepare('SELECT session_id FROM ck_session_shares WHERE user_id = ?');
        $shared->execute([$actor['id']]);
        $sharedIds = array_flip(array_map('intval', $shared->fetchAll(PDO::FETCH_COLUMN)));
        return array_map(static function (array $row) use ($actor, $roles, $sharedIds): array {
            return self::sessionView($row, $actor, $roles[(int) $row['created_by_user_id']] ?? null, isset($sharedIds[(int) $row['id']]));
        }, $rows);
    }

    /** @return array{id:int, total:int} */
    public function createSession(array $input, array $actor): array
    {
        $codes = $input['customerCodes'];
        $factoryCodes = array_values(array_diff($codes, [CheckinInput::NO_FACTORY]));
        if ($factoryCodes !== []) {
            $found = $this->db->prepare('SELECT TRIM(CODE) FROM ' . self::CUSTOMER_TABLE . ' WHERE TRIM(CODE) IN (' . self::marks($factoryCodes) . ')');
            $found->execute($factoryCodes);
            $unknown = array_diff($factoryCodes, $found->fetchAll(PDO::FETCH_COLUMN));
            if ($unknown !== []) {
                throw new InvalidArgumentException('Unknown factory: ' . implode(', ', $unknown) . '.');
            }
        }
        $employees = $this->employees($input['audience'], $codes, $input['driverTypes']);
        if ($employees === []) {
            throw new InvalidArgumentException('No active employees match this selection.');
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT INTO ck_sessions (title, session_date, location, remarks, audience, customer_codes, driver_types, status, created_by_user_id, created_by_name, created_at) ' .
                'VALUES (?, ?, ?, ?, ?, ?, ?, \'open\', ?, ?, ?)'
            )->execute([
                $input['title'], $input['sessionDate'], $input['location'], $input['remarks'], $input['audience'],
                $codes === [] ? null : implode(',', $codes),
                $input['driverTypes'] === [] ? null : implode(',', $input['driverTypes']), $actor['id'], $actor['name'], self::now(),
            ]);
            $id = (int) $this->db->lastInsertId();
            foreach (array_chunk($employees, 200) as $chunk) {
                $values = [];
                foreach ($chunk as $employee) {
                    array_push($values, $id, $employee['id'], $employee['code'], $employee['name'], $employee['position'], $employee['customer']);
                }
                $this->db->prepare(
                    'INSERT INTO ck_participants (session_id, employee_id, employee_code, full_name, position, customer_code) VALUES ' .
                    implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?)'))
                )->execute($values);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
        return ['id' => $id, 'total' => count($employees)];
    }

    /** @return array<string, mixed> the round with its name list */
    public function session(int $id, array $actor): array
    {
        $statement = $this->db->prepare(
            'SELECT s.*, COUNT(p.id) AS total, COUNT(p.checked_in_at) AS checked FROM ck_sessions s ' .
            'LEFT JOIN ck_participants p ON p.session_id = s.id WHERE s.id = ? GROUP BY s.id'
        );
        $statement->execute([$id]);
        $row = $statement->fetch();
        if ($row === false) {
            throw new CheckinNotFound('Check-in round not found.');
        }
        $participants = $this->db->prepare(self::PARTICIPANT_SQL . ' WHERE p.session_id = ? ORDER BY p.customer_code, p.employee_code, p.id');
        $participants->execute([$id]);
        $factories = $this->factoryNames();
        $roles = $this->userRoles([$row['created_by_user_id']]);
        $shares = $this->shares($id);
        $view = self::sessionView(
            $row, $actor, $roles[(int) $row['created_by_user_id']] ?? null, in_array($actor['id'], array_column($shares, 'userId'), true)
        );
        $view['sharedWith'] = $shares;
        $view['participants'] = array_map(static function (array $participant) use ($factories): array {
            return self::participantView($participant, $factories);
        }, $participants->fetchAll());
        return $view;
    }

    /**
     * Matches a card against the round's names by the employee's current RFID.
     * result: checked (newly), already, not_in_list (a known employee outside this round),
     * unknown (no active employee has this card), ambiguous (the card belongs to several names in the round).
     * @return array{result:string, participant?:array<string, mixed>, name?:string}
     */
    public function scan(int $sessionId, string $tag, array $actor): array
    {
        $this->assertEditable($sessionId, $actor, true, true);
        $match = $this->db->prepare(
            'SELECT p.id FROM ck_participants p JOIN ' . self::EMPLOYEE_TABLE . ' e ON e.ID = p.employee_id ' .
            'WHERE p.session_id = ? AND ' . self::RFID_SQL . ' = ?'
        );
        $match->execute([$sessionId, $tag]);
        $ids = $match->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) > 1) {
            return ['result' => 'ambiguous'];
        }
        if (count($ids) === 1) {
            $update = $this->db->prepare(
                'UPDATE ck_participants SET checked_in_at = ?, check_method = \'rfid\', checked_by_user_id = ?, checked_by_name = ? ' .
                'WHERE id = ? AND checked_in_at IS NULL'
            );
            $update->execute([self::now(), $actor['id'], $actor['name'], (int) $ids[0]]);
            return [
                'result' => $update->rowCount() === 1 ? 'checked' : 'already',
                'participant' => self::participantView($this->participantRow((int) $ids[0]), $this->factoryNames()),
            ];
        }
        $employee = $this->db->prepare('SELECT ' . self::NAME_SQL . ' FROM ' . self::EMPLOYEE_TABLE . ' WHERE RESIGN IS NULL AND ' . self::RFID_SQL . ' = ? LIMIT 2');
        $employee->execute([$tag]);
        $names = $employee->fetchAll(PDO::FETCH_COLUMN);
        return count($names) === 1 ? ['result' => 'not_in_list', 'name' => (string) $names[0]] : ['result' => 'unknown'];
    }

    /**
     * Manual check (forgotten card) with an optional remark, or undo (clears the remark).
     * @return array<string, mixed> the participant
     */
    public function mark(int $participantId, bool $checked, array $actor, ?string $remark = null): array
    {
        $row = $this->participantRow($participantId);
        $this->assertEditable((int) $row['session_id'], $actor, true, true);
        if ($checked) {
            $this->db->prepare(
                'UPDATE ck_participants SET checked_in_at = ?, check_method = \'manual\', checked_by_user_id = ?, checked_by_name = ?, check_remark = ? ' .
                'WHERE id = ? AND checked_in_at IS NULL'
            )->execute([self::now(), $actor['id'], $actor['name'], $remark, $participantId]);
        } else {
            $this->db->prepare(
                'UPDATE ck_participants SET checked_in_at = NULL, check_method = NULL, checked_by_user_id = NULL, checked_by_name = NULL, check_remark = NULL WHERE id = ?'
            )->execute([$participantId]);
        }
        return self::participantView($this->participantRow($participantId), $this->factoryNames());
    }

    /** Open or close a round (see canEdit). */
    public function setStatus(int $id, bool $open, array $actor): void
    {
        $this->assertEditable($id, $actor, false);
        $this->db->prepare('UPDATE ck_sessions SET status = ?, closed_at = ? WHERE id = ?')
            ->execute([$open ? 'open' : 'closed', $open ? null : self::now(), $id]);
    }

    /** Renames a round and changes its location; the names and other fields stay (see canEdit). */
    public function updateDetails(int $id, array $details, array $actor): void
    {
        $this->assertEditable($id, $actor, false);
        $this->db->prepare('UPDATE ck_sessions SET title = ?, location = ? WHERE id = ?')
            ->execute([$details['title'], $details['location'], $id]);
    }

    /** Deletes a round and its names (ON DELETE CASCADE) (see canEdit). */
    public function deleteSession(int $id, array $actor): void
    {
        $this->assertEditable($id, $actor, false);
        $this->db->prepare('DELETE FROM ck_sessions WHERE id = ?')->execute([$id]);
    }

    /**
     * Users a round can be shared with: everyone whose role holds checkin.use, except the actor.
     * @param list<string> $roles roles that hold checkin.use (config/authorization.php)
     * @return list<array{userId:int, name:string, role:string}>
     */
    public function shareCandidates(array $roles, array $actor): array
    {
        if ($roles === []) {
            return [];
        }
        $statement = $this->db->prepare(
            'SELECT ID, TRIM(fullname) AS name, TRIM(role) AS role FROM ' . self::USER_TABLE .
            ' WHERE TRIM(role) IN (' . self::marks($roles) . ") AND TRIM(COALESCE(fullname, '')) <> '' AND ID <> ? ORDER BY name, ID"
        );
        $statement->execute(array_merge($roles, [$actor['id']]));
        return array_map(static function (array $row): array {
            return ['userId' => (int) $row['ID'], 'name' => (string) $row['name'], 'role' => (string) $row['role']];
        }, $statement->fetchAll());
    }

    /**
     * Replaces the list of users who may scan and tick this round (see canEdit for who may share).
     * @param list<int> $userIds
     * @param list<string> $roles roles that hold checkin.use
     * @return list<array{userId:int, name:string}>
     */
    public function setShares(int $sessionId, array $userIds, array $roles, array $actor): array
    {
        $this->assertEditable($sessionId, $actor, false);
        $eligible = [];
        foreach ($this->shareCandidates($roles, $actor) as $candidate) {
            $eligible[$candidate['userId']] = $candidate['name'];
        }
        $unknown = array_diff($userIds, array_keys($eligible));
        if ($unknown !== []) {
            throw new InvalidArgumentException('These users cannot use check-in: ' . implode(', ', $unknown) . '.');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM ck_session_shares WHERE session_id = ?')->execute([$sessionId]);
            $insert = $this->db->prepare(
                'INSERT INTO ck_session_shares (session_id, user_id, user_name, shared_by_user_id, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($userIds as $userId) {
                $insert->execute([$sessionId, $userId, mb_substr($eligible[$userId], 0, 300), $actor['id'], self::now()]);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
        return $this->shares($sessionId);
    }

    /** @return list<array{userId:int, name:string}> */
    private function shares(int $sessionId): array
    {
        $statement = $this->db->prepare('SELECT user_id, user_name FROM ck_session_shares WHERE session_id = ? ORDER BY user_name, user_id');
        $statement->execute([$sessionId]);
        return array_map(static function (array $row): array {
            return ['userId' => (int) $row['user_id'], 'name' => (string) $row['user_name']];
        }, $statement->fetchAll());
    }

    /** @return list<array{id:int, code:?string, name:string, position:?string, customer:?string}> */
    private function employees(string $audience, array $codes, array $types): array
    {
        $staff = '(POSIT IS NULL OR TRIM(POSIT) NOT IN (' . self::driverTypes() . '))';
        $params = [];
        $drivers = ['TRIM(POSIT) IN (' . self::driverTypes() . ')'];
        if ($types !== []) {
            $drivers[] = 'TRIM(EMPLOYEE_TYPE) IN (' . self::marks($types) . ')';
            $params = $types;
        }
        $factoryCodes = array_values(array_diff($codes, [CheckinInput::NO_FACTORY]));
        $factory = [];
        if ($factoryCodes !== []) {
            $factory[] = 'TRIM(M_CUSTOMER) IN (' . self::marks($factoryCodes) . ')';
            $params = array_merge($params, $factoryCodes);
        }
        if (in_array(CheckinInput::NO_FACTORY, $codes, true)) {
            $factory[] = "(M_CUSTOMER IS NULL OR TRIM(M_CUSTOMER) IN ('', '-'))";
        }
        if ($factory !== []) {
            $drivers[] = '(' . implode(' OR ', $factory) . ')';
        }
        $where = [
            'staff' => $staff,
            'driver' => '(' . implode(' AND ', $drivers) . ')',
            'all' => '1 = 1', // everyone still employed
        ][$audience];
        $statement = $this->db->prepare(
            'SELECT ID, TRIM(EMPLOYEE_CODE) AS code, ' . self::NAME_SQL . ' AS name, TRIM(POSIT) AS position, NULLIF(TRIM(M_CUSTOMER), \'\') AS customer ' .
            'FROM ' . self::EMPLOYEE_TABLE . ' WHERE RESIGN IS NULL AND ' . $where . ' ORDER BY M_CUSTOMER, EMPLOYEE_CODE'
        );
        $statement->execute($params);
        return array_map(static function (array $row): array {
            $code = $row['code'] === '' ? null : $row['code'];
            return [
                'id' => (int) $row['ID'],
                'code' => $code === null ? null : mb_substr($code, 0, 20),
                'name' => mb_substr($row['name'] !== '' ? $row['name'] : ($code ?? 'ID ' . $row['ID']), 0, 300),
                'position' => $row['position'] === '' || $row['position'] === null ? null : mb_substr($row['position'], 0, 50),
                // '-' is used in the ERP for "no factory"; only real codes fit the 5-char column
                'customer' => $row['customer'] === null || $row['customer'] === '-' ? null : mb_substr($row['customer'], 0, 5),
            ];
        }, $statement->fetchAll());
    }

    /**
     * Closing, deleting and sharing need canEdit. Scanning and ticking ($allowShared) also accept a user
     * the round is shared with, and need an open round.
     */
    private function assertEditable(int $sessionId, array $actor, bool $mustBeOpen, bool $allowShared = false): void
    {
        $statement = $this->db->prepare('SELECT created_by_user_id, status FROM ck_sessions WHERE id = ?');
        $statement->execute([$sessionId]);
        $row = $statement->fetch();
        if ($row === false) {
            throw new CheckinNotFound('Check-in round not found.');
        }
        $owner = (int) $row['created_by_user_id'];
        if (!self::canEdit($owner, $this->userRoles([$owner])[$owner] ?? null, $actor)
            && !($allowShared && $this->isSharedWith($sessionId, $actor['id']))) {
            throw new CheckinForbidden('Only the creator of this round can change it (Admin and AdminHR share theirs).');
        }
        if ($mustBeOpen && $row['status'] !== 'open') {
            throw new CheckinConflict('This check-in round is closed.');
        }
    }

    /**
     * The creator, or Admin/AdminHR on a round created by Admin/AdminHR. The creator's role is read
     * now from kpattgroup_user.users, so a creator who leaves those roles no longer shares their rounds.
     */
    public static function canEdit(int $ownerId, ?string $ownerRole, array $actor): bool
    {
        return $ownerId === $actor['id']
            || (in_array($actor['role'], self::SHARED_EDITOR_ROLES, true) && in_array($ownerRole, self::SHARED_EDITOR_ROLES, true));
    }

    private function isSharedWith(int $sessionId, int $userId): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM ck_session_shares WHERE session_id = ? AND user_id = ?');
        $statement->execute([$sessionId, $userId]);
        return $statement->fetchColumn() !== false;
    }

    /** @return array<int, string> users.ID => trimmed role, for the given IDs */
    private function userRoles(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $statement = $this->db->prepare('SELECT ID, TRIM(role) FROM ' . self::USER_TABLE . ' WHERE ID IN (' . self::marks($ids) . ')');
        $statement->execute($ids);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @return array<string, mixed> */
    private function participantRow(int $id): array
    {
        $statement = $this->db->prepare(self::PARTICIPANT_SQL . ' WHERE p.id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        if ($row === false) {
            throw new CheckinNotFound('Participant not found.');
        }
        return $row;
    }

    /** @return array<string, array{0:?string, 1:?string}> customer code => [short name, full name] */
    private function factoryNames(): array
    {
        $names = [];
        foreach ($this->db->query('SELECT TRIM(CODE) AS code, SHORT_NAME, FULL_NAME FROM ' . self::CUSTOMER_TABLE)->fetchAll() as $row) {
            $names[(string) $row['code']] = [$row['SHORT_NAME'], $row['FULL_NAME']];
        }
        return $names;
    }

    /** @return array<string, mixed> */
    private static function sessionView(array $row, array $actor, ?string $ownerRole, bool $sharedWithMe): array
    {
        $canEdit = self::canEdit((int) $row['created_by_user_id'], $ownerRole, $actor);
        return [
            'id' => (int) $row['id'],
            'title' => $row['title'],
            'sessionDate' => $row['session_date'],
            'location' => $row['location'],
            'remarks' => $row['remarks'],
            'audience' => $row['audience'],
            'customerCodes' => $row['customer_codes'] === null ? [] : explode(',', $row['customer_codes']),
            'driverTypes' => ($row['driver_types'] ?? null) === null ? [] : explode(',', $row['driver_types']),
            'status' => $row['status'],
            'createdByName' => $row['created_by_name'],
            'createdByMe' => (int) $row['created_by_user_id'] === $actor['id'],
            'canEdit' => $canEdit,
            // may scan and tick: an editor, or a user the round is shared with
            'canCheck' => $canEdit || $sharedWithMe,
            'createdAt' => $row['created_at'],
            'closedAt' => $row['closed_at'],
            'total' => (int) $row['total'],
            'checked' => (int) $row['checked'],
        ];
    }

    /** @return array<string, mixed> */
    public static function participantView(array $row, array $factories): array
    {
        $factory = $row['customer_code'] === null ? [null, null] : ($factories[$row['customer_code']] ?? [null, null]);
        return [
            'id' => (int) $row['id'],
            'employeeCode' => $row['employee_code'],
            'fullName' => $row['full_name'],
            'position' => $row['position'],
            'customerCode' => $row['customer_code'],
            'factoryName' => $factory[0],
            'factoryFullName' => $factory[1],
            // live from employee_mt; null once the employee has resigned
            'department' => $row['department'] ?? null,
            // same rule as the round's audience: drivers are the Driver::DRIVER_TYPES positions
            'isDriver' => in_array($row['position'], Driver::DRIVER_TYPES, true),
            'checkedInAt' => $row['checked_in_at'],
            'checkMethod' => $row['check_method'],
            'checkedByName' => $row['checked_by_name'],
            // manual ticks only (migration 20261224_checkin_check_remark.sql)
            'checkRemark' => $row['check_remark'] ?? null,
        ];
    }

    private static function driverTypes(): string
    {
        return "'" . implode("', '", Driver::DRIVER_TYPES) . "'";
    }

    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
