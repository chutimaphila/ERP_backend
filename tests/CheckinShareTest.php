<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/CheckinInput.php';
require_once __DIR__ . '/../objects/CheckinStore.php';

// Sharing and participant columns against an in-memory SQLite copy of the tables the store reads.

function ckShareAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** @param class-string $class */
function ckShareThrows(string $class, callable $action, string $message): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        ckShareAssert($exception instanceof $class, $message . ' (got ' . get_class($exception) . ')');
        return;
    }
    throw new RuntimeException($message . ' (nothing thrown)');
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
foreach (['kpattgroup_user', 'kpattgroup_admin', 'kpattgroup_mk'] as $schema) {
    $db->exec("ATTACH DATABASE ':memory:' AS {$schema}");
}
$db->exec('CREATE TABLE kpattgroup_user.users (ID INTEGER PRIMARY KEY, fullname TEXT, role TEXT)');
$db->exec('CREATE TABLE kpattgroup_admin.employee_mt (ID INTEGER PRIMARY KEY, DEPT TEXT)');
$db->exec('CREATE TABLE kpattgroup_mk.customer_data (CODE TEXT, SHORT_NAME TEXT, FULL_NAME TEXT)');
$db->exec(
    'CREATE TABLE ck_sessions (id INTEGER PRIMARY KEY, title TEXT, session_date TEXT, location TEXT, remarks TEXT, audience TEXT, ' .
    'customer_codes TEXT, driver_types TEXT, status TEXT, created_by_user_id INTEGER, created_by_name TEXT, created_at TEXT, closed_at TEXT)'
);
$db->exec(
    'CREATE TABLE ck_participants (id INTEGER PRIMARY KEY, session_id INTEGER, employee_id INTEGER, employee_code TEXT, full_name TEXT, ' .
    'position TEXT, customer_code TEXT, checked_in_at TEXT, check_method TEXT, checked_by_user_id INTEGER, checked_by_name TEXT, check_remark TEXT)'
);
$db->exec(
    'CREATE TABLE ck_session_shares (session_id INTEGER, user_id INTEGER, user_name TEXT, shared_by_user_id INTEGER, created_at TEXT, ' .
    'PRIMARY KEY (session_id, user_id))'
);
$db->exec("INSERT INTO kpattgroup_user.users VALUES (1, 'Synthetic Owner', 'AdminIT'), (2, 'Synthetic Helper', 'AdminIT'), " .
    "(3, 'Synthetic Operator', 'Operation'), (4, '  ', 'AdminHR')");
$db->exec("INSERT INTO kpattgroup_admin.employee_mt VALUES (100, ' HR '), (101, '')");
$db->exec("INSERT INTO kpattgroup_mk.customer_data VALUES ('CL075', 'ALPHA', 'Alpha Synthetic Co., Ltd.')");
$db->exec("INSERT INTO ck_sessions VALUES (7, 'Synthetic round', '2026-12-23', NULL, NULL, 'all', NULL, NULL, 'open', 1, 'Synthetic Owner', '2026-12-23 08:00:00', NULL)");
$driverPosition = Driver::DRIVER_TYPES[0];
$db->exec("INSERT INTO ck_participants (id, session_id, employee_id, employee_code, full_name, position, customer_code) VALUES " .
    "(1, 7, 100, 'E100', 'Synthetic Staff', 'Staff', NULL), (2, 7, 101, 'E101', 'Synthetic Driver', '{$driverPosition}', 'CL075'), " .
    "(3, 7, 999, 'E999', 'Synthetic Resigned', 'Staff', NULL)");

$store = new CheckinStore($db);
$roles = ['Admin', 'AdminHR', 'AdminIT'];
$owner = ['id' => 1, 'role' => 'AdminIT', 'name' => 'Synthetic Owner'];
$helper = ['id' => 2, 'role' => 'AdminIT', 'name' => 'Synthetic Helper'];
$assertions = 0;

