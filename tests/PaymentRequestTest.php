<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/PaymentRequestInput.php';
require_once __DIR__ . '/../objects/PaymentRequestStore.php';
require_once __DIR__ . '/../objects/PaymentRequestFileStorage.php';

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
    'account_number TEXT, due_date TEXT, total TEXT, reviewer_user_id INTEGER, reviewer_name TEXT, approver_user_id INTEGER, approver_name TEXT, accountant_user_id INTEGER, accountant_name TEXT, paid_amount TEXT, created_at TEXT, ' .
    'updated_at TEXT, submitted_at TEXT)');
$db->exec('CREATE TABLE pr_items (id INTEGER PRIMARY KEY, request_id INTEGER, line_no INTEGER, description TEXT, quantity TEXT, unit_price TEXT, amount TEXT, remark TEXT)');
$db->exec('CREATE TABLE pr_files (id INTEGER PRIMARY KEY, request_id INTEGER, original_name TEXT, stored_name TEXT, mime_type TEXT, size INTEGER, ' .
    'uploaded_by_user_id INTEGER, created_at TEXT, removed_at TEXT)');
$db->exec('CREATE TABLE pr_logs (id INTEGER PRIMARY KEY, request_id INTEGER, action TEXT, note TEXT, changes TEXT, actor_user_id INTEGER, actor_name TEXT, created_at TEXT)');

$db->exec('CREATE TABLE account_duties (user_id INTEGER, duty TEXT, granted_by_user_id INTEGER, granted_by_name TEXT, granted_at TEXT, PRIMARY KEY (user_id, duty))');
$db->exec("INSERT INTO kpattgroup_user.users VALUES (33, 'Synthetic Reviewer', 'Account', 'Supervisor')");

$user = static function (int $id, string $role, string $name, array $duties = []): array {
    return ['id' => $id, 'role' => $role, 'name' => $name, 'posit' => 'Staff', 'duties' => $duties];
};
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d');
$owner = $user(10, 'Marketing', 'Synthetic Owner');
$colleague = $user(11, 'Marketing', 'Synthetic Colleague');
$stranger = $user(12, 'Safety', 'Synthetic Stranger');
$director = $user(20, 'Managing Director', 'Synthetic Director');
$accountant = $user(30, 'Account', 'Synthetic Accountant', ['pay']);
$otherAccountant = $user(31, 'Account', 'Second Accountant', ['pay']);
$reviewer = $user(33, 'Account', 'Synthetic Reviewer', ['review']);

$body = [
    'title' => ' Synthetic booth ', 'expenseType' => 'internal', 'payMethod' => 'transfer',
    'bankName' => 'Synthetic Bank', 'accountName' => 'Synthetic Owner', 'accountNumber' => '000-1-23456-7', 'dueDate' => $today,
    'items' => [
        ['description' => 'Rent', 'quantity' => '1', 'unitPrice' => '45000', 'remark' => 'three days'],
        ['description' => 'Leaflets', 'quantity' => '1000', 'unitPrice' => '6.5'],
    ],
];
$form = static function (array $change = []) use ($body): array {
    return PaymentRequestInput::form(array_merge($body, $change));
};
$store = new PaymentRequestStore($db, $db);
// the Managing Director gives out the duties
$store->saveDuties(['userId' => 30, 'duties' => ['pay']], $director);
$store->saveDuties(['userId' => 31, 'duties' => ['pay', 'spending', 'pay']], $director);
$store->saveDuties(['userId' => 33, 'duties' => ['review']], $director);
$dutyStore = new AccountDutyStore($db);
prAssert($dutyStore->dutiesOf(31, 'Account') === ['pay', 'spending'] && $dutyStore->dutiesOf(31, 'Marketing') === [], 'Duties count only in the Account department.');
foreach ([['userId' => 10, 'duties' => []], ['userId' => 30, 'duties' => ['approve']], ['userId' => 30], ['userId' => 30, 'duties' => [1]], 'x'] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($store, $bad, $director): void { $store->saveDuties($bad, $director); }, 'Saved duties ' . json_encode($bad));
}
$act = static function (int $id, string $action, array $actor, array $more = []) use ($store): void {
    $store->act(PaymentRequestInput::action(['id' => $id, 'action' => $action] + $more), $actor);
};
$stored = static function (string $letter): array {
    return ['name' => str_repeat($letter, 32) . '.pdf', 'mime' => 'application/pdf', 'size' => 9];
};

