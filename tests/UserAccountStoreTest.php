<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/UserAccountStore.php';

// Changing, deleting and restoring portal accounts, against an in-memory SQLite copy of the tables.

function uaAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** @param class-string $class */
function uaThrows(string $class, callable $action, string $message): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        uaAssert($exception instanceof $class, $message . ' (got ' . get_class($exception) . ': ' . $exception->getMessage() . ')');
        return;
    }
    throw new RuntimeException($message . ' (nothing thrown)');
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (ID INTEGER PRIMARY KEY, code TEXT, email TEXT, fullname TEXT, username TEXT, password TEXT, role TEXT, posit TEXT, UDATE TEXT)');
$db->exec("INSERT INTO users VALUES (1, 'a', 'one@example.test', 'Director One', 'a', 'h1', 'Managing Director', 'General Manager', NULL), " .
    "(2, 'b', 'two@example.test', 'Director Two', 'b', 'h2', 'Managing Director', 'General Manager', NULL), " .
    "(3, 'c', 'pay@example.test', 'Payer', 'c', 'h3', 'Account', 'Staff', NULL), " .
    "(4, 'd', 'nam@example.test', 'สมมติ นาม', 'd', 'h4', 'Operation', 'Senoir', NULL), " .
    "(5, 'e', NULL, NULL, 'legacy', 'h5', 'Operation', 'Staff', NULL)");
$db->exec('CREATE TABLE user_account_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, action TEXT, role_before TEXT, posit_before TEXT, role_after TEXT, posit_after TEXT, ' .
    'snapshot TEXT, actor_user_id INTEGER, actor_name TEXT, created_at TEXT)');
$db->exec('CREATE TABLE pr_requests (id INTEGER PRIMARY KEY, status TEXT, accountant_user_id INTEGER)');
$db->exec("INSERT INTO pr_requests VALUES (1, 'approved', 3), (2, 'done', 4), (3, 'submitted', NULL)");

$store = new UserAccountStore($db, $db, array_keys(require __DIR__ . '/../config/authorization.php'));
$director = ['id' => 1, 'name' => 'Director One'];
$it = ['id' => 9, 'name' => 'Synthetic IT'];
$user = static function (int $id) use ($store, $director): ?array {
    return array_column($store->overview($director)['users'], null, 'userId')[$id] ?? null;
};
$logs = static function () use ($db): int {
    return (int) $db->query('SELECT COUNT(*) FROM user_account_log')->fetchColumn();
};

$page = $store->overview($director);
uaAssert(array_column($page['users'], 'userId') === [3, 1, 2, 4] && $page['deleted'] === [], 'Legacy logins must stay out of the list.');
uaAssert($user(1)['isSelf'] && !$user(2)['isSelf'] && $user(3)['openRequests'] === 1 && $user(4)['openRequests'] === 0, 'Wrong flags.');
uaAssert(strpos(json_encode($page), 'h1') === false && !isset($page['users'][0]['password']), 'The page leaks password hashes.');

// Role Preview: only what named people hold, with the permissions they get
$previews = $store->previews(RoleAuthorizationPolicy::fromArray(['Operation' => ['trip.read'], 'Account' => ['payee.read'], 'Managing Director' => []]));
uaAssert($previews === [
    ['role' => 'Account', 'position' => 'Staff', 'permissions' => ['payee.read']],
    ['role' => 'Operation', 'position' => 'Senoir', 'permissions' => ['trip.read']],
    ['role' => 'Marketing', 'position' => 'Staff', 'permissions' => []],
    ['role' => 'Maintenance', 'position' => 'Staff', 'permissions' => []],
    ['role' => 'Admin', 'position' => 'Staff', 'permissions' => []],
    ['role' => 'AdminHR', 'position' => 'Staff', 'permissions' => []],
    ['role' => 'Managing Director', 'position' => 'General Manager', 'permissions' => []],
    ['role' => 'Safety', 'position' => 'Staff', 'permissions' => []],
    ['role' => 'AdminIT', 'position' => 'Staff', 'permissions' => []],
], 'Wrong previews: ' . json_encode($previews));
$db->beginTransaction();
$db->exec("UPDATE users SET posit = 'Supervisor' WHERE ID = 4");
uaAssert($store->previews(RoleAuthorizationPolicy::fromArray(['Operation' => []]))[1]['permissions'] === ['arrange_status.read'], 'The head of Operation misses the arrange status.');
$db->rollBack();