// participant columns: live department, driver flag, both factory names
$round = $store->session(7, $owner);
$byId = array_column($round['participants'], null, 'id');
ckShareAssert($byId[1]['department'] === 'HR' && $byId[1]['isDriver'] === false && $byId[1]['factoryFullName'] === null, 'Staff columns');
ckShareAssert($byId[2]['department'] === null && $byId[2]['isDriver'] === true, 'Driver columns');
ckShareAssert($byId[2]['factoryName'] === 'ALPHA' && $byId[2]['factoryFullName'] === 'Alpha Synthetic Co., Ltd.', 'Factory names');
ckShareAssert($byId[3]['department'] === null, 'A resigned employee has no department');
ckShareAssert($round['canEdit'] && $round['canCheck'] && $round['sharedWith'] === [], 'Owner flags');
$assertions += 5;

// candidates: roles holding checkin.use with a name, never the caller
$candidates = array_column($store->shareCandidates($roles, $owner), 'userId');
ckShareAssert($candidates === [2], 'Share candidates: ' . json_encode($candidates));
$assertions++;

// before sharing, the helper can only look
ckShareThrows(CheckinForbidden::class, static function () use ($store, $helper): void {
    $store->mark(1, true, $helper);
}, 'Unshared user must not tick');
$after = $store->session(7, $helper);
ckShareAssert(!$after['canEdit'] && !$after['canCheck'], 'Unshared user flags');
$assertions += 2;

ckShareThrows(InvalidArgumentException::class, static function () use ($store, $roles, $owner): void {
    $store->setShares(7, [3], $roles, $owner);
}, 'A user without checkin.use cannot be added');
$assertions++;

$shares = $store->setShares(7, [2], $roles, $owner);
ckShareAssert($shares === [['userId' => 2, 'name' => 'Synthetic Helper']], 'Shares returned');
$assertions++;

// shared: tick yes, manage no
$ticked = $store->mark(1, true, $helper, 'ลืมบัตร');
ckShareAssert($ticked['checkMethod'] === 'manual' && $ticked['department'] === 'HR', 'Shared user ticks; row keeps its department');
ckShareAssert($ticked['checkRemark'] === 'ลืมบัตร', 'Manual tick keeps its remark');
$undone = $store->mark(1, false, $helper);
ckShareAssert($undone['checkedInAt'] === null && $undone['checkRemark'] === null, 'Undo clears the remark');
$ticked = $store->mark(1, true, $helper);
ckShareAssert($ticked['checkRemark'] === null, 'A tick without a remark stores none');
$assertions += 3;
$view = $store->session(7, $helper);
ckShareAssert(!$view['canEdit'] && $view['canCheck'] && count($view['sharedWith']) === 1, 'Shared user flags');
$listed = array_column($store->listSessions($helper), null, 'id');
ckShareAssert($listed[7]['canCheck'] === true && $listed[7]['canEdit'] === false, 'List flags for the shared user');
foreach ([
    'close' => static function () use ($store, $helper): void { $store->setStatus(7, false, $helper); },
    'delete' => static function () use ($store, $helper): void { $store->deleteSession(7, $helper); },
    'share' => static function () use ($store, $roles, $helper): void { $store->setShares(7, [], $roles, $helper); },
] as $label => $action) {
    ckShareThrows(CheckinForbidden::class, $action, "Shared user must not {$label}");
    $assertions++;
}
$assertions += 3;

// unsharing takes the right away again
$store->setShares(7, [], $roles, $owner);
ckShareThrows(CheckinForbidden::class, static function () use ($store, $helper): void {
    $store->mark(2, true, $helper);
}, 'Unshared again');
$assertions++;

// input
ckShareAssert(CheckinInput::ids([2, '2', 5], 'userIds', 50) === [2, 5], 'IDs are de-duplicated');
ckShareAssert(CheckinInput::ids([], 'userIds', 50) === [], 'Empty list allowed');
$assertions += 2;
foreach ([null, 'x', [0], ['a'], ['k' => 1], range(1, 51)] as $bad) {
    ckShareThrows(InvalidArgumentException::class, static function () use ($bad): void {
        CheckinInput::ids($bad, 'userIds', 50);
    }, 'Rejects ' . json_encode($bad));
    $assertions++;
}

echo "CheckinShareTest passed ({$assertions} assertions).\n";
