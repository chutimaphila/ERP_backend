<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/PaymentRequestInput.php';
require_once __DIR__ . '/../objects/PaymentRequestStore.php';
require_once __DIR__ . '/../objects/PaymentRequestFileStorage.php';
require_once __DIR__ . '/../objects/PayeeDocumentStore.php';

// Who sees and does what on a payment request, against an in-memory SQLite copy of the tables.

function prAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** @param class-string $class */
function prThrows(string $class, callable $action, string $message): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        prAssert($exception instanceof $class, $message . ' (got ' . get_class($exception) . ': ' . $exception->getMessage() . ')');
        return;
    }
    throw new RuntimeException($message . ' (nothing thrown)');
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec("ATTACH DATABASE ':memory:' AS kpattgroup_user");
$db->exec('CREATE TABLE kpattgroup_user.users (ID INTEGER PRIMARY KEY, fullname TEXT, role TEXT, posit TEXT)');
$db->exec("INSERT INTO kpattgroup_user.users VALUES (30, 'Synthetic Accountant', 'Account', 'Staff'), (31, 'Second Accountant', 'Account', ''), " .
    "(32, '  ', 'Account', NULL), (40, 'Synthetic IT', 'AdminIT', 'Staff'), (10, 'Synthetic Owner', 'Marketing', 'Staff')");
$db->exec('CREATE TABLE pr_counters (year_be INTEGER PRIMARY KEY, last_no INTEGER)');
$db->exec('CREATE TABLE pr_requests (id INTEGER PRIMARY KEY, request_no TEXT UNIQUE, status TEXT, title TEXT, owner_user_id INTEGER, owner_name TEXT, ' .
    'owner_position TEXT, department TEXT, expense_type TEXT, expense_type_other TEXT, pay_method TEXT, bank_name TEXT, account_name TEXT, ' .
    'account_number TEXT, due_date TEXT, total TEXT, head_user_id INTEGER, head_name TEXT, reviewer_user_id INTEGER, reviewer_name TEXT, approver_user_id INTEGER, approver_name TEXT, accountant_user_id INTEGER, accountant_name TEXT, paid_amount TEXT, pv_no TEXT, branch_code TEXT, wht_rate INTEGER, wht_amount TEXT, created_at TEXT, ' .
    'updated_at TEXT, submitted_at TEXT)');
$db->exec('CREATE TABLE pr_items (id INTEGER PRIMARY KEY, request_id INTEGER, line_no INTEGER, description TEXT, quantity TEXT, unit_price TEXT, amount TEXT, remark TEXT)');
$db->exec('CREATE TABLE pr_files (id INTEGER PRIMARY KEY, request_id INTEGER, original_name TEXT, stored_name TEXT, mime_type TEXT, size INTEGER, ' .
    'uploaded_by_user_id INTEGER, created_at TEXT, removed_at TEXT)');
$db->exec('CREATE TABLE pr_signatures (id INTEGER PRIMARY KEY, request_id INTEGER, part TEXT, signed_by_user_id INTEGER, signer_name TEXT, mime_type TEXT, image BLOB, signed_at TEXT)');
$db->exec('CREATE TABLE pr_logs (id INTEGER PRIMARY KEY, request_id INTEGER, action TEXT, note TEXT, changes TEXT, actor_user_id INTEGER, actor_name TEXT, created_at TEXT)');

$db->exec('CREATE TABLE account_duties (user_id INTEGER, duty TEXT, granted_by_user_id INTEGER, granted_by_name TEXT, granted_at TEXT, PRIMARY KEY (user_id, duty))');
$db->exec("INSERT INTO kpattgroup_user.users VALUES (33, 'Synthetic Reviewer', 'Account', 'Supervisor')");

$db->exec('CREATE TABLE pr_approvers (id INTEGER PRIMARY KEY, department TEXT, stand_in_user_id INTEGER, stand_in_name TEXT, director_user_id INTEGER, director_name TEXT, ' .
    'set_by_user_id INTEGER, set_by_name TEXT, created_at TEXT)');
// Operation: the unnamed Manager does not count, so the Assist Manager is the head, not the Supervisor
$db->exec("INSERT INTO kpattgroup_user.users VALUES (20, 'Synthetic Director', 'Managing Director', 'General Manager'), (21, 'Admin Director', 'Managing Director', 'General Manager'), " .
    "(50, '', 'Operation', 'Manager'), (51, 'Synthetic Head', 'Operation', 'Assist Manager'), (52, 'Operation Staff', 'Operation', 'Staff'), (54, 'Operation Supervisor', 'Operation', 'Supervisor'), " .
    "(53, 'Admin Staff', 'Admin', 'Staff'), (55, 'HR Staff', 'AdminHR', 'Staff'), (60, 'Fixer One', 'Maintenance', 'Staff'), (61, 'Fixer Two', 'Maintenance', 'Staff')");
$user = static function (int $id, string $role, string $name, array $duties = [], string $posit = 'Staff'): array {
    return ['id' => $id, 'role' => $role, 'name' => $name, 'posit' => $posit, 'duties' => $duties];
};
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d');
$owner = $user(10, 'Marketing', 'Synthetic Owner', [], 'Supervisor'); // senior: straight to Account
$colleague = $user(11, 'Marketing', 'Synthetic Colleague');
$stranger = $user(12, 'Safety', 'Synthetic Stranger');
$director = $user(20, 'Managing Director', 'Synthetic Director');
$accountant = $user(30, 'Account', 'Synthetic Accountant', ['pay']);
$otherAccountant = $user(31, 'Account', 'Second Accountant', ['pay']);
$reviewer = $user(33, 'Account', 'Synthetic Reviewer', ['review']);