// input: totals are exact, cash drops bank details, "other" keeps its text only for that type
$input = $form();
prAssert($input['fields']['total'] === '51500.00' && $input['items'][1]['amount'] === '6500.00', 'Wrong totals.');
prAssert($input['fields']['title'] === 'Synthetic booth' && $input['fields']['account_number'] === '0001234567', 'Form not normalized.');
prAssert($form(['items' => [['quantity' => '0.35', 'unitPrice' => '0.30']]])['fields']['total'] === '0.11', 'Half satang must round up.');
prAssert($form(['payMethod' => 'cash'])['fields']['account_number'] === null, 'Cash must not keep an account number.');
prAssert($form(['expenseTypeOther' => 'x'])['fields']['expense_type_other'] === null, 'Free text belongs to the other type only.');
foreach ([['dueDate' => '2026-02-30'], ['dueDate' => '31/12/2026'], ['payMethod' => 'cheque'], ['expenseType' => 'party'], ['accountNumber' => '12ab'],
    ['items' => [['quantity' => '-1', 'unitPrice' => '5']]], ['items' => [['quantity' => 1.5, 'unitPrice' => '5']]], ['items' => 'x'],
    ['items' => array_fill(0, 2, ['quantity' => '999999', 'unitPrice' => '99999999'])], ['title' => str_repeat('a', 256)], ['removeFileIds' => [0]]] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($form, $bad): void { $form($bad); }, 'Accepted ' . json_encode($bad));
}
prThrows(InvalidArgumentException::class, static function (): void { PaymentRequestInput::action(['id' => 1, 'action' => 'approve']); }, 'Approve needs an accountant.');
prAssert(PaymentRequestInput::fileName("..\\x/ใบเสร็จ\r\n\"1\".pdf") === 'ใบเสร็จ 1 .pdf', 'File name not cleaned: ' . PaymentRequestInput::fileName("..\\x/ใบเสร็จ\r\n\"1\".pdf"));

// draft: only the owner sees it, and it cannot be sent without a file
$id = $store->save($form(), $owner)['id'];
$year = (int) (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y') + 543;
$draft = $store->request($id, $owner);
prAssert($draft['requestNo'] === "EXP-{$year}-0001" && $draft['department'] === 'Marketing' && $draft['ownerPosition'] === 'Staff', 'Wrong new draft.');
prAssert($draft['can'] === ['edit' => true, 'submit' => true, 'review' => false, 'return' => false, 'approve' => false, 'assign' => false, 'start' => false, 'complete' => false], 'Wrong owner rights.');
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
$act($id, 'submit', $owner, ['note' => 'please']);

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
prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $director): void { $act($id, 'return', $director); }, 'The director returned before the review.');
prThrows(PaymentRequestForbidden::class, static function () use ($act, $id, $director): void { $act($id, 'review', $director); }, 'The director reviewed.');

// the reviewer edits with a log, but not the pay-by date, then passes it on
prAssert($store->request($id, $reviewer)['can'] === ['edit' => true, 'submit' => false, 'review' => true, 'return' => true, 'approve' => false, 'assign' => false, 'start' => false, 'complete' => false], 'Wrong reviewer rights.');
$store->save($form(['id' => $id, 'title' => 'Reviewed booth', 'dueDate' => '2099-01-01']), $reviewer);
$reviewed = $store->request($id, $reviewer);
prAssert($reviewed['dueDate'] === $today, 'The reviewer changed the pay-by date.');
prAssert(end($reviewed['log'])['changes'] === [['field' => 'title', 'before' => 'Synthetic booth', 'after' => 'Reviewed booth']], 'The reviewer edit is not logged.');
prThrows(PaymentRequestIncomplete::class, static function () use ($store, $form, $id, $reviewer): void { $store->save($form(['id' => $id, 'title' => '']), $reviewer); }, 'The reviewer left it incomplete.');
$act($id, 'review', $reviewer, ['note' => 'checked']);
prAssert($store->request($id, $owner)['reviewerName'] === 'Synthetic Reviewer' && $store->request($id, $owner)['status'] === 'reviewed', 'Review not stored.');
foreach (['return', 'review'] as $late) {
    prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $reviewer, $late): void { $act($id, $late, $reviewer); }, "The reviewer may not {$late} after the review.");
}
prThrows(PaymentRequestConflict::class, static function () use ($store, $form, $id, $reviewer): void { $store->save($form(['id' => $id]), $reviewer); }, 'Edited after the review.');

