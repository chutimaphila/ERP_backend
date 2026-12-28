<?php

declare(strict_types=1);

require_once __DIR__ . '/AccountDutyStore.php';
require_once __DIR__ . '/PaymentRequestInput.php';

final class PaymentRequestNotFound extends RuntimeException {}
final class PaymentRequestConflict extends RuntimeException {}
final class PaymentRequestForbidden extends RuntimeException {}

/**
 * Payment requests in kpattgroup_account (docs/payment-request-api.md): owner -> Account reviewer -> Managing Director ->
 * chosen Account user. The Account users' part comes from their duties (AccountDutyStore), passed in as $actor['duties'].
 * Every rule about who sees or does what lives here; the pages only follow the returned "can" flags.
 */
final class PaymentRequestStore
{
    public const APPROVER_ROLE = 'Managing Director';
    public const ACCOUNT_ROLE = AccountDutyStore::ROLE;
    /** Plays every part so the whole flow can be tested by one person (user decision 2026-12-27). */
    public const TEST_ROLE = 'AdminIT';
    private const USER_TABLE = 'kpattgroup_user.users';
    private const OWNER_EDITABLE = ['draft', 'returned'];
    /** the chosen accountant works on it */
    private const WITH_ACCOUNTANT = ['approved', 'processing'];
    private const MAX_FILES = 20;
    /** pr_requests columns whose changes are logged when the reviewer or the accountant edits */
    private const LOGGED = [
        'title', 'expense_type', 'expense_type_other', 'pay_method', 'bank_name', 'account_name', 'account_number', 'total',
    ];

    private PDO $db;
    private PDO $userDb;
    private AccountDutyStore $duties;

    /** @param PDO $userDb reads kpattgroup_user.users; the account database's own user cannot */
    public function __construct(PDO $accountDb, PDO $userDb)
    {
        $this->db = $accountDb;
        $this->userDb = $userDb;
        $this->duties = new AccountDutyStore($accountDb);
    }

    /** @return list<array<string,mixed>> everything the actor may see, newest first */
    public function listRequests(array $actor): array
    {
        // shortcut: no paging; add a date range filter when requests reach the thousands.
        $where = 'owner_user_id = ?';
        $values = [$actor['id']];
        if (self::isApprover($actor) || self::isReviewer($actor)) {
            $where .= ' OR submitted_at IS NOT NULL';
        } elseif ($actor['role'] === self::ACCOUNT_ROLE) {
            $where .= ' OR accountant_user_id = ?';
            $values[] = $actor['id'];
        }
        $statement = $this->db->prepare(
            "SELECT r.*, (SELECT MAX(l.created_at) FROM pr_logs l WHERE l.request_id = r.id AND l.action = 'complete') AS completed_at " .
            "FROM pr_requests r WHERE {$where} ORDER BY r.id DESC"
        );
        $statement->execute($values);
        return array_map(static function (array $row) use ($actor): array {
            return self::summary($row, $actor) + ['completedAt' => $row['completed_at']];
        }, $statement->fetchAll());
    }

    /** @return array<string,mixed> the request with items, files, log and the actor's "can" flags */
    public function request(int $id, array $actor): array
    {
        $row = $this->visible($id, $actor);
        $status = $row['status'];
        $ownerTurn = self::isOwner($row, $actor) && in_array($status, self::OWNER_EDITABLE, true);
        $reviewerTurn = self::isReviewer($actor) && $status === 'submitted';
        $approverTurn = self::isApprover($actor) && $status === 'reviewed';
        $accountTurn = self::isAccountant($row, $actor) && in_array($status, self::WITH_ACCOUNTANT, true);
        return self::summary($row, $actor) + [
            'ownerPosition' => $row['owner_position'],
            'expenseTypeOther' => $row['expense_type_other'],
            'payMethod' => $row['pay_method'],
            'bankName' => $row['bank_name'],
            'accountName' => $row['account_name'],
            'accountNumber' => $row['account_number'],
            'reviewerName' => $row['reviewer_name'],
            'approverName' => $row['approver_name'],
            'paidAmount' => $row['paid_amount'] === null ? null : self::money($row['paid_amount']),
            'items' => array_map(static function (array $item): array {
                return [
                    'description' => $item['description'],
                    'quantity' => (string) $item['quantity'],
                    'unitPrice' => (string) $item['unit_price'],
                    'amount' => (string) $item['amount'],
                    'remark' => $item['remark'],
                ];
            }, $this->items($id)),
            'files' => array_map(static function (array $file): array {
                return ['id' => (int) $file['id'], 'name' => $file['original_name'], 'mimeType' => $file['mime_type'], 'size' => (int) $file['size']];
            }, $this->files($id)),
            'log' => $this->log($id),
            'can' => [
                'edit' => $ownerTurn || $reviewerTurn || $accountTurn,
                'submit' => $ownerTurn,
                'review' => $reviewerTurn,
                'return' => $reviewerTurn || $approverTurn,
                'approve' => $approverTurn,
                'assign' => self::isApprover($actor) && in_array($status, self::WITH_ACCOUNTANT, true),
                'start' => $accountTurn && $status === 'approved',
                'complete' => $accountTurn,
            ],
        ];
    }