$body = [
    'title' => ' Synthetic booth ', 'expenseType' => 'internal', 'payMethod' => 'transfer',
    'bankName' => 'Synthetic Bank', 'accountName' => 'Synthetic Owner', 'accountNumber' => '000-1-23456-7', 'branchCode' => ' 0012 ', 'dueDate' => $today,
    'items' => [
        ['description' => 'Rent', 'quantity' => '1', 'unitPrice' => '45000', 'remark' => 'three days'],
        ['description' => 'Leaflets', 'quantity' => '1000', 'unitPrice' => '6.5'],
    ],
];
$form = static function (array $change = []) use ($body): array {
    return PaymentRequestInput::form(array_merge($body, $change));
};
$store = new PaymentRequestStore($db, $db, true);
// the Managing Director gives out the duties
$store->saveDuties(['userId' => 30, 'duties' => ['pay']], $director);
$store->saveDuties(['userId' => 31, 'duties' => ['pay', 'spending', 'pay']], $director);
$store->saveDuties(['userId' => 33, 'duties' => ['review']], $director);
$dutyStore = new AccountDutyStore($db);
prAssert($dutyStore->dutiesOf(31, 'Account') === ['pay', 'spending'] && $dutyStore->dutiesOf(31, 'Marketing') === [], 'Duties count only in the Account department.');
foreach ([['userId' => 10, 'duties' => []], ['userId' => 30, 'duties' => ['approve']], ['userId' => 30], ['userId' => 30, 'duties' => [1]], 'x'] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($store, $bad, $director): void { $store->saveDuties($bad, $director); }, 'Saved duties ' . json_encode($bad));
}
$signature = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$act = static function (int $id, string $action, array $actor, array $more = []) use ($store, $signature): void {
    $store->act(PaymentRequestInput::action(['id' => $id, 'action' => $action] + $more + ['signature' => $signature, 'signatureName' => ' Synthetic Signer ']), $actor);
};
$stored = static function (string $letter): array {
    return ['name' => str_repeat($letter, 32) . '.pdf', 'mime' => 'application/pdf', 'size' => 9];
};

// input: totals are exact, cash drops bank details, "other" keeps its text only for that type
$input = $form();
prAssert($input['fields']['total'] === '51500.00' && $input['items'][1]['amount'] === '6500.00', 'Wrong totals.');
prAssert($input['fields']['title'] === 'Synthetic booth' && $input['fields']['account_number'] === '0001234567', 'Form not normalized.');
prAssert($form(['items' => [['quantity' => '0.35', 'unitPrice' => '0.30']]])['fields']['total'] === '0.11', 'Half satang must round up.');
prAssert($form(['payMethod' => 'cash'])['fields']['account_number'] === null && $form(['payMethod' => 'cash'])['fields']['branch_code'] === null, 'Cash must not keep an account number.');
prAssert($input['fields']['branch_code'] === '0012' && $form(['branchCode' => ''])['fields']['branch_code'] === null, 'The branch code is optional and keeps its zeros.');
prAssert(PaymentRequestInput::withheld('45000.00', 300) === '1350.00' && PaymentRequestInput::withheld('0.50', 100) === '0.01' && PaymentRequestInput::withheld('33.33', 500) === '1.67' && PaymentRequestInput::withheld('9.99', 0) === '0.00' && PaymentRequestInput::withheld('1000.00', 150) === '15.00' && PaymentRequestInput::withheld('999999999.99', 9999) === '999899999.99', 'Wrong tax.');
prAssert($form(['expenseTypeOther' => 'x'])['fields']['expense_type_other'] === null, 'Free text belongs to the other type only.');
foreach ([['dueDate' => '2026-02-30'], ['dueDate' => '31/12/2026'], ['payMethod' => 'cheque'], ['expenseType' => 'party'], ['accountNumber' => '12ab'], ['branchCode' => '12a'], ['branchCode' => 12], ['branchCode' => '12345678901'],
    ['items' => [['quantity' => '-1', 'unitPrice' => '5']]], ['items' => [['quantity' => 1.5, 'unitPrice' => '5']]], ['items' => 'x'],
    ['items' => array_fill(0, 2, ['quantity' => '999999', 'unitPrice' => '99999999'])], ['title' => str_repeat('a', 256)], ['removeFileIds' => [0]]] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($form, $bad): void { $form($bad); }, 'Accepted ' . json_encode($bad));
}
prThrows(InvalidArgumentException::class, static function (): void { PaymentRequestInput::action(['id' => 1, 'action' => 'approve']); }, 'Approve needs an accountant.');
prAssert(PaymentRequestInput::fileName("..\\x/ใบเสร็จ\r\n\"1\".pdf") === 'ใบเสร็จ 1 .pdf', 'File name not cleaned: ' . PaymentRequestInput::fileName("..\\x/ใบเสร็จ\r\n\"1\".pdf"));

// draft: only the owner sees it, and it cannot be sent without a file
$id = $store->save($form(), $owner)['id'];
$year = (int) (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y');
$draft = $store->request($id, $owner);
prAssert($draft['requestNo'] === "PR-{$year}-0001" && $draft['department'] === 'Marketing' && $draft['ownerPosition'] === 'Supervisor', 'Wrong new draft.');
prAssert($draft['can'] === ['edit' => true, 'submit' => true, 'headApprove' => false, 'review' => false, 'return' => false, 'approve' => false, 'assign' => false, 'complete' => false], 'Wrong owner rights.');
foreach ([$colleague, $director, $accountant, $reviewer, $stranger] as $actor) {
    prThrows(PaymentRequestNotFound::class, static function () use ($store, $id, $actor): void { $store->request($id, $actor); }, 'A draft is private.');
    prAssert($store->listRequests($actor) === [], 'A draft leaked into a list.');
}
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $owner): void { $act($id, 'submit', $owner); }, 'Sent without a file.');
$fileId = $store->addFile($id, 'quote.pdf', $stored('a'), $owner)['id'];

// an unsent draft really deletes a removed file; its bytes can go
$spare = $store->addFile($id, 'wrong.pdf', $stored('b'), $owner)['id'];
prAssert($store->save($form(['id' => $id, 'removeFileIds' => [$spare]]), $owner)['removedFiles'] === [str_repeat('b', 32) . '.pdf'], 'Draft file not removed.');
prAssert($store->request($id, $owner)['log'] === [], 'Owner edits are not logged.');