// refused: nothing changes, nothing is logged
$update = static function (int $id, $role, $position): array {
    return ['action' => 'update', 'userId' => $id, 'role' => $role, 'position' => $position];
};
foreach ([null, [], ['action' => 'drop', 'userId' => 4], ['action' => 'delete'], $update(4, 'Nobody', 'Staff'), $update(4, 'Operation', 'Boss'), $update(4, 'Operation', null)] as $bad) {
    uaThrows(InvalidArgumentException::class, static function () use ($store, $bad, $director): void { $store->act($bad, $director); }, 'Accepted ' . json_encode($bad));
}
uaThrows(PaymentRequestForbidden::class, static function () use ($store, $director): void { $store->act(['action' => 'delete', 'userId' => 1], $director); }, 'Deleted their own account.');
uaThrows(PaymentRequestNotFound::class, static function () use ($store, $director): void { $store->act(['action' => 'delete', 'userId' => 5], $director); }, 'Deleted a legacy login.');
uaThrows(PaymentRequestConflict::class, static function () use ($store, $director): void { $store->act(['action' => 'delete', 'userId' => 3], $director); }, 'Deleted someone with unpaid requests.');
uaThrows(PaymentRequestConflict::class, static function () use ($store, $update, $director): void { $store->act($update(3, 'Operation', 'Staff'), $director); }, 'Moved someone with unpaid requests.');
uaAssert($logs() === 0, 'A refused change was logged.');

// your own account: department and position may change, the change is logged
$db->beginTransaction();
$store->act($update(1, 'Account', 'Staff'), $director);
uaAssert($user(1)['role'] === 'Account' && $user(1)['position'] === 'Staff' && $user(1)['changedBy'] === 'Director One', 'The own account did not change.');
$two = ['id' => 2, 'name' => 'Director Two'];
uaThrows(PaymentRequestConflict::class, static function () use ($store, $update, $two): void { $store->act($update(2, 'Account', 'Staff'), $two); }, 'The last director left by themselves.');
$db->rollBack();

// position only: allowed with unpaid requests; an unknown old position may stay
$store->act($update(3, 'Account', 'Supervisor'), $director);
$store->act($update(4, 'Marketing', 'Senoir'), $director);
$store->act($update(4, 'Marketing', 'Senoir'), $director);
uaAssert($user(3)['position'] === 'Supervisor' && $user(3)['changedBy'] === 'Director One' && $user(4)['role'] === 'Marketing' && $logs() === 2, 'Wrong update.');

// delete keeps the whole row, restore brings it back once and drops the copy
$before = $db->query('SELECT * FROM users WHERE ID = 4')->fetch(PDO::FETCH_ASSOC);
$store->act(['action' => 'delete', 'userId' => 4], $director);
$deleted = $store->overview($director)['deleted'];
uaAssert($user(4) === null && count($deleted) === 1 && $deleted[0]['name'] === 'สมมติ นาม' && !isset($deleted[0]['password']), 'Wrong deleted list.');
$restore = ['action' => 'restore', 'logId' => $deleted[0]['logId']];
$db->exec("INSERT INTO users VALUES (6, 'z', 'NAM@example.test', NULL, 'z', '', 'Operation', 'Staff', NULL)");
uaThrows(PaymentRequestConflict::class, static function () use ($store, $restore, $director): void { $store->act($restore, $director); }, 'Restored beside a new account with the same email.');
$db->exec('DELETE FROM users WHERE ID = 6');
$store->act($restore, $director);
uaAssert($db->query('SELECT * FROM users WHERE ID = 4')->fetch(PDO::FETCH_ASSOC) == $before && $store->overview($director)['deleted'] === [], 'Wrong restore.');
uaAssert((int) $db->query('SELECT COUNT(*) FROM user_account_log WHERE snapshot IS NOT NULL')->fetchColumn() === 0, 'The copy stayed after the restore.');
uaThrows(PaymentRequestConflict::class, static function () use ($store, $restore, $director): void { $store->act($restore, $director); }, 'Restored twice.');

// a failed write leaves no log row behind
$count = $logs();
$db->exec("CREATE TRIGGER refuse BEFORE DELETE ON users BEGIN SELECT RAISE(ABORT, 'no'); END");
uaThrows(PDOException::class, static function () use ($store, $director): void { $store->act(['action' => 'delete', 'userId' => 4], $director); }, 'The failure was hidden.');
uaAssert($logs() === $count && $user(4) !== null, 'A failed delete was logged.');
$db->exec('DROP TRIGGER refuse');

// one Managing Director always stays, whoever asks
$store->act(['action' => 'delete', 'userId' => 2], $it);
uaThrows(PaymentRequestConflict::class, static function () use ($store, $it): void { $store->act(['action' => 'delete', 'userId' => 1], $it); }, 'Deleted the last Managing Director.');
uaThrows(PaymentRequestConflict::class, static function () use ($store, $update, $it): void { $store->act($update(1, 'Account', 'Staff'), $it); }, 'Moved the last Managing Director.');

$routes = require __DIR__ . '/../config/api_routes.php';
foreach (['accounts' => 'GET', 'account' => 'POST', 'previews' => 'GET'] as $name => $method) {
    $route = $routes['/api/account-access/' . $name];
    uaAssert($route['method'] === $method && strpos(file_get_contents($route['file']), "begin('{$method}', true, Permission::OP_ACCESS_MANAGE)") !== false, 'Unprotected route ' . $name);
}

echo "User account store tests passed.\n";
