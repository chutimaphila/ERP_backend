<?php

declare(strict_types=1);

require_once __DIR__ . '/AccountDutyStore.php';
require_once __DIR__ . '/PaymentApprovers.php';
require_once __DIR__ . '/PaymentRequestInput.php';

final class PaymentRequestNotFound extends RuntimeException {}
final class PaymentRequestConflict extends RuntimeException {}
final class PaymentRequestForbidden extends RuntimeException {}

/**
 * Payment requests in kpattgroup_account (docs/payment-request-api.md): owner -> department head (Staff
 * only; PaymentApprovers) -> Account reviewer -> Managing Director -> chosen Account user. The Account users' part comes from their duties (AccountDutyStore), passed in as $actor['duties'].
 * Every rule about who sees or does what lives here; the pages only follow the returned "can" flags.
 */
final class PaymentRequestStore
{
    public const APPROVER_ROLE = PaymentApprovers::DIRECTOR_ROLE;
    public const ACCOUNT_ROLE = AccountDutyStore::ROLE;
    /** Plays every part so one person can test the whole flow; only where $testing is on, never in Production. */
    public const TEST_ROLE = 'AdminIT';
    private const USER_TABLE = 'kpattgroup_user.users';
    private const OWNER_EDITABLE = ['draft', 'returned'];
    /** the chosen accountant works on it; processing = started before the start button was removed */
    private const WITH_ACCOUNTANT = ['approved', 'processing'];
    private const MAX_FILES = 20;
    /** action that needs a signature => whose it is */
    private const SIGNED_AS = ['submit' => 'owner', 'review' => 'reviewer', 'approve' => 'approver'];

    private PDO $db;
    private PDO $userDb;
    private AccountDutyStore $duties;
    private PaymentApprovers $approvers;
    private bool $testing;

    /**
     * @param PDO $userDb reads kpattgroup_user.users; the account database's own user cannot
     * @param bool $testing AdminIT plays every part
     */
    public function __construct(PDO $accountDb, PDO $userDb, bool $testing)
    {
        $this->approvers = new PaymentApprovers($accountDb, $userDb);
        $this->testing = $testing;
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
        if ($this->isApprover($actor) || $this->isReviewer($actor)) {
            $where .= ' OR submitted_at IS NOT NULL';
        } else {
            // canSee() narrows these: the accountant must still be in the Account department
            $where .= " OR accountant_user_id = ? OR head_user_id = ? OR status = 'waiting_head'";
            array_push($values, $actor['id'], $actor['id']);
        }
        $statement = $this->db->prepare(
            "SELECT r.*, (SELECT MAX(l.created_at) FROM pr_logs l WHERE l.request_id = r.id AND l.action = 'complete') AS completed_at " .
            "FROM pr_requests r WHERE {$where} ORDER BY r.id DESC"
        );
        $statement->execute($values);
        $rows = array_values(array_filter($statement->fetchAll(), function (array $row) use ($actor): bool {
            return $this->canSee($row, $actor);
        }));
        return array_map(function (array $row) use ($actor): array {
            return $this->summary($row, $actor) + ['completedAt' => $row['completed_at']];
        }, $rows);
    }