// incomplete forms are stopped at submit
$store->save($form(['id' => $id, 'accountNumber' => '']), $owner);
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $owner): void { $act($id, 'submit', $owner); }, 'Sent without an account number.');
foreach (['', (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d')] as $badDate) {
    $store->save($form(['id' => $id, 'dueDate' => $badDate]), $owner);
    prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $owner): void { $act($id, 'submit', $owner); }, "Sent with the pay-by date '{$badDate}'.");
}
$store->save($form(['id' => $id]), $owner);
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $owner): void { $act($id, 'submit', $owner, ['signature' => null]); }, 'Sent without a signature.');
foreach (['', 'x', 'data:image/svg+xml;base64,PHN2Zz4=', 'data:image/png;base64,PHN2Zz4=', ['x']] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($act, $id, $owner, $bad): void { $act($id, 'submit', $owner, ['signature' => $bad]); }, 'Accepted the signature ' . json_encode($bad));
}
foreach ([null, ' ', str_repeat('a', 301)] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($act, $id, $owner, $bad): void { $act($id, 'submit', $owner, ['signatureName' => $bad]); }, 'Accepted the name ' . json_encode($bad));
}
prAssert($store->request($id, $owner)['signatures'] === ['owner' => null, 'reviewer' => null, 'approver' => null] && (int) $db->query('SELECT COUNT(*) FROM pr_signatures')->fetchColumn() === 0, 'A refused submission left a signature.');
$act($id, 'submit', $owner, ['note' => 'please']);
prAssert($store->request($id, $reviewer)['signatures']['owner']['image'] === $signature && $store->request($id, $reviewer)['signatures']['owner']['name'] === 'Synthetic Signer' && $store->request($id, $reviewer)['branchCode'] === '0012', 'The signature or branch code is missing for the reviewer.');

// submitted: the reviewer and the director see it; the owner's own department and the payers do not
prAssert($store->request($id, $director)['accountNumber'] === '0001234567' && !in_array(true, $store->request($id, $director)['can'], true), 'The director waits for the review.');
prAssert($store->file($fileId, $reviewer)['original_name'] === 'quote.pdf', 'The reviewer may open the files.');
foreach ([$colleague, $accountant, $stranger] as $actor) {
    prAssert($store->listRequests($actor) === [], 'Listed for someone it does not concern.');
    prThrows(PaymentRequestNotFound::class, static function () use ($store, $id, $actor): void { $store->request($id, $actor); }, 'Seen too early.');
    prThrows(PaymentRequestNotFound::class, static function () use ($store, $fileId, $actor): void { $store->file($fileId, $actor); }, 'File seen too early.');
}
prThrows(PaymentRequestConflict::class, static function () use ($store, $form, $id, $owner): void { $store->save($form(['id' => $id]), $owner); }, 'Edited while waiting.');
prThrows(PaymentRequestNotFound::class, static function () use ($store, $form, $id, $colleague): void { $store->save($form(['id' => $id]), $colleague); }, 'A colleague edited.');
prThrows(PaymentRequestForbidden::class, static function () use ($store, $form, $id, $director): void { $store->save($form(['id' => $id]), $director); }, 'The director edited.');
prThrows(PaymentRequestNotFound::class, static function () use ($act, $id, $colleague): void { $act($id, 'approve', $colleague, ['accountantId' => 30]); }, 'A colleague approved.');
prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $director): void { $act($id, 'approve', $director, ['accountantId' => 30]); }, 'Approved before the review.');
prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $director): void { $act($id, 'return', $director, ['note' => 'x']); }, 'The director returned before the review.');
prThrows(PaymentRequestForbidden::class, static function () use ($act, $id, $director): void { $act($id, 'review', $director); }, 'The director reviewed.');

// the reviewer cannot edit, only return it or pass it on
prAssert($store->request($id, $reviewer)['can'] === ['edit' => false, 'submit' => false, 'headApprove' => false, 'review' => true, 'return' => true, 'approve' => false, 'assign' => false, 'complete' => false], 'Wrong reviewer rights.');
prThrows(PaymentRequestForbidden::class, static function () use ($store, $form, $id, $reviewer): void { $store->save($form(['id' => $id]), $reviewer); }, 'The reviewer edited.');
prThrows(PaymentRequestForbidden::class, static function () use ($store, $stored, $id, $reviewer): void { $store->addFile($id, 'x.pdf', $stored('9'), $reviewer); }, 'The reviewer added a file.');
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $reviewer): void { $act($id, 'review', $reviewer, ['signature' => null]); }, 'Reviewed without a signature.');
prAssert($store->request($id, $owner)['status'] === 'submitted', 'A refused review moved the request.');
$act($id, 'review', $reviewer, ['note' => 'checked', 'signatureName' => 'Synthetic Checker']);
$signed = $store->request($id, $owner)['signatures'];
prAssert($signed['reviewer']['name'] === 'Synthetic Checker' && $signed['owner']['name'] === 'Synthetic Signer' && $signed['approver'] === null, 'The reviewer signs in their own box.');
prAssert($store->request($id, $owner)['reviewerName'] === 'Synthetic Reviewer' && $store->request($id, $owner)['status'] === 'reviewed', 'Review not stored.');
foreach (['return', 'review'] as $late) {
    prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $reviewer, $late): void { $act($id, $late, $reviewer, ['note' => 'x']); }, "The reviewer may not {$late} after the review.");
}

// return with a reason, fix, send again: it is reviewed again
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $director): void { $act($id, 'return', $director, ['note' => ' ']); }, 'Returned without a reason.');
$act($id, 'return', $director, ['note' => 'fix it']);
prAssert($store->request($id, $owner)['can']['submit'] === true && $store->request($id, $owner)['signatures']['owner'] === null, 'The owner must be able to resend, and sign again.');
$store->save($form(['id' => $id, 'title' => 'Synthetic booth v2']), $owner);
$act($id, 'submit', $owner);
$signed = $store->request($id, $owner)['signatures'];
prAssert($signed['owner'] !== null && $signed['reviewer'] === null, 'The review of the round before still counts.');
$act($id, 'return', $reviewer, ['note' => 'one more']);
$act($id, 'submit', $owner);
$act($id, 'review', $reviewer);

