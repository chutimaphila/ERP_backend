<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleBankAccountStore.php';

// Payee accounts of vehicles and their history, against an in-memory SQLite copy of the tables.

function vbAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function vbThrows(string $class, callable $action, string $message): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        vbAssert($exception instanceof $class, $message . ' (got ' . get_class($exception) . ': ' . $exception->getMessage() . ')');
        return;
    }
    throw new RuntimeException($message . ' (nothing thrown)');
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("ATTACH DATABASE ':memory:' AS kpattgroup_admin");
$db->exec('CREATE TABLE kpattgroup_admin.vehicles_data (ID INTEGER PRIMARY KEY, VH_CODE TEXT, VH_TYPE TEXT, VH_REGIS_PLATE TEXT, VH_REGIS_PROVINCE TEXT, OWNER_NAME TEXT)');
$db->exec("INSERT INTO kpattgroup_admin.vehicles_data VALUES (1, 'S1', 'Bus', '10-0001', 'Synthetic', ' Owner A '), (2, 'S2', '', '10-0002', '', NULL)");
$db->exec('CREATE TABLE vehicle_bank_accounts (vehicle_id INTEGER PRIMARY KEY, bank_name TEXT, account_name TEXT, account_number TEXT, owner_name TEXT, ' .
    'updated_by_user_id INTEGER, updated_by_name TEXT, updated_at TEXT)');
$db->exec('CREATE TABLE vehicle_bank_account_logs (id INTEGER PRIMARY KEY, vehicle_id INTEGER, action TEXT, changes TEXT, actor_user_id INTEGER, actor_name TEXT, created_at TEXT)');

$store = new VehicleBankAccountStore($db, $db);
$actor = ['id' => 30, 'name' => 'Synthetic Accountant'];
$body = ['vehicleId' => 1, 'bankName' => ' Synthetic Bank ', 'accountName' => 'Owner A', 'accountNumber' => '012-3-45678-9'];

vbAssert(array_column($store->vehicles(), 'account') === [null, null], 'Every vehicle is listed before it has an account.');
vbAssert($store->vehicles()[1]['ownerName'] === null && $store->vehicles()[0]['ownerName'] === 'Owner A', 'Owner names are not cleaned.');

$store->save($body, $actor);
$account = $store->vehicles()[0]['account'];
vbAssert($account['accountNumber'] === '0123456789' && $account['bankName'] === 'Synthetic Bank' && $account['ownerChanged'] === false, 'Not stored.');
$store->save($body, $actor);
vbAssert(count($store->history(1)) === 1, 'Saving without a change must not log.');
$store->save(['accountNumber' => '9876543210'] + $body, $actor);
$history = $store->history(1);
vbAssert($history[0]['action'] === 'update' && $history[0]['changes'] === [['field' => 'account_number', 'before' => '0123456789', 'after' => '9876543210']], 'The change is not logged.');

// a new vehicle shows up by itself; a new owner is flagged until the account is saved again
$db->exec("INSERT INTO kpattgroup_admin.vehicles_data VALUES (3, 'S3', 'Van', '10-0003', 'Synthetic', 'Owner C')");
$db->exec("UPDATE kpattgroup_admin.vehicles_data SET OWNER_NAME = 'Owner B' WHERE ID = 1");
$rows = $store->vehicles();
vbAssert(count($rows) === 3 && $rows[2]['ownerName'] === 'Owner C' && $rows[2]['account'] === null, 'The new vehicle is missing.');
vbAssert($rows[0]['account']['ownerChanged'] === true && $rows[0]['account']['savedOwnerName'] === 'Owner A', 'The new owner is not flagged.');
$store->save(['accountNumber' => '9876543210'] + $body, $actor);
vbAssert($store->vehicles()[0]['account']['ownerChanged'] === false && $store->history(1)[0]['changes'][0]['field'] === 'owner_name', 'Confirming the account must clear the flag.');

$store->delete(1, $actor);
vbAssert($store->vehicles()[0]['account'] === null && $store->history(1)[0]['action'] === 'delete', 'Not deleted, or the history is gone.');
vbThrows(PaymentRequestNotFound::class, static function () use ($store, $actor): void { $store->delete(1, $actor); }, 'Deleted twice.');
vbThrows(PaymentRequestNotFound::class, static function () use ($store, $body, $actor): void { $store->save(['vehicleId' => 99] + $body, $actor); }, 'Saved for an unknown vehicle.');
foreach ([['bankName' => ' '], ['accountName' => null], ['accountNumber' => ''], ['accountNumber' => '12ab'], ['vehicleId' => 0]] as $bad) {
    vbThrows(InvalidArgumentException::class, static function () use ($store, $body, $bad, $actor): void { $store->save($bad + $body, $actor); }, 'Saved ' . json_encode($bad));
}
vbAssert($db->query('SELECT OWNER_NAME FROM kpattgroup_admin.vehicles_data WHERE ID = 1')->fetchColumn() === 'Owner B', 'The vehicle itself must never change.');

echo "VehicleBankAccount tests passed.\n";
