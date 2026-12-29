<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/VehicleBankAccountStore.php';
require_once __DIR__ . '/../objects/PayeeDocumentStore.php';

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
$db->exec('CREATE TABLE kpattgroup_admin.vehicles_data (ID INTEGER PRIMARY KEY, VH_CODE TEXT, VH_TYPE TEXT, VH_REGIS_PLATE TEXT, VH_REGIS_PROVINCE TEXT, OWNER_NAME TEXT, VH_GPS TEXT, M_CUSTOMER TEXT)');
$db->exec("INSERT INTO kpattgroup_admin.vehicles_data VALUES (1, 'S1', 'Bus', '10-0001', 'Synthetic', ' Owner A ', ' GPS A ', 'C1'), (2, 'S2', '', '10-0002', '', NULL, '', 'C9')");
$db->exec('CREATE TABLE customer_data (ID INTEGER PRIMARY KEY, CODE TEXT, SHORT_NAME TEXT, FULL_NAME TEXT)');
$db->exec("INSERT INTO customer_data VALUES (1, 'C1', 'SYN', 'Synthetic Customer')");
$db->exec('CREATE TABLE vehicle_bank_accounts (vehicle_id INTEGER PRIMARY KEY, bank_name TEXT, account_name TEXT, account_number TEXT, branch_code TEXT, owner_name TEXT, ' .
    'updated_by_user_id INTEGER, updated_by_name TEXT, updated_at TEXT)');
$db->exec('CREATE TABLE vehicle_bank_account_logs (id INTEGER PRIMARY KEY, vehicle_id INTEGER, action TEXT, changes TEXT, actor_user_id INTEGER, actor_name TEXT, created_at TEXT)');

$store = new VehicleBankAccountStore($db, $db, $db);
$actor = ['id' => 30, 'name' => 'Synthetic Accountant'];
$body = ['vehicleId' => 1, 'bankName' => ' Synthetic Bank ', 'accountName' => 'Owner A', 'accountNumber' => '012-3-45678-9'];

$db->exec('CREATE TABLE payee_documents (vehicle_id INTEGER PRIMARY KEY, id_card_file TEXT, id_card_mime_type TEXT, id_card_owner_name TEXT, id_card_uploaded_at TEXT, bank_book_file TEXT, bank_book_mime_type TEXT, bank_book_owner_name TEXT, bank_book_uploaded_at TEXT)');
vbAssert(array_column($store->vehicles(), 'account') === [null, null], 'Every vehicle is listed before it has an account.');
vbAssert($store->vehicles()[1]['ownerName'] === null && $store->vehicles()[0]['ownerName'] === 'Owner A', 'Owner names are not cleaned.');
vbAssert(array_column($store->vehicles(), 'updatedAt') === [null, null], 'Nothing entered means no update time.');
[$known, $unknown] = $store->vehicles();
vbAssert([$known['gps'], $known['customerCode'], $known['customerShortName'], $known['customerFullName']] === ['GPS A', 'C1', 'SYN', 'Synthetic Customer'], 'GPS or customer is missing.');
vbAssert([$unknown['gps'], $unknown['customerCode'], $unknown['customerShortName']] === [null, 'C9', null], 'An unknown customer must keep its code only.');

$store->save($body, $actor);
$account = $store->vehicles()[0]['account'];
vbAssert($store->vehicles()[0]['updatedAt'] === $account['updatedAt'], 'The account dates the row.');
vbAssert($account['accountNumber'] === '0123456789' && $account['bankName'] === 'Synthetic Bank' && $account['ownerChanged'] === false, 'Not stored.');
$store->save($body, $actor);
vbAssert(count($store->history(1)) === 1, 'Saving without a change must not log.');
$store->save(['accountNumber' => '9876543210'] + $body, $actor);
$history = $store->history(1);
vbAssert($store->vehicles()[0]['account']['branchCode'] === null, 'The branch code is optional.');
vbAssert($history[0]['action'] === 'update' && $history[0]['changes'] === [['field' => 'account_number', 'before' => '0123456789', 'after' => '9876543210']], 'The change is not logged.');

$store->save(['accountNumber' => '9876543210', 'branchCode' => '0012'] + $body, $actor);
vbAssert($store->vehicles()[0]['account']['branchCode'] === '0012' && $store->history(1)[0]['changes'] === [['field' => 'branch_code', 'before' => null, 'after' => '0012']], 'The branch code is not stored or logged.');
$store->save(['accountNumber' => '9876543210'] + $body, $actor);
vbAssert(array_column($store->vehicles(), 'companyOwned') === [false, false], 'A vehicle without an owner is not a company vehicle.');
foreach ([VehicleInformationRepository::COMPANY_OWNER, 'บริษัท กุ้งพัฒนา โลจิสติกส์ จำกัด', 'บริษัท กุ้งพัฒนา โลจิสติกส์'] as $companyOwner) {
    $db->prepare('UPDATE kpattgroup_admin.vehicles_data SET OWNER_NAME = ? WHERE ID = 2')->execute([$companyOwner]);
    vbAssert(array_column($store->vehicles(), 'companyOwned') === [false, true], "Not a company vehicle: {$companyOwner}");
}