// approve: only a named Account user with the pay duty
prThrows(PaymentRequestForbidden::class, static function () use ($store, $owner): void { $store->accountants($owner); }, 'Only the director lists accountants.');
prAssert(array_column($store->accountants($director), 'userId') === [31, 30], 'Wrong accountants.');
foreach ([10, 32, 33, 999] as $wrong) {
    prThrows(InvalidArgumentException::class, static function () use ($act, $id, $director, $wrong): void { $act($id, 'approve', $director, ['accountantId' => $wrong]); }, 'Wrong accountant accepted.');
}
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $director): void { $act($id, 'approve', $director, ['accountantId' => 30, 'signature' => null]); }, 'Approved without a signature.');
$act($id, 'approve', $director, ['accountantId' => 30, 'note' => 'ok', 'signatureName' => 'Synthetic Approver']);
$signed = $store->request($id, $accountant)['signatures'];
prAssert($signed['approver']['name'] === 'Synthetic Approver' && $signed['approver']['image'] === $signature && $signed['reviewer'] !== null, 'The approver signs in their own box.');
prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $director): void { $act($id, 'return', $director, ['note' => 'x']); }, 'Returned after approval.');
prThrows(PaymentRequestConflict::class, static function () use ($store, $form, $id, $owner): void { $store->save($form(['id' => $id]), $owner); }, 'The owner edited after approval.');

$approvedBy = static function (array $actor) use ($store, $id): bool { return array_column($store->listRequests($actor), 'approvedByMe', 'id')[$id]; };
prAssert($approvedBy($director) && !$approvedBy($reviewer) && !$approvedBy($owner), 'Only the approver has it under approved.');

// Account department: only the chosen user (and the reviewer) sees it
prAssert($store->request($id, $accountant)['can'] === ['edit' => false, 'submit' => false, 'headApprove' => false, 'review' => false, 'return' => true, 'approve' => false, 'assign' => false, 'complete' => true], 'Wrong accountant rights.');
prAssert($store->request($id, $accountant)['accountNumber'] === '0001234567', 'The accountant pays, so sees the number.');
prThrows(PaymentRequestNotFound::class, static function () use ($act, $id, $otherAccountant): void { $act($id, 'complete', $otherAccountant, ['paidAmount' => '1', 'pvNo' => 'PV-1']); }, 'Another accountant completed it.');
prAssert($store->listRequests($otherAccountant) === [] && count($store->listRequests($accountant)) === 1, 'Only the chosen accountant lists it.');
prAssert(!in_array(true, $store->request($id, $reviewer)['can'], true), 'The reviewer only follows it now.');
$moved = $user(30, 'Marketing', 'Synthetic Accountant');
prThrows(PaymentRequestNotFound::class, static function () use ($store, $id, $moved): void { $store->request($id, $moved); }, 'A user who left the Account department must lose the work.');

// the director hands work over: one request, or everything a person holds
prThrows(PaymentRequestForbidden::class, static function () use ($act, $id, $accountant): void { $act($id, 'assign', $accountant, ['accountantId' => 31]); }, 'An accountant reassigned it.');
$act($id, 'assign', $director, ['accountantId' => 31]);
prAssert($store->request($id, $otherAccountant)['can']['complete'] === true && $store->request($id, $director)['status'] === 'approved', 'Not handed over.');
prThrows(PaymentRequestNotFound::class, static function () use ($store, $id, $accountant): void { $store->request($id, $accountant); }, 'The former accountant still sees it.');
prThrows(PaymentRequestConflict::class, static function () use ($store, $director): void { $store->saveDuties(['userId' => 31, 'duties' => ['spending']], $director); }, 'The pay duty was removed with unpaid work.');
$people = array_column($store->accountAccess(), null, 'userId');
prAssert($people[31]['openRequests'] === 1 && $people[31]['duties'] === ['pay', 'spending'] && $people[33]['duties'] === ['review'] && !isset($people[10]), 'Wrong people page.');
foreach ([['fromUserId' => 31, 'toUserId' => 31], ['fromUserId' => 31, 'toUserId' => 33], ['fromUserId' => 31], null] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($store, $bad, $director): void { $store->transferRequests($bad, $director); }, 'Transferred ' . json_encode($bad));
}
$db->exec("UPDATE kpattgroup_user.users SET role = 'Marketing' WHERE ID = 31");
$left = array_column($store->accountAccess(), null, 'userId')[31];
prAssert($left['inDepartment'] === false && $left['openRequests'] === 1, 'Someone who left must stay listed while holding work.');
prAssert($store->transferRequests(['fromUserId' => 31, 'toUserId' => 30], $director) === 1, 'Nothing transferred.');
$db->exec("UPDATE kpattgroup_user.users SET role = 'Account' WHERE ID = 31");
$assign = array_slice($store->request($id, $accountant)['log'], -2);
prAssert(array_column($assign, 'action') === ['assign', 'assign'] && $assign[1]['changes'] === [['field' => 'accountant', 'before' => 'Second Accountant', 'after' => 'Synthetic Accountant']], 'The handover is not logged.');

// the accountant cannot edit either: they send it back, the owner corrects it and every step starts over
$changed = $form(['id' => $id, 'title' => 'Synthetic booth v2', 'accountNumber' => '9998887776', 'items' => [
    ['description' => 'Rent', 'quantity' => '1', 'unitPrice' => '40000', 'remark' => 'three days'],
]]);
prThrows(PaymentRequestForbidden::class, static function () use ($store, $changed, $accountant): void { $store->save($changed, $accountant); }, 'The accountant edited.');
prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $reviewer): void { $act($id, 'return', $reviewer, ['note' => 'x']); }, 'The reviewer returned after approval.');
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $accountant): void { $act($id, 'return', $accountant); }, 'The accountant returned without a reason.');
$act($id, 'return', $accountant, ['note' => 'wrong account number']);
prAssert(!$approvedBy($director), 'An approval that was sent back still counts.');
prAssert($store->request($id, $owner)['status'] === 'returned' && $store->request($id, $owner)['can']['edit'] === true, 'The owner must be able to correct it.');
prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $accountant): void { $act($id, 'complete', $accountant, ['paidAmount' => '40000', 'pvNo' => 'PV-1']); }, 'Paid while returned.');

