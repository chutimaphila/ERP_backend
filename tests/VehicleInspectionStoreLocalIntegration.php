<?php

declare(strict_types=1);

// Opt-in (not *Test.php): exercises VehicleInspectionStore against the Local MariaDB clone at 127.0.0.1:3307.
// Writes only synthetic year-2099 rows in kpattgroup_vehicles and removes them at the end; ERP tables are read only.

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleInspectionInput.php';
require_once __DIR__ . '/../objects/VehicleInspectionStore.php';

$cfg = DatabaseConfig::fromEnvironment();
if (($_ENV['APP_ENV'] ?? '') !== 'local' || $cfg->host() !== '127.0.0.1' || $cfg->port() !== 3307) {
    fwrite(STDERR, "Refusing: Local 127.0.0.1:3307 only.\n");
    exit(2);
}

function storeAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function storeExpect(string $class, callable $call, string $label): void
{
    try {
        $call();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException("Expected {$class}: {$label}");
}

function storeInput(int $roundId, int $vehicleId, ?int $parentId, array $failures = [], array $additions = []): array
{
    $items = [];
    for ($no = 1; $no <= 32; $no++) {
        $items[] = isset($failures[$no])
            ? ['itemNo' => $no, 'result' => 'FAIL', 'problemType' => 'Test', 'description' => $failures[$no]]
            : ['itemNo' => $no, 'result' => 'PASS'];
    }
    $pending = $failures !== [] || $additions !== [];
    return VehicleInspectionInput::inspection([
        'roundId' => $roundId, 'vehicleId' => $vehicleId, 'parentId' => $parentId, 'formType' => 'BUS',
        'inspectionDate' => '2099-12-02', 'items' => $items, 'additions' => $additions,
        'reinspectionDate' => $pending ? '2099-12-09' : null,
    ], true);
}

$db = Database::connect('kpattgroup_vehicles');
$admin = Database::connect('kpattgroup_admin');
$store = new VehicleInspectionStore($db, $admin, Database::connect('kpattgroup_mk'));
$vehicle = $admin->query("SELECT ID, M_CUSTOMER FROM vehicles_data WHERE M_CUSTOMER IS NOT NULL AND TRIM(M_CUSTOMER) <> '' ORDER BY ID LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
storeAssert(count($vehicle) === 2, 'Need two Local vehicles with a customer.');
$actor = ['id' => 999999, 'role' => 'Maintenance', 'name' => 'Synthetic Tester'];
$assertions = 0;

$cleanup = static function () use ($db): void {
    $db->exec('DELETE i FROM vi_inspections i JOIN vi_rounds r ON r.id = i.round_id WHERE r.year = 2099 AND i.parent_id IS NOT NULL');
    $db->exec('DELETE i FROM vi_inspections i JOIN vi_rounds r ON r.id = i.round_id WHERE r.year = 2099');
    $db->exec('DELETE FROM vi_rounds WHERE year = 2099');
};
$cleanup();

try {
    $roundId = $store->createRound(['year' => 2099, 'roundNo' => 1, 'month' => 12, 'remarks' => null], $actor);
    storeExpect(VehicleInspectionConflict::class, static function () use ($store, $actor): void {
        $store->createRound(['year' => 2099, 'roundNo' => 1, 'month' => 1, 'remarks' => null], $actor);
    }, 'duplicate round');
    $assertions += 2;

    $v1 = (int) $vehicle[0]['ID'];
    $v2 = (int) $vehicle[1]['ID'];
    $first = $store->createInspection(storeInput($roundId, $v1, null, [3 => 'Light out'], [['id' => null, 'name' => 'Seat', 'description' => 'Torn']]), $actor)['id'];
    storeExpect(VehicleInspectionConflict::class, static function () use ($store, $roundId, $v1, $actor): void {
        $store->createInspection(storeInput($roundId, $v1, null), $actor);
    }, 'second first-inspection');
    storeExpect(VehicleInspectionNotFound::class, static function () use ($store, $roundId, $v2, $first, $actor): void {
        $store->createInspection(storeInput($roundId, $v2, $first), $actor);
    }, 'correction for another vehicle');
    $assertions += 2;

    $detail = $store->getInspection($first, null);
    storeAssert($detail['status'] === 'PENDING_CORRECTION' && $detail['recordedBy'] === 'Synthetic Tester', 'Recorded status/name wrong.');
    storeAssert(count($detail['items']) === 32 && $detail['items'][2]['result'] === 'FAIL' && count($detail['additions']) === 1, 'Detail rows wrong.');
    storeAssert($detail['customerCode'] === trim($vehicle[0]['M_CUSTOMER']), 'Customer code snapshot wrong.');
    $assertions += 3;

    // edit keeps the Addition by id, records last updated by
    $edit = storeInput($roundId, $v1, null, [3 => 'Light still out'], [['id' => $detail['additions'][0]['id'], 'name' => 'Seat', 'description' => 'Torn more']]);
    $edit['id'] = $first;
    $store->updateInspection($edit, ['name' => 'Editor'] + $actor);
    $edited = $store->getInspection($first, null);
    storeAssert($edited['updatedBy'] === 'Editor' && $edited['additions'][0]['id'] === $detail['additions'][0]['id']
        && $edited['additions'][0]['description'] === 'Torn more' && $edited['items'][2]['description'] === 'Light still out', 'Update wrong.');
    $assertions++;

    // images: only on FAIL items / own Additions; edit drops images of items that pass now and of removed Additions
    $additionId = $edited['additions'][0]['id'];
    $itemImage = $store->addImage($first, 3, null, str_repeat('a', 32) . '.jpg', 100);
    $store->addImage($first, null, $additionId, str_repeat('b', 32) . '.jpg', 100);
    storeExpect(InvalidArgumentException::class, static function () use ($store, $first): void {
        $store->addImage($first, 4, null, str_repeat('c', 32) . '.jpg', 100);
    }, 'image on a PASS item');
    storeAssert(count($store->getInspection($first, null)['images']) === 2 && $store->imageFile($itemImage, null) === str_repeat('a', 32) . '.jpg', 'Images not listed.');
    storeExpect(VehicleInspectionNotFound::class, static function () use ($store, $itemImage): void { $store->imageFile($itemImage, ['~none']); }, 'scoped image');
    $kept = storeInput($roundId, $v1, null, [3 => 'Light still out'], [['id' => null, 'name' => 'Mirror', 'description' => 'Cracked']]);
    $kept['id'] = $first;
    $saved = $store->updateInspection($kept, $actor);
    storeAssert($saved['removedImages'] === [str_repeat('b', 32) . '.jpg'] && count($saved['additionIds']) === 1 && $saved['additionIds'][0] !== $additionId, 'Removed Addition image not returned.');
    $passAll = storeInput($roundId, $v1, null, [], [['id' => $saved['additionIds'][0], 'name' => 'Mirror', 'description' => 'Cracked']]);
    $passAll['id'] = $first;
    storeAssert($store->updateInspection($passAll, $actor)['removedImages'] === [str_repeat('a', 32) . '.jpg'], 'Passed item image not returned.');
    storeAssert($store->getInspection($first, null)['images'] === [], 'Orphan image rows left.');
    $store->updateInspection($edit, $actor); // back to item 3 FAIL for the rest of the run
    $assertions += 6;

    // closed round: no new first inspection, corrections still allowed; latest entry drives round counts
    $store->closeRound($roundId);
    storeExpect(VehicleInspectionConflict::class, static function () use ($store, $roundId, $v2, $actor): void {
        $store->createInspection(storeInput($roundId, $v2, null), $actor);
    }, 'first inspection in closed round');
    $correction = $store->createInspection(storeInput($roundId, $v1, $first), $actor)['id'];
    $round = array_values(array_filter($store->listRounds(null), static function (array $r) use ($roundId): bool { return $r['id'] === $roundId; }))[0];
    storeAssert($round['status'] === 'closed' && $round['inspectedVehicles'] === 1 && $round['pendingCorrectionVehicles'] === 0, 'Round counts ignore the latest correction.');
    $assertions += 2;

    // Operation scope: a factory outside the list sees nothing
    storeAssert($store->listInspections($roundId, ['~none']) === [] && count($store->listInspections($roundId, null)) === 2, 'Scope filter wrong.');
    storeExpect(VehicleInspectionNotFound::class, static function () use ($store, $first): void { $store->getInspection($first, ['~none']); }, 'scoped detail');
    $assertions += 2;

    // deleting a correction leaves the first inspection; deleting the first removes everything
    $store->deleteInspection($correction);
    storeAssert(count($store->listInspections($roundId, null)) === 1, 'Deleting a correction removed more.');
    $second = $store->createInspection(storeInput($roundId, $v1, $first, [3 => 'Still out']), $actor)['id'];
    $store->addImage($second, 3, null, str_repeat('d', 32) . '.jpg', 100);
    storeAssert($store->deleteInspection($first) === [str_repeat('d', 32) . '.jpg'], 'Delete did not return the correction image.');
    storeAssert($store->listInspections($roundId, null) === [], 'Delete did not remove corrections.');
    storeAssert((int) $db->query("SELECT COUNT(*) FROM vi_inspection_items WHERE inspection_id IN ({$first}, {$second})")->fetchColumn() === 0, 'Items left behind.');
    $assertions += 4;
} finally {
    $cleanup();
}
storeAssert((int) $db->query('SELECT COUNT(*) FROM vi_rounds WHERE year = 2099')->fetchColumn() === 0, 'Cleanup failed.');
echo "VehicleInspectionStoreLocalIntegration: " . ($assertions + 1) . " assertions passed\n";