// return without a note, fix, send again: it is reviewed again
$act($id, 'return', $director);
prAssert($store->request($id, $owner)['can']['submit'] === true, 'The owner must be able to resend.');
$store->save($form(['id' => $id, 'title' => 'Synthetic booth v2']), $owner);
$act($id, 'submit', $owner);
$act($id, 'return', $reviewer, ['note' => 'one more']);
$act($id, 'submit', $owner);
$act($id, 'review', $reviewer);

// approve: only a named Account user with the pay duty
prThrows(PaymentRequestForbidden::class, static function () use ($store, $owner): void { $store->accountants($owner); }, 'Only the director lists accountants.');
prAssert(array_column($store->accountants($director), 'userId') === [31, 30], 'Wrong accountants.');
foreach ([10, 32, 33, 999] as $wrong) {
    prThrows(InvalidArgumentException::class, static function () use ($act, $id, $director, $wrong): void { $act($id, 'approve', $director, ['accountantId' => $wrong]); }, 'Wrong accountant accepted.');
}
$act($id, 'approve', $director, ['accountantId' => 30, 'note' => 'ok']);
prThrows(PaymentRequestConflict::class, static function () use ($act, $id, $director): void { $act($id, 'return', $director); }, 'Returned after approval.');
prThrows(PaymentRequestConflict::class, static function () use ($store, $form, $id, $owner): void { $store->save($form(['id' => $id]), $owner); }, 'The owner edited after approval.');

// Account department: only the chosen user (and the reviewer) sees it
prAssert($store->request($id, $accountant)['can'] === ['edit' => true, 'submit' => false, 'review' => false, 'return' => false, 'approve' => false, 'assign' => false, 'start' => true, 'complete' => true], 'Wrong accountant rights.');
prAssert($store->request($id, $accountant)['accountNumber'] === '0001234567', 'The accountant pays, so sees the number.');
prThrows(PaymentRequestNotFound::class, static function () use ($act, $id, $otherAccountant): void { $act($id, 'start', $otherAccountant); }, 'Another accountant started it.');
prAssert($store->listRequests($otherAccountant) === [] && count($store->listRequests($accountant)) === 1, 'Only the chosen accountant lists it.');
prAssert($store->request($id, $reviewer)['can']['edit'] === false, 'The reviewer only follows it now.');
$moved = $user(30, 'Marketing', 'Synthetic Accountant');
prThrows(PaymentRequestNotFound::class, static function () use ($store, $id, $moved): void { $store->request($id, $moved); }, 'A user who left the Account department must lose the work.');

// the director hands work over: one request, or everything a person holds
prThrows(PaymentRequestForbidden::class, static function () use ($act, $id, $accountant): void { $act($id, 'assign', $accountant, ['accountantId' => 31]); }, 'An accountant reassigned it.');
$act($id, 'assign', $director, ['accountantId' => 31]);
prAssert($store->request($id, $otherAccountant)['can']['start'] === true && $store->request($id, $director)['status'] === 'approved', 'Not handed over.');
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

// the accountant's edits are logged for everyone who sees the request; the pay-by date stays
$act($id, 'start', $accountant);
$changed = $form(['id' => $id, 'title' => 'Synthetic booth v2', 'accountNumber' => '9998887776', 'dueDate' => '2099-01-01', 'items' => [
    ['description' => 'Rent', 'quantity' => '1', 'unitPrice' => '40000', 'remark' => 'three days'],
]]);
$store->save($changed, $accountant);
$log = $store->request($id, $owner)['log'];
prAssert(array_column($log, 'action') === ['submit', 'edit', 'review', 'return', 'resubmit', 'return', 'resubmit', 'review', 'approve', 'assign', 'assign', 'start', 'edit'],
    'Wrong log: ' . json_encode(array_column($log, 'action')));
prAssert($store->request($id, $accountant)['dueDate'] === $today, 'The accountant changed the pay-by date.');
$edit = end($log);
prAssert($edit['actorName'] === 'Synthetic Accountant' && array_column($edit['changes'], 'field') === ['account_number', 'total', 'item', 'item'], 'Wrong changes: ' . json_encode($edit));
prAssert($edit['changes'][0]['before'] === '0001234567' && $edit['changes'][0]['after'] === '9998887776', 'The account number change is not logged.');
prAssert($edit['changes'][1]['before'] === '51500.00' && $edit['changes'][1]['after'] === '40000.00', 'The amount change is not logged.');
prAssert($edit['changes'][3]['after'] === null, 'A removed line must be logged.');
$store->save($changed, $accountant);
prAssert(count($store->request($id, $owner)['log']) === count($log), 'Saving without a change must not log.');