// evidence someone decided on is hidden but kept
$store->addFile($id, 'receipt.pdf', $stored('c'), $owner);
prAssert($store->save(array_merge($changed, ['removeFileIds' => [$fileId]]), $owner)['removedFiles'] === [], 'Evidence bytes must stay.');
prAssert(array_column($store->request($id, $owner)['files'], 'name') === ['receipt.pdf'], 'Removed file still listed.');
prThrows(PaymentRequestNotFound::class, static function () use ($store, $fileId, $owner): void { $store->file($fileId, $owner); }, 'Removed file still served.');
$act($id, 'submit', $owner);
$act($id, 'review', $reviewer);
$act($id, 'approve', $director, ['accountantId' => 30]);
$log = $store->request($id, $owner)['log'];
prAssert(array_column($log, 'action') === ['submit', 'review', 'return', 'resubmit', 'return', 'resubmit', 'review', 'approve', 'assign', 'assign', 'return', 'resubmit', 'review', 'approve'],
    'Wrong log: ' . json_encode(array_column($log, 'action')));

// done is final
foreach ([[], ['paidAmount' => ''], ['paidAmount' => '0.00'], ['paidAmount' => '-5'], ['paidAmount' => '1.234'], ['paidAmount' => 40000],
    ['paidAmount' => '40000', 'pvNo' => ' '], ['paidAmount' => '40000', 'pvNo' => str_repeat('9', 51)]] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($act, $id, $accountant, $bad): void { $act($id, 'complete', $accountant, $bad + ['pvNo' => 'PV-1']); }, 'Completed with ' . json_encode($bad));
}
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $accountant): void {
    $act($id, 'complete', $accountant, ['paidAmount' => '39999.5', 'pvNo' => 'PV-1', 'note' => '  ']);
}, 'A different amount needs a note.');
prAssert($store->request($id, $accountant)['status'] === 'approved', 'A refused completion must not move the request.');
$act($id, 'complete', $accountant, ['paidAmount' => '39999.5', 'pvNo' => ' PV-6912/001 ', 'note' => 'rounded']);
$done = $store->request($id, $owner);
prAssert($done['paidAmount'] === '39999.50' && $done['pvNo'] === 'PV-6912/001' && $done['total'] === '40000.00', 'The paid amount is stored next to the total.');
prAssert(end($done['log'])['changes'] === [['field' => 'pv_no', 'before' => null, 'after' => 'PV-6912/001'], ['field' => 'paid_amount', 'before' => null, 'after' => '39999.50']], 'The paid amount is not logged.');
prAssert(!in_array(true, $store->request($id, $accountant)['can'], true), 'A finished request is closed.');
prThrows(PaymentRequestConflict::class, static function () use ($store, $changed, $owner): void { $store->save($changed, $owner); }, 'Edited after done.');
prAssert($store->listRequests($reviewer)[0]['completedAt'] === end($done['log'])['createdAt'], 'The list must show when the money was paid.');
prAssert($store->listRequests($accountant)[0]['status'] === 'done' && $store->listRequests($otherAccountant) === [] && $store->listRequests($stranger) === [], 'Wrong lists.');

// the payment report: only who approves or pays; signatures follow the people on the rows, by Microsoft ID
$db->exec('ALTER TABLE kpattgroup_user.users ADD COLUMN m365_oid TEXT');
$db->exec("UPDATE kpattgroup_user.users SET m365_oid = 'oid-' || ID WHERE ID IN (20, 21, 30)");
$db->exec('CREATE TABLE kpattgroup_user.user_signatures (m365_oid TEXT, signature_image BLOB, mime_type TEXT)');
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$sign = $db->prepare('INSERT INTO kpattgroup_user.user_signatures VALUES (?, ?, ?)');
$sign->execute(['oid-20', base64_decode($png), 'image/png']);
$sign->execute(['oid-21', base64_decode($png), 'image/png']);
$sign->execute(['oid-30', 'not an image', 'image/png']);
foreach ([$owner, $reviewer, $user(30, 'Account', 'Synthetic Accountant'), $user(30, 'Marketing', 'Synthetic Accountant', ['pay']), $user(40, 'AdminIT', 'Synthetic IT', ['pay'])] as $other) {
    $strict = new PaymentRequestStore($db, $db, false); // as in Production
    prAssert($strict->canReport($other) === false, 'Wrong report right.');
    prThrows(PaymentRequestForbidden::class, static function () use ($strict, $today, $other): void { $strict->paymentReport($today, $other); }, 'Signatures given to someone else.');
}
foreach ([null, '', '2026-02-30', '28/12/2026', '2026-13', '2026', ['2026-12-28']] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($store, $bad, $accountant): void { $store->paymentReport($bad, $accountant); }, 'Report for ' . json_encode($bad));
}
$report = $store->paymentReport($today, $accountant);
prAssert($report['rows'] === $store->paymentReport($today, $director)['rows'] && count($report['rows']) === 1 && $report['total'] === '39999.50', 'Wrong report.');
prAssert($report['rows'][0]['pvNo'] === 'PV-6912/001' && $report['rows'][0]['amount'] === '39999.50', 'The report counts what was paid.');
prAssert($report['signers'][0] === ['part' => 'accountant', 'isSelf' => true, 'name' => 'Synthetic Accountant', 'position' => 'Staff', 'requests' => 1, 'signature' => null], 'A broken signature is left blank.');
prAssert(array_slice($report['signers'], 1) === [['part' => 'approver', 'isSelf' => false, 'name' => 'Synthetic Director', 'position' => 'General Manager', 'requests' => 1, 'signature' => null]],
    'Nobody gets the signature of someone else.');
