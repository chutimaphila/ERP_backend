<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/PaymentDashboardStore.php';

// What counts as spending and how budgets are stored, against an in-memory SQLite copy of the tables.

function pdAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE pr_requests (id INTEGER PRIMARY KEY, status TEXT, department TEXT, expense_type TEXT, total TEXT, paid_amount TEXT, wht_amount TEXT)');
$db->exec('CREATE TABLE pr_logs (id INTEGER PRIMARY KEY, request_id INTEGER, action TEXT, created_at TEXT)');
$db->exec('CREATE TABLE pr_budgets (budget_year INTEGER, department TEXT, budget_month INTEGER, amount TEXT, updated_by_user_id INTEGER, ' .
    'updated_by_name TEXT, updated_at TEXT, PRIMARY KEY (budget_year, department, budget_month))');
$add = static function (string $status, string $department, string $type, string $total, ?string $paid, ?string $completed) use ($db): void {
    $db->prepare('INSERT INTO pr_requests (status, department, expense_type, total, paid_amount) VALUES (?, ?, ?, ?, ?)')->execute([$status, $department, $type, $total, $paid]);
    $id = $db->lastInsertId();
    $db->prepare("INSERT INTO pr_logs (request_id, action, created_at) VALUES (?, 'submit', '2026-01-01 08:00:00')")->execute([$id]);
    if ($completed !== null) {
        $db->prepare("INSERT INTO pr_logs (request_id, action, created_at) VALUES (?, 'complete', ?)")->execute([$id, $completed]);
    }
};
$add('done', 'Safety', 'vehicle', '100.00', '90.50', '2026-12-31 23:59:59'); // the paid amount counts, not the total
$db->exec("UPDATE pr_requests SET wht_amount = '3.00', paid_amount = '87.50' WHERE id = 1"); // withheld tax counts as spending
$add('done', 'Safety', 'vehicle', '10.00', null, '2026-12-01 00:00:00'); // completed before paid_amount existed
$add('done', 'Marketing', 'other', '5.00', '5.00', '2025-01-01 00:00:00');
$add('done', 'Marketing', 'other', '7.00', '7.00', '2024-12-31 23:59:59'); // two years back
$add('done', 'Marketing', 'other', '8.00', '8.00', '2027-01-01 00:00:00'); // next year
$add('processing', 'Safety', 'vehicle', '999.00', null, null);
$add('reviewed', 'Safety', 'bonus', '40.00', null, null);
$add('reviewed', 'Safety', 'bonus', '2.50', null, null);
$add('reviewed', 'Old team', 'bonus', '1.00', null, null);

$store = new PaymentDashboardStore($db, ['Safety', 'Marketing']);
$summary = $store->summary(2026);
pdAssert($summary['spending'] === [
    ['year' => 2025, 'month' => 1, 'department' => 'Marketing', 'expenseType' => 'other', 'amount' => '5.00'],
    ['year' => 2026, 'month' => 12, 'department' => 'Safety', 'expenseType' => 'vehicle', 'amount' => '100.50'],
], 'Wrong spending: ' . json_encode($summary['spending']));
pdAssert($summary['waiting'] === [
    ['department' => 'Old team', 'count' => 1, 'total' => '1.00'],
    ['department' => 'Safety', 'count' => 2, 'total' => '42.50'],
], 'Wrong waiting requests.');
pdAssert($summary['departments'] === ['Safety', 'Marketing', 'Old team'] && $summary['firstYear'] === 2024 && $summary['budgets'] === [], 'Wrong frame.');

$actor = ['id' => 20, 'role' => 'Managing Director', 'name' => 'Synthetic Director', 'posit' => null];
$months = static function (array $set): array {
    return array_replace(array_fill(0, 12, ''), $set);
};
$store->saveBudgets(['year' => 2026, 'budgets' => [
    ['department' => 'Safety', 'yearly' => '1200', 'monthly' => $months([0 => '100.5', 11 => '0'])],
    ['department' => 'Marketing', 'yearly' => null, 'monthly' => $months([5 => '30'])],
]], $actor);
$expected = array_fill(0, 12, null);
$expected[0] = '100.50';
$expected[11] = '0.00';
$budgets = $store->summary(2026)['budgets'];
pdAssert($budgets[1] === ['department' => 'Safety', 'yearly' => '1200.00', 'monthly' => $expected], 'Budget not stored: ' . json_encode($budgets));
pdAssert($budgets[0]['yearly'] === null && $budgets[0]['monthly'][5] === '30.00', 'A monthly budget needs no yearly one.');
pdAssert($store->summary(2025)['budgets'] === [], 'A budget leaked into another year.');