// a new vehicle shows up by itself; a new owner is flagged until the account is saved again
$db->exec("INSERT INTO kpattgroup_admin.vehicles_data VALUES (3, 'S3', 'Van', '10-0003', 'Synthetic', 'Owner C', NULL, NULL)");
$db->exec("UPDATE kpattgroup_admin.vehicles_data SET OWNER_NAME = 'Owner B' WHERE ID = 1");
$rows = $store->vehicles();
vbAssert(count($rows) === 3 && $rows[2]['ownerName'] === 'Owner C' && $rows[2]['account'] === null, 'The new vehicle is missing.');
vbAssert($rows[0]['account']['ownerChanged'] === true && $rows[0]['account']['savedOwnerName'] === 'Owner A', 'The new owner is not flagged.');
$seen = ['ownerName' => 'Owner B', 'updatedAt' => $rows[0]['account']['updatedAt']];
foreach ([['ownerName' => 'Owner A'] + $seen, ['updatedAt' => '2000-01-01 00:00:00'] + $seen, ['updatedAt' => null] + $seen] as $stale) {
    vbThrows(PaymentRequestConflict::class, static function () use ($store, $body, $stale, $actor): void { $store->save(['accountNumber' => '9876543210', 'seen' => $stale] + $body, $actor); }, 'Confirmed what the user did not see.');
}
vbAssert($store->vehicles()[0]['account']['ownerChanged'] === true, 'A refused confirmation must keep the flag.');
$store->save(['accountNumber' => '9876543210', 'seen' => $seen] + $body, $actor);
vbAssert($store->vehicles()[0]['account']['ownerChanged'] === false && $store->history(1)[0]['changes'][0]['field'] === 'owner_name', 'Confirming the account must clear the flag.');

$store->delete(1, $actor);
vbAssert($store->vehicles()[0]['account'] === null && $store->history(1)[0]['action'] === 'delete', 'Not deleted, or the history is gone.');
vbThrows(PaymentRequestNotFound::class, static function () use ($store, $actor): void { $store->delete(1, $actor); }, 'Deleted twice.');
vbThrows(PaymentRequestNotFound::class, static function () use ($store, $body, $actor): void { $store->save(['vehicleId' => 99] + $body, $actor); }, 'Saved for an unknown vehicle.');
foreach ([['bankName' => ' '], ['accountName' => null], ['accountNumber' => ''], ['accountNumber' => '12ab'], ['branchCode' => '1a'], ['vehicleId' => 0]] as $bad) {
    vbThrows(InvalidArgumentException::class, static function () use ($store, $body, $bad, $actor): void { $store->save($bad + $body, $actor); }, 'Saved ' . json_encode($bad));
}
vbAssert($db->query('SELECT OWNER_NAME FROM kpattgroup_admin.vehicles_data WHERE ID = 1')->fetchColumn() === 'Owner B', 'The vehicle itself must never change.');

// documents: one row per vehicle; a new file replaces that kind only and hands back the old reference
$documents = new PayeeDocumentStore($db, $db);
$put = static function (string $kind, string $name) use ($documents): ?string {
    return $documents->put(1, $kind, $documents->ownerOf(1), ['name' => base64_encode($name), 'mime' => 'application/pdf', 'size' => 9]);
};
vbAssert($put('id_card', 'old.pdf') === null && array_column($documents->documents(1), 'kind') === ['id_card'], 'The first document replaces nothing.');
vbAssert(array_filter(array_column($store->vehicles(), 'documentKinds', 'vehicleId')) === [1 => ['id_card']], 'The list must tell which documents exist.');
vbAssert($put('bank_book', 'book.pdf') === null && $put('id_card', 'new.pdf') === base64_encode('old.pdf'), 'Only the same kind is replaced.');
vbAssert((int) $db->query('SELECT COUNT(*) FROM payee_documents')->fetchColumn() === 1, 'A vehicle must keep one row.');
$db->exec("UPDATE payee_documents SET id_card_uploaded_at = '2026-01-02 00:00:00', bank_book_uploaded_at = '2026-01-03 00:00:00'");
vbAssert(array_filter(array_column($store->vehicles(), 'updatedAt', 'vehicleId')) === [1 => '2026-01-03 00:00:00'], 'Without an account the newest document dates the row.');
$listed = $documents->documents(1);
vbAssert(array_column($listed, 'kind') === ['id_card', 'bank_book'] && $listed[0]['ownerName'] === 'Owner B' && array_keys($listed[0]) === ['kind', 'mimeType', 'ownerName', 'uploadedAt'], 'Wrong documents.');
vbAssert($documents->documents(3) === [] && $documents->file(1, 'id_card') === ['stored_name' => base64_encode('new.pdf'), 'original_name' => 'new.pdf', 'mime_type' => 'application/pdf'] && $documents->file(1, 'bank_book')['stored_name'] === base64_encode('book.pdf'), 'Wrong file.');
vbThrows(PaymentRequestNotFound::class, static function () use ($documents): void { $documents->ownerOf(99); }, 'A document for an unknown vehicle.');
vbThrows(PaymentRequestNotFound::class, static function () use ($documents): void { $documents->file(99, 'id_card'); }, 'Opened a missing document.');
foreach ([null, 'passport', ['id_card']] as $bad) {
    vbThrows(InvalidArgumentException::class, static function () use ($bad): void { PayeeDocumentStore::kind($bad); }, 'Accepted the kind ' . json_encode($bad));
}

echo "VehicleBankAccount tests passed.\n";