$ownBox = $store->paymentReport($today, $director)['signers'];
prAssert(array_column($ownBox, 'isSelf') === [false, true], 'Each signs only their own box.');
prAssert($ownBox[1]['signature'] === ['image' => 'data:image/png;base64,' . $png, 'width' => 1, 'height' => 1], 'The own signature is filled in.');
// several people paid: still one box per part, the actor's own or whoever paid most
$db->beginTransaction();
$columns = 'owner_user_id, owner_name, department, title, status, total, paid_amount, approver_user_id, approver_name';
foreach ([[31, 'Other Payer'], [31, 'Other Payer']] as $i => [$payerId, $payerName]) {
    $db->prepare("INSERT INTO pr_requests ({$columns}, request_no, accountant_user_id, accountant_name) SELECT {$columns}, ?, ?, ? FROM pr_requests WHERE id = ?")
        ->execute(["X-{$i}", $payerId, $payerName, $id]);
    $db->prepare("INSERT INTO pr_logs (request_id, action, actor_user_id, actor_name, created_at) SELECT ?, action, actor_user_id, actor_name, created_at FROM pr_logs WHERE request_id = ? AND action = 'complete'")
        ->execute([(int) $db->lastInsertId(), $id]);
}
foreach ([['Synthetic Accountant', 1, $accountant], ['Other Payer', 2, $director]] as [$name, $requests, $viewer]) {
    $boxes = $store->paymentReport($today, $viewer)['signers'];
    prAssert(array_column($boxes, 'part') === ['accountant', 'approver'] && $boxes[0]['name'] === $name && $boxes[0]['requests'] === $requests, "Wrong payer box: {$name}.");
}
$db->rollBack();
// withholding tax: the net amount is calculated, the accountant may correct it with a note
foreach ([3, '-1', '100', '1.555', 'x', ['3']] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($bad): void { PaymentRequestInput::action(['id' => 1, 'action' => 'complete', 'paidAmount' => '1', 'pvNo' => 'PV', 'whtRate' => $bad]); }, 'Accepted the rate ' . json_encode($bad));
}
foreach ([['3', '38800', null, '1200.00'], ['3', '38878.50', 'tax before VAT', '1121.50'], ['1.5', '39400', null, '600.00']] as [$rate, $paid, $note, $tax]) {
    $db->beginTransaction();
    $db->prepare("DELETE FROM pr_logs WHERE request_id = ? AND action = 'complete'")->execute([$id]);
    $db->prepare("UPDATE pr_requests SET status = 'approved', paid_amount = NULL, pv_no = NULL WHERE id = ?")->execute([$id]);
    $db->commit();
    $pay = ['pvNo' => 'PV-T', 'whtRate' => $rate];
    prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $accountant, $pay): void { $act($id, 'complete', $accountant, $pay + ['paidAmount' => '40000']); }, 'Not the net amount, and no note.');
    prThrows(InvalidArgumentException::class, static function () use ($act, $id, $accountant, $pay): void { $act($id, 'complete', $accountant, $pay + ['paidAmount' => '40000.01', 'note' => 'x']); }, 'Paid more than the total with tax withheld.');
    $act($id, 'complete', $accountant, $pay + ['paidAmount' => $paid, 'note' => $note]);
    $taxed = $store->paymentReport($today, $accountant);
    prAssert($taxed['rows'][0]['withheld'] === $tax && $taxed['totalWithheld'] === $tax && $taxed['total'] === number_format((float) $paid, 2, '.', ''), 'Wrong tax in the report.');
    $log = $store->request($id, $owner)['log'];
    prAssert(array_column(end($log)['changes'], 'after', 'field') === ['pv_no' => 'PV-T', 'wht_rate' => $rate, 'wht_amount' => $tax, 'paid_amount' => $taxed['total']], 'The tax is not logged.');
}
// a month: its first and last moments count, the neighbours do not
$db->beginTransaction();
$paidAt = $db->prepare("UPDATE pr_logs SET created_at = ? WHERE request_id = ? AND action = 'complete'");
foreach (['2025-12-31 23:59:59' => 0, '2026-01-01 00:00:00' => 1, '2026-01-31 23:59:59' => 1, '2026-02-01 00:00:00' => 0] as $at => $count) {
    $paidAt->execute([$at, $id]);
    prAssert(count($store->paymentReport('2026-01', $accountant)['rows']) === $count, "Wrong month for {$at}.");
}
$db->rollBack();
$empty = $store->paymentReport('2020-01-01', $director);
prAssert($empty['rows'] === [] && $empty['total'] === '0.00' && $empty['signers'] === [], 'A day without payments is empty.');

// the director may approve their own request; files of another request cannot be removed through this one
$own = $store->save($form(), $director)['id'];
prAssert($store->request($own, $director)['requestNo'] === "PR-{$year}-0002", 'The number must go up.');
prThrows(InvalidArgumentException::class, static function () use ($store, $form, $own, $director, $fileId): void {
    $store->save($form(['id' => $own, 'removeFileIds' => [$fileId]]), $director);
}, 'Removed a file of another request.');
$store->addFile($own, 'x.pdf', $stored('d'), $director);
$act($own, 'submit', $director);
$act($own, 'review', $reviewer);
$act($own, 'approve', $director, ['accountantId' => 31]);
prAssert($store->request($own, $director)['status'] === 'approved', 'Self approval failed.');

// AdminIT plays every part for testing; the director is never offered an AdminIT user as accountant
$it = $user(40, 'AdminIT', 'Synthetic IT');
prAssert(array_column($store->accountants($it), 'userId') === [31, 30, 40], 'AdminIT must be able to choose AdminIT.');
prThrows(InvalidArgumentException::class, static function () use ($store, $form, $act, $stored, $owner, $reviewer, $director): void {
    $waiting = $store->save($form(), $owner)['id'];
    $store->addFile($waiting, 'x.pdf', $stored('e'), $owner);
    $act($waiting, 'submit', $owner);
    $act($waiting, 'review', $reviewer);
    $act($waiting, 'approve', $director, ['accountantId' => 40]);
}, 'The director chose an AdminIT user.');
prAssert($store->listRequests($it)[0]['completedAt'] === null, 'Not paid yet.');
prAssert($store->listRequests($it)[0]['status'] === 'reviewed', 'AdminIT must see what waits for approval.');
$test = $store->save($form(), $it)['id'];
$store->addFile($test, 'x.pdf', $stored('f'), $it);
foreach (['submit', 'return', 'submit', 'head_approve', 'return', 'submit', 'head_approve', 'review', 'return', 'submit', 'head_approve', 'review'] as $step) {
    $act($test, $step, $it, ['note' => 'test']);
}
prAssert($store->request($test, $it)['can']['approve'] === true, 'AdminIT must be able to approve.');
$act($test, 'approve', $it, ['accountantId' => 40]);
$act($test, 'return', $it, ['note' => 'test']);
$store->save($form(['id' => $test, 'title' => 'Edited by IT']), $it);
foreach (['submit', 'head_approve', 'review'] as $step) {
    $act($test, $step, $it);
}
$act($test, 'approve', $it, ['accountantId' => 40]);
$act($test, 'complete', $it, ['paidAmount' => '51500', 'pvNo' => 'PV-2']);
prAssert($store->request($test, $it)['status'] === 'done', 'AdminIT must be able to finish the flow.');
// a request handled by a real accountant stays theirs
prThrows(PaymentRequestForbidden::class, static function () use ($act, $own, $it): void { $act($own, 'complete', $it, ['paidAmount' => '1', 'pvNo' => 'PV-3']); }, 'AdminIT processed a request assigned to someone else.');