    /** @return array<string,mixed> the request with items, files, log and the actor's "can" flags */
    public function request(int $id, array $actor): array
    {
        $row = $this->visible($id, $actor);
        $status = $row['status'];
        $ownerTurn = self::isOwner($row, $actor) && in_array($status, self::OWNER_EDITABLE, true);
        $headTurn = $status === 'waiting_head' && $this->isHeadOf($row, $actor);
        $reviewerTurn = $this->isReviewer($actor) && $status === 'submitted';
        $approverTurn = $status === 'reviewed' && $this->isDirectorOf($row, $actor);
        $accountTurn = $this->isAccountant($row, $actor) && in_array($status, self::WITH_ACCOUNTANT, true);
        return $this->summary($row, $actor) + [
            'ownerPosition' => $row['owner_position'],
            'waitingFor' => $this->waitingFor($row),
            'headName' => $row['head_name'],
            'expenseTypeOther' => $row['expense_type_other'],
            'payMethod' => $row['pay_method'],
            'bankName' => $row['bank_name'],
            'accountName' => $row['account_name'],
            'accountNumber' => $row['account_number'],
            'branchCode' => $row['branch_code'],
            // while the owner edits, the signatures of the round before no longer count
            'signatures' => $this->signatures($id, !in_array($status, self::OWNER_EDITABLE, true)),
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
                'edit' => $ownerTurn,
                'submit' => $ownerTurn,
                'headApprove' => $headTurn,
                'review' => $reviewerTurn,
                'return' => $headTurn || $reviewerTurn || $approverTurn || $accountTurn,
                'approve' => $approverTurn,
                'assign' => in_array($status, self::WITH_ACCOUNTANT, true) && $this->isDirectorOf($row, $actor),
                'complete' => $accountTurn,
            ],
        ];
    }

    /**
     * Creates (id null) or updates a request: only its owner, while it is a draft or was returned. Not logged.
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
            $files = $this->files($id);
            $removed = array_values(array_filter($files, static function (array $file) use ($input): bool {
                return in_array((int) $file['id'], $input['removeFileIds'], true);
            }));
            if (count($removed) !== count($input['removeFileIds'])) {
                throw new InvalidArgumentException('Invalid removeFileIds.');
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
            $this->lockForNewFile($id, $actor);
            $this->db->prepare(
                'INSERT INTO pr_files (request_id, original_name, stored_name, mime_type, size, uploaded_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$id, $originalName, $stored['name'], $stored['mime'], $stored['size'], $actor['id'], self::now()]);
            $fileId = (int) $this->db->lastInsertId();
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

    /** @param array{id:int, action:string, note:?string, accountantId:?int, paidAmount:?string, whtRate:int, pvNo:?string, signature:?array{name:string, mime:string, bytes:string}} $input */
    public function act(array $input, array $actor): void
    {
        $this->transaction(function () use ($input, $actor): void {
            $id = $input['id'];
            $row = $this->visible($id, $actor, true);
            $action = $input['action'];
            // each returns only what waits for them
            $returnable = array_merge(
                $this->isHeadOf($row, $actor) ? ['waiting_head'] : [],
                $this->isReviewer($actor) ? ['submitted'] : [],
                $this->isDirectorOf($row, $actor) ? ['reviewed'] : [],
                $this->isAccountant($row, $actor) ? self::WITH_ACCOUNTANT : []
            );
            // action => [who may press it, from which statuses, the new status]
            $rules = [
                'submit' => [self::isOwner($row, $actor), self::OWNER_EDITABLE, $this->needsHead($row, $actor) ? 'waiting_head' : 'submitted'],
                'head_approve' => [$this->isHeadOf($row, $actor), ['waiting_head'], 'submitted'],
                'review' => [$this->isReviewer($actor), ['submitted'], 'reviewed'],
                'return' => [$returnable !== [], $returnable, 'returned'],
                'approve' => [$this->isDirectorOf($row, $actor), ['reviewed'], 'approved'],
                'assign' => [$this->isDirectorOf($row, $actor), self::WITH_ACCOUNTANT, $row['status']],
                'complete' => [$this->isAccountant($row, $actor), self::WITH_ACCOUNTANT, 'done'],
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
                // a new round: the head's approval of the round before no longer counts
                $set += ['head_user_id' => null, 'head_name' => null];
            } elseif ($action === 'head_approve') {
                $set += ['head_user_id' => $actor['id'], 'head_name' => $actor['name']];
            } elseif ($action === 'return') {
                if ($input['note'] === null) {
                    throw new PaymentRequestIncomplete('A note is required to return a request.');
                }
                if ($row['status'] === 'waiting_head') {
                    $set['head_user_id'] = $actor['id']; // still follows it; no head_name: not approved
                }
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
                $total = self::money($row['total']);
                $rate = $input['whtRate'];
                $net = PaymentRequestInput::subtract($total, PaymentRequestInput::withheld($total, $rate));
                if ($rate > 0 && (float) $input['paidAmount'] > (float) $total) {
                    throw new InvalidArgumentException('paidAmount cannot exceed the total when tax is withheld.');
                }
                if ($input['note'] === null && $input['paidAmount'] !== $net) {
                    throw new PaymentRequestIncomplete('A note is required when the paid amount differs from the calculated one.');
                }
                $set += ['paid_amount' => $input['paidAmount'], 'pv_no' => $input['pvNo']];
                $changes = [['field' => 'pv_no', 'before' => null, 'after' => $input['pvNo']]];
                if ($rate > 0) {
                    // the accountant may correct the net amount (tax on the price before VAT), so the tax is what was really kept back
                    $withheld = PaymentRequestInput::subtract($total, $input['paidAmount']);
                    $set += ['wht_rate' => (string) ($rate / 100), 'wht_amount' => $withheld];
                    $changes[] = ['field' => 'wht_rate', 'before' => null, 'after' => (string) ($rate / 100)];
                    $changes[] = ['field' => 'wht_amount', 'before' => null, 'after' => $withheld];
                }
                $changes[] = ['field' => 'paid_amount', 'before' => null, 'after' => $input['paidAmount']];
            }
            if (isset(self::SIGNED_AS[$action])) {
                if ($input['signature'] === null) {
                    throw new PaymentRequestIncomplete("A signature is required to {$action} a request.");
                }
                $this->db->prepare('INSERT INTO pr_signatures (request_id, part, signed_by_user_id, signer_name, mime_type, image, signed_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$id, self::SIGNED_AS[$action], $actor['id'], $input['signature']['name'], $input['signature']['mime'], $input['signature']['bytes'], $now]);
            }
            $columns = implode(', ', array_map(static function (string $column): string {
                return "{$column} = ?";
            }, array_keys($set)));
            $this->db->prepare("UPDATE pr_requests SET {$columns} WHERE id = ?")->execute(array_merge(array_values($set), [$id]));
            $logged = $action;
            if ($action === 'submit' && $row['submitted_at'] !== null) {
                $logged = 'resubmit';
            } elseif ($action === 'return' && $row['status'] === 'waiting_head') {
                $logged = 'head_return'; // the page shows it under the head, not under Account
            }
            $this->writeLog($id, $logged, $input['note'], $actor, $changes);
        });
    }

    /** The payment report is for the approvers and the Account users who pay. */
    public function canReport(array $actor): bool
    {
        return $this->isApprover($actor)
            || ($actor['role'] === self::ACCOUNT_ROLE && in_array('pay', $actor['duties'] ?? [], true));
    }

    /**
     * What was paid in one day or month, with one box to sign for who paid and one for who approved.
     * @param mixed $period YYYY-MM-DD or YYYY-MM
     * @return array<string,mixed>
     */
    public function paymentReport($period, array $actor): array
    {
        if (!$this->canReport($actor)) {
            throw new PaymentRequestForbidden('You cannot export the payment report.');
        }
        $format = is_string($period) && strlen($period) === 7 ? 'Y-m' : 'Y-m-d';
        $first = is_string($period) ? DateTimeImmutable::createFromFormat('!' . $format, $period) : false;
        if ($first === false || $first->format($format) !== $period) {
            throw new InvalidArgumentException('Invalid period.');
        }
        $next = $first->modify($format === 'Y-m' ? '+1 month' : '+1 day');
        $statement = $this->db->prepare(
            "SELECT r.*, l.created_at AS paid_at FROM pr_requests r JOIN pr_logs l ON l.request_id = r.id AND l.action = 'complete' " .
            "WHERE r.status = 'done' AND l.created_at >= ? AND l.created_at < ? ORDER BY l.created_at, r.id"
        );
        $statement->execute([$first->format('Y-m-d H:i:s'), $next->format('Y-m-d H:i:s')]);
        $rows = $statement->fetchAll();
        // requests paid before the amount was recorded (2026-12-27) count with their total
        $amounts = array_map(static function (array $row): string {
            return self::money($row['paid_amount'] ?? $row['total']);
        }, $rows);
        $sum = static function (array $values): string {
            return self::money(array_sum(array_map(static function (string $amount): int {
                return (int) round((float) $amount * 100);
            }, $values)) / 100);
        };
        $withheld = array_map(static function (array $row): string {
            return self::money($row['wht_amount'] ?? 0);
        }, $rows);
        return [
            'period' => $period,
            'rows' => array_map(static function (array $row, string $amount, string $tax): array {
                return [
                    'requestNo' => $row['request_no'], 'pvNo' => $row['pv_no'], 'title' => $row['title'],
                    'ownerName' => $row['owner_name'], 'department' => $row['department'],
                    'payMethod' => $row['pay_method'], 'withheld' => $tax, 'amount' => $amount, 'paidAt' => $row['paid_at'],
                ];
            }, $rows, $amounts, $withheld),
            'totalWithheld' => $sum($withheld),
            'total' => $sum($amounts),
            'signers' => array_merge($this->signer($rows, 'accountant', $actor), $this->signer($rows, 'approver', $actor)),
        ];
    }

    /**
     * The one box of that part: the actor's own if they took part, otherwise whoever handled most of the rows.
     * The stored signature comes only with the actor's own box; nobody gets another person's (user decision 2026-12-29).
     * @return list<array{part:string, isSelf:bool, name:string, position:?string, requests:int, signature:?array{image:string, width:int, height:int}}>
     */
    private function signer(array $rows, string $part, array $actor): array
    {
        if ($rows === []) {
            return [];
        }
        $counts = array_count_values(array_map('intval', array_column($rows, "{$part}_user_id")));
        $id = isset($counts[$actor['id']]) ? $actor['id'] : (int) array_search(max($counts), $counts, true);
        $isSelf = $id === $actor['id'];
        $find = $this->userDb->prepare('SELECT TRIM(posit) AS posit, m365_oid FROM ' . self::USER_TABLE . ' WHERE ID = ?');
        $find->execute([$id]);
        $user = $find->fetch() ?: [];
        return [[
            'part' => $part, 'isSelf' => $isSelf, 'name' => (string) array_column($rows, "{$part}_name", "{$part}_user_id")[$id],
            'position' => ($user['posit'] ?? '') === '' ? null : $user['posit'], 'requests' => $counts[$id],
            'signature' => $isSelf ? $this->storedSignature((string) ($user['m365_oid'] ?? '')) : null,
        ]];
    }

    /** A signature belongs to a Microsoft object ID (docs/user-signature-api.md). @return ?array{image:string, width:int, height:int} */
    private function storedSignature(string $oid): ?array
    {
        if ($oid === '') {
            return null;
        }
        $stored = $this->userDb->prepare('SELECT signature_image, mime_type FROM kpattgroup_user.user_signatures WHERE m365_oid = ?');
        $stored->execute([$oid]);
        $signature = $stored->fetch();
        $size = $signature === false || !is_string($signature['signature_image']) ? false : getimagesizefromstring($signature['signature_image']);
        return $size === false ? null : [
            'image' => "data:{$signature['mime_type']};base64," . base64_encode($signature['signature_image']),
            'width' => $size[0], 'height' => $size[1],
        ];
    }

    /**
     * Who signed in this round; every round starts with the owner's signature. null = not signed (yet), or done before signing was required (2026-12-29).
     * @return array{owner:?array, reviewer:?array, approver:?array} each {image, name, signedAt}
     */
    private function signatures(int $id, bool $counts): array
    {
        $signatures = array_fill_keys(array_values(self::SIGNED_AS), null);
        if (!$counts) {
            return $signatures;
        }
        $statement = $this->db->prepare(
            'SELECT part, signer_name, mime_type, image, signed_at FROM pr_signatures WHERE request_id = ? ' .
            "AND id >= COALESCE((SELECT MAX(o.id) FROM pr_signatures o WHERE o.request_id = ? AND o.part = 'owner'), 0) ORDER BY id"
        );
        $statement->execute([$id, $id]);
        foreach ($statement->fetchAll() as $row) {
            $signatures[$row['part']] = [
                'image' => "data:{$row['mime_type']};base64," . base64_encode($row['image']), 'name' => $row['signer_name'], 'signedAt' => $row['signed_at'],
            ];
        }
        return $signatures;
    }

    /** Account users the approver can choose from. @return list<array{userId:int, name:string, position:?string}> */
    public function accountants(array $actor): array
    {
        if (!$this->isApprover($actor)) {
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

    /** @param list<string> $roles @return array<string,mixed> PaymentApprovers::overview() and whether the actor may change it */
    public function approverAccess(array $roles, array $actor): array
    {
        return ['canEdit' => $this->isApprover($actor)] + $this->approvers->overview($roles);
    }

    /** Only a Managing Director hands out approvals. @param mixed $body @param list<string> $roles */
    public function saveApprover($body, array $roles, array $actor): void
    {
        if (!$this->isApprover($actor)) {
            throw new PaymentRequestForbidden('Only a Managing Director chooses approvers.');
        }
        $this->approvers->save($body, $roles, $actor, self::now());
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
        return $this->isTester($actor) ? array_merge($payers, $this->usersOfRoles([self::TEST_ROLE])) : $payers;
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

    private function isTester(array $actor): bool
    {
        return $this->testing && $actor['role'] === self::TEST_ROLE;
    }

    /** A Managing Director: what waits for their approval has its own page (อนุมัติรายการเบิก). */
    public function isApprover(array $actor): bool
    {
        return $actor['role'] === self::APPROVER_ROLE || $this->isTester($actor);
    }

    /** The Managing Director in charge of the request's department; any of them when none is chosen. */
    private function isDirectorOf(array $row, array $actor): bool
    {
        return $this->isTester($actor) || ($actor['role'] === self::APPROVER_ROLE
            && in_array($actor['id'], array_column($this->approvers->directors($row['department']), 'userId'), true));
    }

    /** A request sent while there was a head must not get stuck when that person leaves: the director takes over. */
    private function isHeadOf(array $row, array $actor): bool
    {
        $heads = $this->approvers->heads($row['department']);
        return $heads === [] ? $this->isDirectorOf($row, $actor) : $this->isTester($actor) || in_array($actor['id'], array_column($heads, 'userId'), true);
    }

    /** Staff need their head or stand-in; a department with neither, or set to skip it, skips the step. */
    private function needsHead(array $row, array $owner): bool
    {
        if ($this->approvers->skipsHead($row['department'])) {
            return false;
        }
        if ($this->isTester($owner)) {
            return true; // one person tests all five steps
        }
        return !PaymentApprovers::isSenior($owner['posit'] ?? '') && $this->approvers->heads($row['department']) !== [];
    }

    /** @return list<string> the people whose approval it waits for */
    private function waitingFor(array $row): array
    {
        $people = [];
        if ($row['status'] === 'waiting_head') {
            $people = $this->approvers->heads($row['department']);
        }
        if ($row['status'] === 'reviewed' || ($row['status'] === 'waiting_head' && $people === [])) {
            $people = $this->approvers->directors($row['department']);
        }
        return array_column($people, 'name');
    }

    private function isReviewer(array $actor): bool
    {
        return $this->isTester($actor)
            || ($actor['role'] === self::ACCOUNT_ROLE && in_array('review', $actor['duties'] ?? [], true));
    }

    private static function isOwner(array $row, array $actor): bool
    {
        return (int) $row['owner_user_id'] === $actor['id'];
    }

    /** The chosen user, for as long as they are still in the Account department. */
    private function isAccountant(array $row, array $actor): bool
    {
        return ($actor['role'] === self::ACCOUNT_ROLE || $this->isTester($actor)) && (int) $row['accountant_user_id'] === $actor['id'];
    }

    private function canSee(array $row, array $actor): bool
    {
        if (self::isOwner($row, $actor)) {
            return true;
        }
        if ($row['submitted_at'] === null) {
            return false; // a draft nobody was asked about yet
        }
        // a head sees what waits for them and what they decided on, not everything of the department
        return $this->isApprover($actor) || $this->isReviewer($actor) || $this->isAccountant($row, $actor)
            || (int) $row['head_user_id'] === $actor['id']
            || ($row['status'] === 'waiting_head' && $this->isHeadOf($row, $actor));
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
        if ($row === false || !$this->canSee($row, $actor)) {
            throw new PaymentRequestNotFound('Request not found.');
        }
        return $row;
    }

    private function lockEditable(int $id, array $actor): array
    {
        $row = $this->visible($id, $actor, true);
        // everyone else sends it back to the owner instead (user decision 2026-12-28)
        if (!self::isOwner($row, $actor)) {
            throw new PaymentRequestForbidden('Only the owner edits a request.');
        }
        if (!in_array($row['status'], self::OWNER_EDITABLE, true)) {
            throw new PaymentRequestConflict('The request cannot be edited now.');
        }
        return $row;
    }

    private function lockForNewFile(int $id, array $actor): void
    {
        $this->lockEditable($id, $actor);
        if (count($this->files($id)) >= self::MAX_FILES) {
            throw new InvalidArgumentException('A request holds at most ' . self::MAX_FILES . ' files.');
        }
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

    /** @param mixed $value DECIMAL as the driver returns it */
    private static function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** @return array<string,mixed> */
    private function summary(array $row, array $actor): array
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
            'pvNo' => $row['pv_no'],
            'todo' => $this->isTodo($row, $actor),
            'approvedByMe' => self::isApprovedBy($row, $actor),
        ];
    }

    /** An approval of this round, as General Manager or as head; one that was sent back no longer counts. */
    private static function isApprovedBy(array $row, array $actor): bool
    {
        $paying = ['approved', 'processing', 'done'];
        return ((int) $row['approver_user_id'] === $actor['id'] && in_array($row['status'], $paying, true))
            || ($row['head_name'] !== null && (int) $row['head_user_id'] === $actor['id']
                && in_array($row['status'], array_merge(['submitted', 'reviewed'], $paying), true));
    }

    /** Whether the request waits for this user: the tab and the menu badge. */
    private function isTodo(array $row, array $actor): bool
    {
        switch ($row['status']) {
            case 'draft':
            case 'returned':
                return self::isOwner($row, $actor);
            case 'waiting_head':
                return $this->isHeadOf($row, $actor);
            case 'submitted':
                return $this->isReviewer($actor);
            case 'reviewed':
                return $this->isDirectorOf($row, $actor);
            case 'approved':
            case 'processing':
                return $this->isAccountant($row, $actor);
            default:
                return false;
        }
    }

    /** PR-2026-0003. The counter row keeps its Buddhist year, so numbers go on after the older EXP-2569-0002. */
    private function nextNumber(): string
    {
        $year = (int) substr(self::now(), 0, 4) + 543;
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        // the row must exist before it can be locked, also when two people create the first request of a year
        $this->db->prepare(($mysql ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO pr_counters (year_be, last_no) VALUES (?, 0)')->execute([$year]);
        $this->db->prepare('UPDATE pr_counters SET last_no = last_no + 1 WHERE year_be = ?')->execute([$year]);
        $statement = $this->db->prepare('SELECT last_no FROM pr_counters WHERE year_be = ?');
        $statement->execute([$year]);
        return sprintf('PR-%d-%04d', $year - 543, (int) $statement->fetchColumn());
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