// saving one department again clears what was blanked and leaves the others alone
$store->saveBudgets(['year' => 2026, 'budgets' => [['department' => 'Safety', 'yearly' => '50', 'monthly' => $months([])]]], $actor);
$budgets = $store->summary(2026)['budgets'];
pdAssert(count($budgets) === 2 && $budgets[1]['yearly'] === '50.00' && $budgets[1]['monthly'] === array_fill(0, 12, null), 'Budget not replaced.');

$good = ['department' => 'Safety', 'yearly' => '1', 'monthly' => $months([])];
foreach ([null, [], ['year' => 2026], ['year' => '26', 'budgets' => [$good]], ['year' => 2026, 'budgets' => []], ['year' => 2026, 'budgets' => ['x']],
    ['year' => 2026, 'budgets' => [['department' => 'Nobody'] + $good]], ['year' => 2026, 'budgets' => [$good, $good]],
    ['year' => 2026, 'budgets' => [['yearly' => '-1'] + $good]], ['year' => 2026, 'budgets' => [['yearly' => 5] + $good]],
    ['year' => 2026, 'budgets' => [['yearly' => '1.234'] + $good]], ['year' => 2026, 'budgets' => [['monthly' => ['1']] + $good]]] as $bad) {
    $refused = false;
    try {
        $store->saveBudgets($bad, $actor);
    } catch (InvalidArgumentException $exception) {
        $refused = true;
    }
    pdAssert($refused, 'Accepted ' . json_encode($bad));
}
pdAssert($store->summary(2026)['budgets'] === $budgets, 'A refused save changed something.');

// Admin and AdminHR are one department on the dashboard, with one budget; AdminIT is shown as IT
$add('done', 'Admin', 'internal', '10.00', '10.00', '2026-03-01 00:00:00');
$add('done', 'AdminHR', 'internal', '20.00', '20.00', '2026-03-01 00:00:00');
$add('reviewed', 'AdminIT', 'internal', '3.00', null, null);
$grouped = new PaymentDashboardStore($db, ['Admin', 'AdminHR', 'AdminIT']);
$grouped->saveBudgets(['year' => 2026, 'budgets' => [['department' => 'HR&GA'] + $good]], $actor);
$summary = $grouped->summary(2026);
pdAssert(array_slice($summary['departments'], 0, 2) === ['HR&GA', 'IT'] && array_intersect($summary['departments'], ['Admin', 'AdminHR', 'AdminIT']) === [], 'Departments not grouped.');
$amounts = array_column(array_filter($summary['spending'], static function (array $row): bool {
    return $row['department'] === 'HR&GA';
}), 'amount');
pdAssert($amounts === ['10.00', '20.00'] && in_array('IT', array_column($summary['waiting'], 'department'), true), 'Grouped figures are wrong.');
pdAssert(in_array('HR&GA', array_column($summary['budgets'], 'department'), true), 'Grouped budget not stored.');

// by role only the Managing Director sees the dashboard, sets budgets and (with Account and AdminIT) sees payees; AdminIT holds the rest only where APP_ENV is exactly "local"
pdAssert(Permission::isKnown(Permission::PAYMENT_DASHBOARD_USE), 'Unknown dashboard permission.');
$savedEnvironment = $_ENV['APP_ENV'] ?? null;
foreach ([[null, false], ['production', false], ['', false], ['LOCAL', false], ['local', true]] as [$environment, $adminIt]) {
    unset($_ENV['APP_ENV']);
    if ($environment !== null) {
        $_ENV['APP_ENV'] = $environment;
    }
    $policy = require __DIR__ . '/../config/authorization.php';
    foreach ([
        Permission::PAYMENT_DASHBOARD_USE => ['Managing Director'], Permission::PAYMENT_BUDGET_WRITE => ['Managing Director'],
        Permission::PAYEE_READ => ['Account', 'Managing Director', 'AdminIT'], Permission::PAYEE_WRITE => ['Account'], Permission::PAYEE_DOCUMENT_READ => ['Account', 'AdminIT'], Permission::PAYEE_DOCUMENT_WRITE => ['Account', 'AdminIT'],
    ] as $permission => $expected) {
        $holders = array_keys(array_filter($policy, static function (array $permissions) use ($permission): bool {
            return in_array($permission, $permissions, true);
        }));
        pdAssert($holders === array_values(array_unique(array_merge($expected, $adminIt ? ['AdminIT'] : []))), "Wrong roles for {$permission} and APP_ENV " . json_encode($environment));
    }
}
unset($_ENV['APP_ENV']);
if ($savedEnvironment !== null) {
    $_ENV['APP_ENV'] = $savedEnvironment;
}

echo "PaymentDashboard tests passed.\n";