// the department head's step: only for Staff of a department with someone above Staff
$send = static function (array $actor) use ($store, $form, $stored, $act): int {
    $id = $store->save($form(), $actor)['id'];
    $store->addFile($id, 'x.pdf', $stored('g'), $actor);
    $act($id, 'submit', $actor);
    return $id;
};
$todo = static function (int $id, array $actor) use ($store): ?bool {
    return array_column($store->listRequests($actor), 'todo', 'id')[$id] ?? null; // null = not listed
};
$head = $user(51, 'Operation', 'Synthetic Head', [], 'Assist Manager');
$opStaff = $user(52, 'Operation', 'Operation Staff');
$adminStaff = $user(53, 'Admin', 'Admin Staff');
$adminDirector = $user(21, 'Managing Director', 'Admin Director', [], 'General Manager');

$staffRequest = $send($opStaff);
prAssert($store->request($staffRequest, $opStaff)['status'] === 'waiting_head' && $store->request($staffRequest, $opStaff)['waitingFor'] === ['Synthetic Head'], 'A Staff request waits for the head.');
prAssert($todo($staffRequest, $head) === true && $todo($staffRequest, $director) === false && $todo($staffRequest, $reviewer) === false && $todo($staffRequest, $opStaff) === false, 'Only the head has work now.');
prAssert(array_keys(array_filter($store->request($staffRequest, $head)['can'])) === ['headApprove', 'return'], 'Wrong head rights.');
foreach ([$user(54, 'Operation', 'Operation Supervisor', [], 'Supervisor'), $owner, $adminStaff, $accountant] as $other) {
    prAssert($todo($staffRequest, $other) === null, 'Listed for someone who is not the head.');
    prThrows(PaymentRequestNotFound::class, static function () use ($act, $staffRequest, $other): void { $act($staffRequest, 'head_approve', $other); }, 'Someone else approved as head.');
}
prThrows(PaymentRequestForbidden::class, static function () use ($act, $staffRequest, $director): void { $act($staffRequest, 'head_approve', $director); }, 'The director took the head step of a department with a head.');
prThrows(PaymentRequestConflict::class, static function () use ($act, $staffRequest, $reviewer): void { $act($staffRequest, 'review', $reviewer); }, 'Reviewed before the head.');
$act($staffRequest, 'return', $head, ['note' => 'why?']);
prAssert(array_column($store->request($staffRequest, $opStaff)['log'], 'action') === ['submit', 'head_return'], 'The head return needs its own log action.');
prAssert($store->request($staffRequest, $head)['headName'] === null && $todo($staffRequest, $head) === false, 'The head still sees what they returned; the endpoint answers with it.');
$act($staffRequest, 'submit', $opStaff);
$act($staffRequest, 'head_approve', $head);
prAssert($store->request($staffRequest, $head)['headName'] === 'Synthetic Head' && $todo($staffRequest, $head) === false && $todo($staffRequest, $reviewer) === true, 'After the head it goes to Account; the head still follows it.');
$act($staffRequest, 'return', $reviewer, ['note' => 'bill?']);
$act($staffRequest, 'submit', $opStaff);
prAssert($store->request($staffRequest, $opStaff)['status'] === 'waiting_head' && $store->request($staffRequest, $opStaff)['headName'] === null, 'A new round starts at the head again.');

// senior positions skip it
foreach ([$head, $user(54, 'Operation', 'Operation Supervisor', [], ' Supervisor '), $director] as $senior) {
    prAssert($store->request($send($senior), $senior)['status'] === 'submitted', 'A senior request must go straight to Account.');
}

// the Managing Directors choose a stand-in and who is in charge; HR&GA = Admin and AdminHR
$roles = array_keys(require __DIR__ . '/../config/authorization.php');
$store->saveApprover(['department' => 'HR&GA', 'standInUserId' => null, 'directorUserId' => 21], $roles, $director);
$store->saveApprover(['department' => 'Maintenance', 'standInUserId' => 21, 'directorUserId' => null], $roles, $director);
foreach ([null, ['department' => 'Admin'], ['department' => 'Managing Director'], ['department' => 'Safety', 'directorUserId' => 51], ['department' => 'Safety', 'directorUserId' => '21'],
    ['department' => 'Maintenance', 'standInUserId' => 61], ['department' => 'Operation', 'standInUserId' => 50]] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($store, $bad, $roles, $director): void { $store->saveApprover($bad, $roles, $director); }, 'Saved approver ' . json_encode($bad));
}
prThrows(PaymentRequestForbidden::class, static function () use ($store, $roles, $head): void { $store->saveApprover(['department' => 'Operation'], $roles, $head); }, 'Someone else chose approvers.');
$access = $store->approverAccess($roles, $director);
$rows = array_column($access['departments'], null, 'department');
prAssert($access['canEdit'] === true && array_column($access['directors'], 'userId') === [21, 20] && !isset($rows['Managing Director'], $rows['Admin']), 'Wrong approver page.');
prAssert(array_column($rows['Operation']['heads'], 'userId') === [51] && $rows['Maintenance']['heads'] === [] && $rows['Maintenance']['standInUserId'] === 21
    && $rows['HR&GA']['directorUserId'] === 21 && $rows['HR&GA']['changedBy'] === 'Synthetic Director' && $rows['Safety']['changedAt'] === null, 'Wrong approver rows.');

