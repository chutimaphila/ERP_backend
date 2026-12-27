<?php

declare(strict_types=1);

require_once __DIR__ . '/PaymentRequestInput.php';

final class PaymentRequestNotFound extends RuntimeException {}
final class PaymentRequestConflict extends RuntimeException {}
final class PaymentRequestForbidden extends RuntimeException {}

/**
 * Payment requests in kpattgroup_payment (docs/payment-request-api.md): owner -> Managing Director -> chosen Account user.
 * Every rule about who sees or does what lives here; the pages only follow the returned "can" flags.
 */
final class PaymentRequestStore
{
    public const APPROVER_ROLE = 'Managing Director';
    public const ACCOUNT_ROLE = 'Account';
    /** Plays every part so the whole flow can be tested by one person (user decision 2026-12-27). */
    public const TEST_ROLE = 'AdminIT';
    private const USER_TABLE = 'kpattgroup_user.users';
    private const OWNER_EDITABLE = ['draft', 'returned'];
    private const ACCOUNT_STAGE = ['approved', 'processing', 'done'];
    private const MAX_FILES = 20;
    /** pr_requests columns whose changes are logged when the accountant edits */
    private const LOGGED = [
        'title', 'expense_type', 'expense_type_other', 'pay_method', 'bank_name', 'account_name', 'account_number', 'total',
    ];

    private PDO $db;

    public function __construct(PDO $paymentDb)
    {
        $this->db = $paymentDb;
    }

    /** @return list<array<string,mixed>> everything the actor may see, newest first */
    public function listRequests(array $actor): array
    {
        // shortcut: no paging; add a date range filter when requests reach the thousands.
        $where = 'owner_user_id = ? OR (submitted_at IS NOT NULL AND department = ?)';
        if (self::isApprover($actor)) {
            $where .= ' OR submitted_at IS NOT NULL';
        } elseif ($actor['role'] === self::ACCOUNT_ROLE) {
            $where .= " OR status IN ('approved', 'processing', 'done')";
        }
        $statement = $this->db->prepare(
            "SELECT r.*, (SELECT MAX(l.created_at) FROM pr_logs l WHERE l.request_id = r.id AND l.action = 'complete') AS completed_at " .
            "FROM pr_requests r WHERE {$where} ORDER BY r.id DESC"
        );
        $statement->execute([$actor['id'], $actor['role']]);
        return array_map(static function (array $row) use ($actor): array {
            return self::summary($row, $actor) + ['completedAt' => $row['completed_at']];
        }, $statement->fetchAll());
    }

    /** @return array<string,mixed> the request with items, files, log and the actor's "can" flags */
    public function request(int $id, array $actor): array
    {
        $row = $this->visible($id, $actor);
        $status = $row['status'];
        $showAccount = self::seesAccountNumber($row, $actor);
        $ownerTurn = self::isOwner($row, $actor) && in_array($status, self::OWNER_EDITABLE, true);
        $approverTurn = self::isApprover($actor) && $status === 'submitted';
        $accountTurn = self::isAccountant($row, $actor) && in_array($status, ['approved', 'processing'], true);
        return self::summary($row, $actor) + [
            'ownerPosition' => $row['owner_position'],
            'expenseTypeOther' => $row['expense_type_other'],
            'payMethod' => $row['pay_method'],
            'bankName' => $row['bank_name'],
            'accountName' => $row['account_name'],
            'accountNumber' => $showAccount ? $row['account_number'] : self::mask($row['account_number']),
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
            'log' => $this->log($id, $showAccount),
            'can' => [
                'edit' => $ownerTurn || $accountTurn,
                'submit' => $ownerTurn,
                'return' => $approverTurn,
                'approve' => $approverTurn,
                'start' => $accountTurn && $status === 'approved',
                'complete' => $accountTurn,
            ],
        ];
    }

    /**
     * Creates (id null) or updates a request. The owner's edits before approval are not logged; the accountant's always are.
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
            $byAccountant = !in_array($row['status'], self::OWNER_EDITABLE, true);
            $before = $this->items($id);
            $files = $this->files($id);
            $removed = array_values(array_filter($files, static function (array $file) use ($input): bool {
                return in_array((int) $file['id'], $input['removeFileIds'], true);
            }));
            if (count($removed) !== count($input['removeFileIds'])) {
                throw new InvalidArgumentException('Invalid removeFileIds.');
            }
            if ($byAccountant) {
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

            if ($byAccountant) {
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
                'return' => [self::isApprover($actor), ['submitted'], 'returned'],
                'approve' => [self::isApprover($actor), ['submitted'], 'approved'],
                'start' => [self::isAccountant($row, $actor), ['approved'], 'processing'],
                'complete' => [self::isAccountant($row, $actor), ['approved', 'processing'], 'done'],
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
                $set['submitted_at'] = $row['submitted_at'] ?? $now;
            } elseif ($action === 'approve') {
                $accountant = $this->accountant((int) $input['accountantId'], $actor);
                $set += [
                    'approver_user_id' => $actor['id'], 'approver_name' => $actor['name'],
                    'accountant_user_id' => $accountant['userId'], 'accountant_name' => $accountant['name'],
                ];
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

    /** AdminIT is a choice only for an AdminIT approver. @return list<array{userId:int, name:string, position:?string}> */
    private function accountUsers(array $actor): array
    {
        $roles = $actor['role'] === self::TEST_ROLE ? [self::ACCOUNT_ROLE, self::TEST_ROLE] : [self::ACCOUNT_ROLE];
        $statement = $this->db->prepare(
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
        throw new InvalidArgumentException('Choose a user of the Account department.');
    }

    private static function isApprover(array $actor): bool
    {
        return in_array($actor['role'], [self::APPROVER_ROLE, self::TEST_ROLE], true);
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
        return $row['department'] === $actor['role']
            || self::isApprover($actor)
            || ($actor['role'] === self::ACCOUNT_ROLE && in_array($row['status'], self::ACCOUNT_STAGE, true));
    }

    private static function seesAccountNumber(array $row, array $actor): bool
    {
        return self::isOwner($row, $actor) || self::isApprover($actor) || self::isAccountant($row, $actor);
    }

    /** Hidden and missing look the same (404). */
    private function visible(int $id, array $actor, bool $lock = false): array
    {
        $forUpdate = $lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $statement = $this->db->prepare('SELECT * FROM pr_requests WHERE id = ?' . $forUpdate);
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
        $accountant = self::isAccountant($row, $actor);
        if (!$owner && !$accountant) {
            throw new PaymentRequestForbidden('You cannot edit this request.');
        }
        if (!($owner && in_array($row['status'], self::OWNER_EDITABLE, true))
            && !($accountant && in_array($row['status'], ['approved', 'processing'], true))) {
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
    private function log(int $id, bool $showAccount): array
    {
        $statement = $this->db->prepare('SELECT * FROM pr_logs WHERE request_id = ? ORDER BY id');
        $statement->execute([$id]);
        return array_map(static function (array $row) use ($showAccount): array {
            $changes = $row['changes'] === null ? [] : (array) json_decode($row['changes'], true);
            foreach ($changes as $index => $change) {
                if ($change['field'] === 'account_number' && !$showAccount) {
                    $changes[$index]['before'] = self::mask($change['before']);
                    $changes[$index]['after'] = self::mask($change['after']);
                }
            }
            return [
                'action' => $row['action'], 'note' => $row['note'], 'changes' => $changes,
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

    private static function mask(?string $number): ?string
    {
        return $number === null ? null : 'xxxxxx' . substr($number, -4);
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