// the accountant cannot leave it incomplete; removed evidence is hidden but kept
prThrows(PaymentRequestIncomplete::class, static function () use ($store, $form, $id, $fileId, $accountant): void {
    $store->save($form(['id' => $id, 'removeFileIds' => [$fileId]]), $accountant);
}, 'The last file was removed.');
$store->addFile($id, 'receipt.pdf', $stored('c'), $accountant);
prAssert($store->save(array_merge($changed, ['removeFileIds' => [$fileId]]), $accountant)['removedFiles'] === [], 'Evidence bytes must stay.');
prAssert(array_column($store->request($id, $owner)['files'], 'name') === ['receipt.pdf'], 'Removed file still listed.');
prThrows(PaymentRequestNotFound::class, static function () use ($store, $fileId, $owner): void { $store->file($fileId, $owner); }, 'Removed file still served.');
$last = array_slice($store->request($id, $owner)['log'], -2);
prAssert($last[0]['changes'][0]['after'] === 'receipt.pdf' && $last[1]['changes'][0]['before'] === 'quote.pdf', 'File changes are not logged.');

// done is final
foreach ([[], ['paidAmount' => ''], ['paidAmount' => '0.00'], ['paidAmount' => '-5'], ['paidAmount' => '1.234'], ['paidAmount' => 40000]] as $bad) {
    prThrows(InvalidArgumentException::class, static function () use ($act, $id, $accountant, $bad): void { $act($id, 'complete', $accountant, $bad); }, 'Completed with ' . json_encode($bad));
}
prThrows(PaymentRequestIncomplete::class, static function () use ($act, $id, $accountant): void {
    $act($id, 'complete', $accountant, ['paidAmount' => '39999.5', 'note' => '  ']);
}, 'A different amount needs a note.');
prAssert($store->request($id, $accountant)['status'] === 'processing', 'A refused completion must not move the request.');
$act($id, 'complete', $accountant, ['paidAmount' => '39999.5', 'note' => 'rounded']);
$done = $store->request($id, $owner);
prAssert($done['paidAmount'] === '39999.50' && $done['total'] === '40000.00', 'The paid amount is stored next to the total.');
prAssert(end($done['log'])['changes'] === [['field' => 'paid_amount', 'before' => null, 'after' => '39999.50']], 'The paid amount is not logged.');
prAssert(!in_array(true, $store->request($id, $accountant)['can'], true), 'A finished request is closed.');
prThrows(PaymentRequestConflict::class, static function () use ($store, $changed, $accountant): void { $store->save($changed, $accountant); }, 'Edited after done.');
prAssert($store->listRequests($reviewer)[0]['completedAt'] === end($done['log'])['createdAt'], 'The list must show when the money was paid.');
prAssert($store->listRequests($accountant)[0]['status'] === 'done' && $store->listRequests($otherAccountant) === [] && $store->listRequests($stranger) === [], 'Wrong lists.');

// the director may approve their own request; files of another request cannot be removed through this one
$own = $store->save($form(), $director)['id'];
prAssert($store->request($own, $director)['requestNo'] === "EXP-{$year}-0002", 'The number must go up.');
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
$act($test, 'submit', $it);
$act($test, 'return', $it);
$act($test, 'submit', $it);
$act($test, 'review', $it);
$act($test, 'return', $it);
$act($test, 'submit', $it);
$act($test, 'review', $it);
prAssert($store->request($test, $it)['can']['approve'] === true, 'AdminIT must be able to approve.');
$act($test, 'approve', $it, ['accountantId' => 40]);
$store->save($form(['id' => $test, 'title' => 'Edited by IT']), $it);
$act($test, 'start', $it);
$act($test, 'complete', $it, ['paidAmount' => '51500']);
prAssert($store->request($test, $it)['status'] === 'done', 'AdminIT must be able to finish the flow.');
// a request handled by a real accountant stays theirs
prThrows(PaymentRequestForbidden::class, static function () use ($act, $own, $it): void { $act($own, 'start', $it); }, 'AdminIT processed a request assigned to someone else.');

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
foreach (['../secret.pdf', base64_encode('../secret.pdf'), base64_encode('../1798331700_payment.pdf'), $diskName] as $bad) {
    prThrows(RuntimeException::class, static function () use ($files, $bad): void { $files->read($bad); }, 'Read a bad reference.');
}
$files->deleteAll([$saved['name'], $second['name']]);
rmdir($root);

echo "PaymentRequest tests passed.\n";