    /**
     * Creates (id null) or updates a request. The owner's edits are not logged; the reviewer's and the accountant's are.
     * @param array $input PaymentRequestInput::form()
     * @return array{id:int, removedFiles:list<string>} stored names whose bytes the caller may delete
     */
    public function save(array $input, array $actor): array
    {
        return $this->transaction(function () use ($input, $actor): array {
            $now = self::now();
            $fields = $input['fields'];
            if ($input['id'] === null) {
                if ($input['removeFileIds'] !== []) {
                    throw new InvalidArgumentException('Invalid removeFileIds.');
                }
                $values = $fields + [
                    'request_no' => $this->nextNumber(),
                    'status' => 'draft',
                    'owner_user_id' => $actor['id'],
                    'owner_name' => $actor['name'],
                    'owner_position' => self::position($actor),
                    'department' => $actor['role'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $columns = array_keys($values);
                $this->db->prepare(
                    'INSERT INTO pr_requests (' . implode(', ', $columns) . ') VALUES (' . self::marks($columns) . ')'
                )->execute(array_values($values));
                $id = (int) $this->db->lastInsertId();
                $this->writeItems($id, $input['items']);
                return ['id' => $id, 'removedFiles' => []];
            }

            $id = $input['id'];
            $row = $this->lockEditable($id, $actor);
            $byAccount = !in_array($row['status'], self::OWNER_EDITABLE, true);
            if ($byAccount) {
                $fields['due_date'] = $row['due_date']; // only the owner sets it (user decision 2026-12-28)
            }
            $before = $this->items($id);
            $files = $this->files($id);
            $removed = array_values(array_filter($files, static function (array $file) use ($input): bool {
                return in_array((int) $file['id'], $input['removeFileIds'], true);
            }));
            if (count($removed) !== count($input['removeFileIds'])) {
                throw new InvalidArgumentException('Invalid removeFileIds.');
            }
            if ($byAccount) {
                PaymentRequestInput::assertComplete($fields, $input['items'], count($files) - count($removed));
            }

            $sets = implode(', ', array_map(static function (string $column): string {
                return "{$column} = ?";
            }, array_keys($fields)));
            $this->db->prepare("UPDATE pr_requests SET {$sets}, updated_at = ? WHERE id = ?")
                ->execute(array_merge(array_values($fields), [$now, $id]));
            $this->db->prepare('DELETE FROM pr_items WHERE request_id = ?')->execute([$id]);
            $this->writeItems($id, $input['items']);

            $deletable = [];
            foreach ($removed as $file) {
                if ($row['submitted_at'] === null) {
                    $this->db->prepare('DELETE FROM pr_files WHERE id = ?')->execute([$file['id']]);
                    $deletable[] = $file['stored_name'];
                } else {
                    // someone may have decided on this evidence already: hide it, keep the bytes
                    $this->db->prepare('UPDATE pr_files SET removed_at = ? WHERE id = ?')->execute([$now, $file['id']]);
                }
            }

            if ($byAccount) {
                $changes = self::changes($row, $fields, $before, $input['items']);
                foreach ($removed as $file) {
                    $changes[] = ['field' => 'file', 'before' => $file['original_name'], 'after' => null];
                }
                if ($changes !== []) {
                    $this->writeLog($id, 'edit', null, $actor, $changes);
                }
            }
            return ['id' => $id, 'removedFiles' => $deletable];
        });
    }

    /** Throws unless the actor may add a file now, so nothing is written to disk for a refused upload. */
    public function assertCanAddFile(int $id, array $actor): void
    {
        $this->transaction(function () use ($id, $actor): void {
            $this->lockForNewFile($id, $actor);
        });
    }

    /** @param array{name:string, mime:string, size:int} $stored @return array{id:int, name:string, mimeType:string, size:int} */
    public function addFile(int $id, string $originalName, array $stored, array $actor): array
    {
        return $this->transaction(function () use ($id, $originalName, $stored, $actor): array {
            $row = $this->lockForNewFile($id, $actor);
            $this->db->prepare(
                'INSERT INTO pr_files (request_id, original_name, stored_name, mime_type, size, uploaded_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$id, $originalName, $stored['name'], $stored['mime'], $stored['size'], $actor['id'], self::now()]);
            $fileId = (int) $this->db->lastInsertId();
            if (!in_array($row['status'], self::OWNER_EDITABLE, true)) {
                $this->writeLog($id, 'edit', null, $actor, [['field' => 'file', 'before' => null, 'after' => $originalName]]);
            }
            return ['id' => $fileId, 'name' => $originalName, 'mimeType' => $stored['mime'], 'size' => $stored['size']];
        });
    }

    /** @return array{stored_name:string, original_name:string, mime_type:string} */
    public function file(int $fileId, array $actor): array
    {
        $statement = $this->db->prepare('SELECT * FROM pr_files WHERE id = ? AND removed_at IS NULL');
        $statement->execute([$fileId]);
        $file = $statement->fetch();
        if ($file === false) {
            throw new PaymentRequestNotFound('File not found.');
        }
        $this->visible((int) $file['request_id'], $actor);
        return $file;
    }

    /** @param array{id:int, action:string, note:?string, accountantId:?int, paidAmount:?string} $input */
    public function act(array $input, array $actor): void
    {
        $this->transaction(function () use ($input, $actor): void {
            $id = $input['id'];
            $row = $this->visible($id, $actor, true);
            $action = $input['action'];
            // action => [who may press it, from which statuses, the new status]
            $rules = [
                'submit' => [self::isOwner($row, $actor), self::OWNER_EDITABLE, 'submitted'],
                'review' => [self::isReviewer($actor), ['submitted'], 'reviewed'],
                'return' => [
                    self::isReviewer($actor) || self::isApprover($actor),
                    // each returns only what waits for them; AdminIT plays both
                    array_merge(self::isReviewer($actor) ? ['submitted'] : [], self::isApprover($actor) ? ['reviewed'] : []),
                    'returned',
                ],
                'approve' => [self::isApprover($actor), ['reviewed'], 'approved'],
                'assign' => [self::isApprover($actor), self::WITH_ACCOUNTANT, $row['status']],
                'start' => [self::isAccountant($row, $actor), ['approved'], 'processing'],
                'complete' => [self::isAccountant($row, $actor), self::WITH_ACCOUNTANT, 'done'],
            ];
            [$allowed, $from, $status] = $rules[$action];
            if (!$allowed) {
                throw new PaymentRequestForbidden('You cannot do this on this request.');
            }
            if (!in_array($row['status'], $from, true)) {
                throw new PaymentRequestConflict('The request has already moved on.');
            }

            $changes = null;
            $now = self::now();
            $set = ['status' => $status, 'updated_at' => $now];
            if ($action === 'submit') {
                PaymentRequestInput::assertComplete($row, $this->items($id), count($this->files($id)));
                if ($row['due_date'] === null || $row['due_date'] < substr($now, 0, 10)) {
                    throw new PaymentRequestIncomplete('due_date must be today or later.');
                }
                $set['submitted_at'] = $row['submitted_at'] ?? $now;
            } elseif ($action === 'review') {
                $set += ['reviewer_user_id' => $actor['id'], 'reviewer_name' => $actor['name']];
            } elseif ($action === 'approve') {
                $accountant = $this->accountant((int) $input['accountantId'], $actor);
                $set += [
                    'approver_user_id' => $actor['id'], 'approver_name' => $actor['name'],
                    'accountant_user_id' => $accountant['userId'], 'accountant_name' => $accountant['name'],
                ];
            } elseif ($action === 'assign') {
                $accountant = $this->accountant((int) $input['accountantId'], $actor);
                $set += ['accountant_user_id' => $accountant['userId'], 'accountant_name' => $accountant['name']];
                $changes = [['field' => 'accountant', 'before' => $row['accountant_name'], 'after' => $accountant['name']]];
            } elseif ($action === 'complete') {
                if ($input['note'] === null && $input['paidAmount'] !== self::money($row['total'])) {
                    throw new PaymentRequestIncomplete('A note is required when the paid amount differs from the total.');
                }
                $set['paid_amount'] = $input['paidAmount'];
                $changes = [['field' => 'paid_amount', 'before' => null, 'after' => $input['paidAmount']]];
            }
            $columns = implode(', ', array_map(static function (string $column): string {
                return "{$column} = ?";
            }, array_keys($set)));
            $this->db->prepare("UPDATE pr_requests SET {$columns} WHERE id = ?")->execute(array_merge(array_values($set), [$id]));
            $logged = $action === 'submit' && $row['submitted_at'] !== null ? 'resubmit' : $action;
            $this->writeLog($id, $logged, $input['note'], $actor, $changes);
        });
    }

    /** Account users the approver can choose from. @return list<array{userId:int, name:string, position:?string}> */
    public function accountants(array $actor): array
    {
        if (!self::isApprover($actor)) {
            throw new PaymentRequestForbidden('Only the approver chooses the accountant.');
        }
        return $this->accountUsers($actor);
    }

    /**
     * The people page of จัดการสิทธิ์พนักงาน: every Account user, then anyone else still holding unpaid requests
     * (they left the department), so that work can be handed over.
     * @return list<array{userId:int, name:string, position:?string, inDepartment:bool, duties:list<string>, openRequests:int}>
     */
    public function accountAccess(): array
    {
        $open = [];
        foreach ($this->db->query(
            "SELECT accountant_user_id, MAX(accountant_name) AS name, COUNT(*) AS requests FROM pr_requests WHERE status IN ('approved', 'processing') GROUP BY accountant_user_id"
        )->fetchAll() as $row) {
            $open[(int) $row['accountant_user_id']] = $row;
        }
        $duties = $this->duties->all();
        $people = [];
        foreach ($this->usersOfRoles([self::ACCOUNT_ROLE]) as $user) {
            $id = $user['userId'];
            $people[] = $user + ['inDepartment' => true, 'duties' => $duties[$id] ?? [], 'openRequests' => (int) ($open[$id]['requests'] ?? 0)];
            unset($open[$id]);
        }
        foreach ($open as $id => $row) {
            $people[] = ['userId' => $id, 'name' => $row['name'], 'position' => null, 'inDepartment' => false, 'duties' => [], 'openRequests' => (int) $row['requests']];
        }
        return $people;
    }

    /** @param mixed $body { userId, duties } */
    public function saveDuties($body, array $actor): void
    {
        $userId = PaymentRequestInput::id(is_array($body) ? ($body['userId'] ?? null) : null, 'userId');
        $duties = $body['duties'] ?? null;
        if (!is_array($duties) || array_filter($duties, 'is_string') !== $duties || array_diff($duties, AccountDutyStore::DUTIES) !== []) {
            throw new InvalidArgumentException('Invalid duties.');
        }
        if (!in_array($userId, array_column($this->usersOfRoles([self::ACCOUNT_ROLE]), 'userId'), true)) {
            throw new InvalidArgumentException('Choose a user of the Account department.');
        }
        $this->transaction(function () use ($userId, $duties, $actor): void {
            if (!in_array('pay', $duties, true)
                && in_array('pay', $this->duties->dutiesOf($userId, self::ACCOUNT_ROLE), true)
                && $this->openRequestsOf($userId) !== []) {
                throw new PaymentRequestConflict('Hand over the unpaid requests first.');
            }
            $this->duties->replace($userId, array_values(array_unique($duties)), $actor, self::now());
        });
    }

    /** Hands every unpaid request of one person to another. @param mixed $body { fromUserId, toUserId } @return int how many */
    public function transferRequests($body, array $actor): int
    {
        $from = PaymentRequestInput::id(is_array($body) ? ($body['fromUserId'] ?? null) : null, 'fromUserId');
        $to = $this->accountant(PaymentRequestInput::id($body['toUserId'] ?? null, 'toUserId'), $actor);
        if ($to['userId'] === $from) {
            throw new InvalidArgumentException('Choose another person.');
        }
        return $this->transaction(function () use ($from, $to, $actor): int {
            $requests = $this->openRequestsOf($from);
            foreach ($requests as $row) {
                $this->db->prepare('UPDATE pr_requests SET accountant_user_id = ?, accountant_name = ?, updated_at = ? WHERE id = ?')
                    ->execute([$to['userId'], $to['name'], self::now(), $row['id']]);
                $this->writeLog((int) $row['id'], 'assign', null, $actor, [['field' => 'accountant', 'before' => $row['accountant_name'], 'after' => $to['name']]]);
            }
            return count($requests);
        });
    }

    /** @return list<array{id:mixed, accountant_name:string}> locked until the transaction ends */
    private function openRequestsOf(int $userId): array
    {
        $statement = $this->db->prepare(
            "SELECT id, accountant_name FROM pr_requests WHERE accountant_user_id = ? AND status IN ('approved', 'processing') ORDER BY id" . $this->lock()
        );
        $statement->execute([$userId]);
        return $statement->fetchAll();
    }

    /** Users with the pay duty; AdminIT is a choice only for an AdminIT approver. @return list<array{userId:int, name:string, position:?string}> */
    private function accountUsers(array $actor): array
    {
        $duties = $this->duties->all();
        $payers = array_values(array_filter($this->usersOfRoles([self::ACCOUNT_ROLE]), static function (array $user) use ($duties): bool {
            return in_array('pay', $duties[$user['userId']] ?? [], true);
        }));
        return $actor['role'] === self::TEST_ROLE ? array_merge($payers, $this->usersOfRoles([self::TEST_ROLE])) : $payers;
    }

    /** @param list<string> $roles @return list<array{userId:int, name:string, position:?string}> */
    private function usersOfRoles(array $roles): array
    {
        $statement = $this->userDb->prepare(
            'SELECT ID, TRIM(fullname) AS name, TRIM(posit) AS posit FROM ' . self::USER_TABLE .
            ' WHERE TRIM(role) IN (' . self::marks($roles) . ") AND TRIM(COALESCE(fullname, '')) <> '' ORDER BY name, ID"
        );
        $statement->execute($roles);
        return array_map(static function (array $row): array {
            return ['userId' => (int) $row['ID'], 'name' => (string) $row['name'], 'position' => ($row['posit'] ?? '') === '' ? null : (string) $row['posit']];
        }, $statement->fetchAll());
    }

    private function accountant(int $userId, array $approver): array
    {
        foreach ($this->accountUsers($approver) as $user) {
            if ($user['userId'] === $userId) {
                return $user;
            }
        }
        throw new InvalidArgumentException('Choose an Account user who prepares payments.');
    }

    private static function isApprover(array $actor): bool
    {
        return in_array($actor['role'], [self::APPROVER_ROLE, self::TEST_ROLE], true);
    }

    private static function isReviewer(array $actor): bool
    {
        return $actor['role'] === self::TEST_ROLE
            || ($actor['role'] === self::ACCOUNT_ROLE && in_array('review', $actor['duties'] ?? [], true));
    }

    private static function isOwner(array $row, array $actor): bool
    {
        return (int) $row['owner_user_id'] === $actor['id'];
    }

    /** The chosen user, for as long as they are still in the Account department. */
    private static function isAccountant(array $row, array $actor): bool
    {
        return in_array($actor['role'], [self::ACCOUNT_ROLE, self::TEST_ROLE], true) && (int) $row['accountant_user_id'] === $actor['id'];
    }

    private static function canSee(array $row, array $actor): bool
    {
        if (self::isOwner($row, $actor)) {
            return true;
        }
        if ($row['submitted_at'] === null) {
            return false; // a draft nobody was asked about yet
        }
        return self::isApprover($actor) || self::isReviewer($actor) || self::isAccountant($row, $actor);
    }

    private function lock(): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    /** Hidden and missing look the same (404). */
    private function visible(int $id, array $actor, bool $lock = false): array
    {
        $statement = $this->db->prepare('SELECT * FROM pr_requests WHERE id = ?' . ($lock ? $this->lock() : ''));
        $statement->execute([$id]);
        $row = $statement->fetch();
        if ($row === false || !self::canSee($row, $actor)) {
            throw new PaymentRequestNotFound('Request not found.');
        }
        return $row;
    }

    private function lockEditable(int $id, array $actor): array
    {
        $row = $this->visible($id, $actor, true);
        $owner = self::isOwner($row, $actor);
        $reviewer = self::isReviewer($actor);
        $accountant = self::isAccountant($row, $actor);
        if (!$owner && !$reviewer && !$accountant) {
            throw new PaymentRequestForbidden('You cannot edit this request.');
        }
        if (!($owner && in_array($row['status'], self::OWNER_EDITABLE, true))
            && !($reviewer && $row['status'] === 'submitted')
            && !($accountant && in_array($row['status'], self::WITH_ACCOUNTANT, true))) {
            throw new PaymentRequestConflict('The request cannot be edited now.');
        }
        return $row;
    }

    private function lockForNewFile(int $id, array $actor): array
    {
        $row = $this->lockEditable($id, $actor);
        if (count($this->files($id)) >= self::MAX_FILES) {
            throw new InvalidArgumentException('A request holds at most ' . self::MAX_FILES . ' files.');
        }
        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function items(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM pr_items WHERE request_id = ? ORDER BY line_no');
        $statement->execute([$id]);
        return $statement->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    private function files(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM pr_files WHERE request_id = ? AND removed_at IS NULL ORDER BY id');
        $statement->execute([$id]);
        return $statement->fetchAll();
    }

    private function writeItems(int $id, array $items): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO pr_items (request_id, line_no, description, quantity, unit_price, amount, remark) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($items as $index => $item) {
            $statement->execute([$id, $index + 1, $item['description'], $item['quantity'], $item['unit_price'], $item['amount'], $item['remark']]);
        }
    }

    private function writeLog(int $id, string $action, ?string $note, array $actor, ?array $changes = null): void
    {
        $this->db->prepare(
            'INSERT INTO pr_logs (request_id, action, note, changes, actor_user_id, actor_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id, $action, $note, $changes === null ? null : json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $actor['id'], $actor['name'], self::now(),
        ]);
    }

    /** @return list<array<string,mixed>> oldest first */
    private function log(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM pr_logs WHERE request_id = ? ORDER BY id');
        $statement->execute([$id]);
        return array_map(static function (array $row): array {
            return [
                'action' => $row['action'], 'note' => $row['note'],
                'changes' => $row['changes'] === null ? [] : (array) json_decode($row['changes'], true),
                'actorName' => $row['actor_name'], 'createdAt' => $row['created_at'],
            ];
        }, $statement->fetchAll());
    }

    /**
     * Item lines are compared by position: "before" null = added, "after" null = removed.
     * @return list<array{field:string, before:mixed, after:mixed}>
     */
    private static function changes(array $row, array $fields, array $oldItems, array $newItems): array
    {
        $changes = [];
        foreach (self::LOGGED as $column) {
            $before = $column === 'total' ? self::money($row[$column]) : $row[$column];
            if ($before !== $fields[$column]) {
                $changes[] = ['field' => $column, 'before' => $before, 'after' => $fields[$column]];
            }
        }
        $line = static function (?array $item): ?array {
            return $item === null ? null : [
                'description' => $item['description'],
                'quantity' => self::money($item['quantity']),
                'unitPrice' => self::money($item['unit_price']),
                'remark' => $item['remark'],
            ];
        };
        for ($index = 0; $index < max(count($oldItems), count($newItems)); $index++) {
            $before = $line($oldItems[$index] ?? null);
            $after = $line($newItems[$index] ?? null);
            if ($before !== $after) {
                $changes[] = ['field' => 'item', 'line' => $index + 1, 'before' => $before, 'after' => $after];
            }
        }
        return $changes;
    }

    /** @param mixed $value DECIMAL as the driver returns it */
    private static function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** @return array<string,mixed> */
    private static function summary(array $row, array $actor): array
    {
        return [
            'id' => (int) $row['id'],
            'requestNo' => $row['request_no'],
            'status' => $row['status'],
            'title' => $row['title'],
            'ownerName' => $row['owner_name'],
            'department' => $row['department'],
            'expenseType' => $row['expense_type'],
            'total' => self::money($row['total']),
            'dueDate' => $row['due_date'],
            'accountantName' => $row['accountant_name'],
            'createdAt' => $row['created_at'],
            'submittedAt' => $row['submitted_at'],
            'mine' => self::isOwner($row, $actor),
            'assignedToMe' => self::isAccountant($row, $actor),
        ];
    }

    private function nextNumber(): string
    {
        $year = (int) substr(self::now(), 0, 4) + 543;
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        // the row must exist before it can be locked, also when two people create the first request of a year
        $this->db->prepare(($mysql ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO pr_counters (year_be, last_no) VALUES (?, 0)')->execute([$year]);
        $this->db->prepare('UPDATE pr_counters SET last_no = last_no + 1 WHERE year_be = ?')->execute([$year]);
        $statement = $this->db->prepare('SELECT last_no FROM pr_counters WHERE year_be = ?');
        $statement->execute([$year]);
        return sprintf('EXP-%d-%04d', $year, (int) $statement->fetchColumn());
    }

    private static function position(array $actor): ?string
    {
        $position = trim((string) ($actor['posit'] ?? ''));
        return $position === '' ? null : mb_substr($position, 0, 100);
    }

    /** @return mixed */
    private function transaction(callable $work)
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