// only Staff there: straight to Account, and the director in charge approves once
$adminRequest = $send($adminStaff);
prAssert($store->request($adminRequest, $adminStaff)['status'] === 'submitted' && $store->request($send($user(55, 'AdminHR', 'HR Staff')), $reviewer)['status'] === 'submitted', 'A department without a head skips the step.');
$act($adminRequest, 'review', $reviewer);
prAssert($store->request($adminRequest, $adminStaff)['waitingFor'] === ['Admin Director'], 'It waits for the director in charge.');
prAssert($todo($adminRequest, $adminDirector) === true && $todo($adminRequest, $director) === false, 'Only the director in charge has work.');
prThrows(PaymentRequestForbidden::class, static function () use ($act, $adminRequest, $director): void { $act($adminRequest, 'approve', $director, ['accountantId' => 30]); }, 'The other director approved.');
// handed over: requests already waiting follow at once
$store->saveApprover(['department' => 'HR&GA', 'standInUserId' => null, 'directorUserId' => 20], $roles, $adminDirector);
prAssert($todo($adminRequest, $director) === true && $todo($adminRequest, $adminDirector) === false, 'The handover did not move the waiting request.');
$act($adminRequest, 'approve', $director, ['accountantId' => 30]);
prAssert($todo($adminRequest, $accountant) === true && $store->request($adminRequest, $adminDirector)['can']['assign'] === false, 'Wrong rights after approval.');

// a Managing Director stands in: alone where there is no head, beside the head elsewhere
$fixer = $user(60, 'Maintenance', 'Fixer One');
$fixRequest = $send($fixer);
prAssert($store->request($fixRequest, $fixer)['waitingFor'] === ['Admin Director'] && $todo($fixRequest, $adminDirector) === true && $todo($fixRequest, $director) === false, 'It waits for the stand-in.');
$store->saveApprover(['department' => 'Operation', 'standInUserId' => 21, 'directorUserId' => null], $roles, $director);
$operationStaff = $user(52, 'Operation', 'Operation Staff');
$shared = $send($operationStaff);
prAssert($store->request($shared, $operationStaff)['waitingFor'] === ['Synthetic Head', 'Admin Director'], 'Head and stand-in may both approve.');
$act($shared, 'head_approve', $adminDirector);
prAssert($store->request($shared, $operationStaff)['headName'] === 'Admin Director', 'The stand-in approved.');
$store->saveApprover(['department' => 'Maintenance', 'standInUserId' => null, 'directorUserId' => 20], $roles, $director);
prAssert($todo($fixRequest, $director) === true && $todo($fixRequest, $adminDirector) === false, 'Without a head left, the director in charge takes over.');
$act($fixRequest, 'head_approve', $director);

// the Managing Director sets a department with a head to skip the step: only requests sent afterwards
$waiting = $send($operationStaff);
$store->saveApprover(['department' => 'Operation', 'standInUserId' => 0, 'directorUserId' => null], $roles, $director);
$skipping = array_column($store->approverAccess($roles, $director)['departments'], null, 'department');
prAssert($skipping['Operation']['standInUserId'] === 0 && $skipping['Safety']['standInUserId'] === null, 'The skip choice was not kept.');
prAssert($store->request($send($operationStaff), $operationStaff)['status'] === 'submitted', 'The head step was not skipped.');
prAssert($store->request($waiting, $operationStaff)['waitingFor'] === ['Synthetic Head'], 'A request already sent left its head.');
$store->saveApprover(['department' => 'IT', 'standInUserId' => 0, 'directorUserId' => null], $roles, $director);
prAssert($store->request($send($it), $it)['status'] === 'submitted', 'The local tester did not skip the step.');
$store->saveApprover(['department' => 'IT', 'standInUserId' => null, 'directorUserId' => null], $roles, $director);
$store->saveApprover(['department' => 'Operation', 'standInUserId' => null, 'directorUserId' => null], $roles, $director);
prAssert($store->request($send($operationStaff), $operationStaff)['status'] === 'waiting_head', 'The head step did not come back.');

// Production: AdminIT is an ordinary user
$live = new PaymentRequestStore($db, $db, false);
prAssert(array_unique(array_column($live->listRequests($it), 'department')) === ['AdminIT'], 'AdminIT sees requests of others in Production.');
prThrows(PaymentRequestForbidden::class, static function () use ($live, $it): void { $live->accountants($it); }, 'AdminIT approves in Production.');
prAssert($live->isApprover($it) === false && $live->isApprover($director) === true, 'The approval page is for Managing Directors.');
prAssert($live->approverAccess($roles, $it)['canEdit'] === false, 'AdminIT chooses approvers in Production.');

// storage: the type comes from the bytes
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pr-test-' . bin2hex(random_bytes(6));
mkdir($root);
$files = new PaymentRequestFileStorage($root);
$saved = $files->write("%PDF-1.4\nsynthetic");
prAssert($saved['mime'] === 'application/pdf' && $files->read($saved['name']) === "%PDF-1.4\nsynthetic", 'PDF not stored.');
$diskName = (string) base64_decode($saved['name'], true);
prAssert(preg_match('/\A[0-9]{10}_payment\.pdf\z/', $diskName) === 1 && abs((int) $diskName - time()) < 10 && is_file($root . DIRECTORY_SEPARATOR . $diskName),
    'The file must be named by its upload time and referenced in Base64.');
prAssert(strlen($saved['name']) <= 40, 'The reference must fit pr_files.stored_name.');
$second = $files->write("%PDF-1.4\nsecond");
prAssert($second['name'] !== $saved['name'] && $files->read($saved['name']) === "%PDF-1.4\nsynthetic", 'Two files in one second must both survive.');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
prAssert(PaymentRequestFileStorage::detect($png) === 'image/png', 'PNG not recognized.');
foreach (['', '<?php echo 1;', 'GIF89a', '%PDF-' . str_repeat('a', PaymentRequestFileStorage::MAX_BYTES)] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($files, $bad): void { $files->write($bad); }, 'Stored a bad file.');
}
foreach (PayeeDocumentStore::KINDS as $suffix) {
    $payeeFile = $files->write('%PDF-1.4', $suffix);
    prAssert(preg_match('/\A[0-9]{10}_' . $suffix . '\.pdf\z/', (string) base64_decode($payeeFile['name'], true)) === 1 && $files->read($payeeFile['name']) === '%PDF-1.4', "Wrong file name for {$suffix}.");
    $files->deleteAll([$payeeFile['name']]);
}
foreach (['../secret.pdf', base64_encode('../secret.pdf'), base64_encode('../1798331700_payment.pdf'), $diskName] as $bad) {
    prThrows(RuntimeException::class, static function () use ($files, $bad): void { $files->read($bad); }, 'Read a bad reference.');
}
$files->deleteAll([$saved['name'], $second['name']]);
rmdir($root);

echo "PaymentRequest tests passed.\n";
