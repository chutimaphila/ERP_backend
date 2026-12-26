<?php

declare(strict_types=1);

// Opt-in (not *Test.php): exercises VehicleInspectionStore against the Local MariaDB clone at 127.0.0.1:3307.
// Writes only synthetic year-2099 rows in kpattgroup_vehicles and removes them at the end; ERP tables are read only.

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/VehicleInspectionInput.php';
require_once __DIR__ . '/../objects/VehicleInspectionStore.php';
require_once __DIR__ . '/../objects/VehicleInspectionPlanStore.php';
require_once __DIR__ . '/../objects/VehicleInspectionRegistrationStore.php';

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
    $db->exec('DELETE p FROM vi_plans p JOIN vi_rounds r ON r.id = p.round_id WHERE r.year = 2099');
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
    // a correction takes evidence photos on items that pass now, and an edit keeps them
    $store->addImage($correction, 3, null, str_repeat('f', 32) . '.jpg', 100);
    $correctionEdit = storeInput($roundId, $v1, $first);
    $correctionEdit['id'] = $correction;
    storeAssert($store->updateInspection($correctionEdit, $actor)['removedImages'] === [] && count($store->getInspection($correction, null)['images']) === 1, 'Correction evidence photo dropped.');
    $assertions += 3;

    // a passed Addition has no row on the correction: its evidence links to the first inspection's Addition
    $firstAddition = $store->getInspection($first, null)['additions'][0];
    $file = static function (int $n): string { return str_repeat('9', 31) . $n . '.jpg'; };
    $store->addImage($correction, null, $firstAddition['id'], $file(1), 100);
    $evidence = $store->getInspection($correction, null)['images'][1];
    storeAssert($evidence['additionId'] === $firstAddition['id'] && $evidence['additionName'] === $firstAddition['name']
        && $store->getInspection($first, null)['images'] === [], 'Addition evidence not on the correction.');
    storeAssert($store->updateInspection($correctionEdit, $actor)['removedImages'] === [], 'Correction edit dropped the Addition evidence.');
    $store->openRound($roundId);
    $other = $store->createInspection(storeInput($roundId, $v2, null, [], [['id' => null, 'name' => 'Seat', 'description' => 'Torn']]), $actor)['id'];
    $store->closeRound($roundId);
    $otherAddition = $store->getInspection($other, null)['additions'][0]['id'];
    storeExpect(VehicleInspectionNotFound::class, static function () use ($store, $correction, $otherAddition, $file): void {
        $store->addImage($correction, null, $otherAddition, $file(2), 100);
    }, "another vehicle's Addition");
    storeExpect(VehicleInspectionNotFound::class, static function () use ($store, $other, $firstAddition, $file): void {
        $store->addImage($other, null, $firstAddition['id'], $file(2), 100);
    }, 'foreign Addition on a first inspection');
    // evidence on a sibling correction's own Addition: deleting that sibling returns the file its cascade removes
    $sibling = $store->createInspection(storeInput($roundId, $v1, $first, [], [['id' => null, 'name' => 'Late', 'description' => 'Loose']]), $actor);
    $store->addImage($correction, null, $sibling['additionIds'][0], $file(3), 100);
    storeAssert($store->deleteInspection($sibling['id']) === [$file(3)], 'Cascaded evidence file not returned on delete.');
    // removing the Addition from the first inspection returns the correction's evidence file too
    $noAddition = storeInput($roundId, $v1, null, [3 => 'Light still out']);
    $noAddition['id'] = $first;
    storeAssert($store->updateInspection($noAddition, $actor)['removedImages'] === [$file(1)], 'Evidence file of a removed Addition not returned.');
    storeAssert(count($store->getInspection($correction, null)['images']) === 1, 'Evidence row of a removed Addition left.');
    $store->updateInspection(['additions' => [['id' => null] + $firstAddition]] + $edit, $actor); // Addition back for the rest of the run
    $store->deleteInspection($other);
    $assertions += 7;

    // Operation scope: a factory outside the list sees nothing
    storeAssert($store->listInspections($roundId, ['~none']) === [] && count($store->listInspections($roundId, null)) === 2, 'Scope filter wrong.');
    storeExpect(VehicleInspectionNotFound::class, static function () use ($store, $first): void { $store->getInspection($first, ['~none']); }, 'scoped detail');
    $assertions += 2;

    // plan: X/Y per planned factory, the inspected factory outside the plan, acknowledgement reset on a real change
    $mk = Database::connect('kpattgroup_mk');
    $plans = new VehicleInspectionPlanStore($db, $admin, $mk, Database::connect('kpattgroup_user'));
    // plans: the round is reused by year/round number; month mismatch and a second plan for the same group are 409
    $planInput = ['year' => 2099, 'roundNo' => 1, 'month' => 12, 'vehicleGroup' => 'subcontract', 'title' => 'Synthetic plan', 'open' => true];
    $created = $plans->createPlan($planInput, $actor);
    $planId = $created['id'];
    storeAssert($created['roundId'] === $roundId, 'Plan did not reuse the round.');
    storeExpect(VehicleInspectionConflict::class, static function () use ($plans, $planInput, $actor): void { $plans->createPlan($planInput, $actor); }, 'second plan for the group');
    storeExpect(VehicleInspectionConflict::class, static function () use ($plans, $planInput, $actor): void {
        $plans->createPlan(['month' => 11, 'vehicleGroup' => 'company'] + $planInput, $actor);
    }, 'month mismatch');
    $company = $plans->createPlan(['vehicleGroup' => 'company'] + $planInput, $actor);
    storeAssert($company['roundId'] === $roundId && count($plans->listPlans(null)) >= 2, 'Company plan not listed in the same round.');
    $plans->deletePlan($company['id']);
    $assertions += 4;
    $code1 = trim($vehicle[0]['M_CUSTOMER']);
    $known = $mk->prepare('SELECT COUNT(*) FROM customer_data WHERE CODE = ?');
    $known->execute([$code1]);
    storeAssert((int) $known->fetchColumn() === 1, 'Vehicle 1 factory must exist in customer_data.');
    $other = $mk->prepare("SELECT CODE FROM customer_data WHERE CODE <> ? AND TRIM(CODE) <> '' ORDER BY ID LIMIT 1");
    $other->execute([$code1]);
    $code2 = (string) $other->fetchColumn();
    $count1 = $admin->prepare('SELECT COUNT(*) FROM vehicles_data WHERE TRIM(M_CUSTOMER) = ?');
    $count1->execute([$code1]);
    $expected1 = (int) $count1->fetchColumn();

    $a1 = $plans->createAppointment(['planId' => $planId, 'date' => '2099-12-02', 'location' => 'K-PATT', 'customerCodes' => [$code2]]);
    $plan = $plans->plan($planId, null);
    storeAssert(count($plan['progress']) === 1 && $plan['progress'][0]['code'] === $code2 && $plan['progress'][0]['inspectedVehicles'] === 0, 'Planned factory progress wrong.');
    storeAssert(count($plan['outsidePlan']) === 1 && $plan['outsidePlan'][0]['code'] === $code1 && $plan['outsidePlan'][0]['inspectedVehicles'] === 1, 'Outside-plan group wrong.');
    $a2 = $plans->createAppointment(['planId' => $planId, 'date' => '2099-12-03', 'location' => 'Office Rayong', 'customerCodes' => [$code1, $code2]]);
    $plan = $plans->plan($planId, null);
    $p1 = array_values(array_filter($plan['progress'], static function (array $p) use ($code1): bool { return $p['code'] === $code1; }))[0];
    storeAssert($p1['expectedVehicles'] === $expected1 && $p1['inspectedVehicles'] === 1 && $p1['pendingCorrectionVehicles'] === 0 && $plan['outsidePlan'] === [], 'X/Y wrong once planned.');
    $assertions += 3;

    $db->prepare("UPDATE vi_appointment_factories SET acknowledged_by_name = 'Synthetic OP', acknowledged_at = NOW() WHERE appointment_id = ?")->execute([$a2]);
    $same = ['id' => $a2, 'date' => '2099-12-03', 'location' => 'Office Rayong', 'customerCodes' => [$code2, $code1]];
    storeAssert($plans->updateAppointment($same, $actor) === false, 'No-op edit reported a change.');
    storeAssert($plans->plan($planId, null)['appointments'][1]['factories'][0]['acknowledgedBy'] === 'Synthetic OP', 'No-op edit cleared acknowledgement.');
    storeAssert($plans->updateAppointment(['location' => 'K-PATT'] + $same, $actor) === true, 'Edit not reported.');
    $changed = $plans->plan($planId, null)['appointments'][1];
    storeAssert($changed['planChanged'] && $changed['location'] === 'K-PATT' && $changed['updatedBy'] === 'Synthetic Tester'
        && $changed['factories'][0]['acknowledgedBy'] === null, 'Edit did not reset acknowledgement.');
    $assertions += 4;

    $scoped = $plans->plan($planId, [$code2]);
    storeAssert(count($scoped['appointments']) === 2 && count($scoped['appointments'][1]['factories']) === 1 && $scoped['outsidePlan'] === []
        && count($scoped['progress']) === 1, 'Operation scope leaks other factories.');
    storeAssert($plans->plan($planId, ['~none'])['appointments'] === [], 'Scope without factories sees appointments.');
    storeExpect(InvalidArgumentException::class, static function () use ($plans, $planId): void {
        $plans->createAppointment(['planId' => $planId, 'date' => '2099-12-02', 'location' => 'X', 'customerCodes' => ['~~~']]);
    }, 'unknown factory');
    $plans->deleteAppointment($a1);
    storeAssert(count($plans->plan($planId, null)['appointments']) === 1, 'Appointment not deleted.');
    storeAssert(array_column($plans->listPlans([999999999]), 'id') === [] && in_array($planId, array_column($plans->listPlans(null), 'id'), true), 'Plan list scope wrong.');
    storeExpect(VehicleInspectionNotFound::class, static function () use ($plans, $a1): void { $plans->deleteAppointment($a1); }, 'deleting twice');
    $assertions += 6;

    // acknowledgement: notices list open rounds only, one OP per factory is enough, plan-changed clears when all are done
    $ids = $mk->prepare('SELECT ID FROM customer_data WHERE CODE = ?');
    $ids->execute([$code1]);
    $id1 = (int) $ids->fetchColumn();
    $ids->execute([$code2]);
    $id2 = (int) $ids->fetchColumn();
    storeAssert($plans->notices(null)['appointments'] === [] || !in_array($a2, array_column($plans->notices(null)['appointments'], 'id'), true), 'Closed round listed in notices.');
    $db->prepare("UPDATE vi_rounds SET status = 'open' WHERE id = ?")->execute([$roundId]);
    $mine = $plans->notices([$id2]);
    $notice = array_values(array_filter($mine['appointments'], static function (array $n) use ($a2): bool { return $n['id'] === $a2; }))[0];
    storeAssert($notice['pending'] && count($notice['factories']) === 1 && $notice['factories'][0]['code'] === $code2, 'Notice scope wrong.');
    $plans->acknowledge($a2, [$id2], ['id' => 4242, 'name' => 'Synthetic OP']);
    $after = $plans->plan($planId, null)['appointments'][0];
    $ackOf = static function (array $appointment, string $code): ?string {
        foreach ($appointment['factories'] as $factory) {
            if ($factory['code'] === $code) {
                return $factory['acknowledgedBy'];
            }
        }
        return 'missing';
    };
    storeAssert($ackOf($after, $code2) === 'Synthetic OP' && $ackOf($after, $code1) === null && $after['planChanged'], 'Partial acknowledgement wrong.');
    storeAssert(!in_array($a2, array_column(array_filter($plans->notices([$id2])['appointments'], static function (array $n): bool { return $n['pending']; }), 'id'), true), 'Acknowledged notice still pending.');
    $plans->acknowledge($a2, [$id1], ['id' => 4343, 'name' => 'Other OP']);
    storeAssert($plans->plan($planId, null)['appointments'][0]['planChanged'] === false, 'Plan-changed not cleared after all acknowledged.');
    storeExpect(VehicleInspectionNotFound::class, static function () use ($plans, $a2): void { $plans->acknowledge($a2, [999999999], ['id' => 1, 'name' => 'x']); }, 'acknowledge outside scope');
    storeAssert($plans->notices([]) === ['pendingCount' => 0, 'appointments' => []], 'Empty scope sees notices.');
    $db->prepare("UPDATE vi_rounds SET status = 'closed' WHERE id = ?")->execute([$roundId]);
    // agenda: closed-round appointments only when asked (users who see every factory), flagged roundOpen false
    $writerAgenda = array_values(array_filter($plans->notices(null, false)['appointments'], static function (array $n) use ($a2): bool { return $n['id'] === $a2; }));
    storeAssert(count($writerAgenda) === 1 && $writerAgenda[0]['roundOpen'] === false, 'Closed-round appointment missing from the writer agenda.');
    storeAssert(!in_array($a2, array_column($plans->notices(null)['appointments'], 'id'), true), 'Closed-round appointment in the OP notices.');
    $assertions += 2;
    $assertions += 7;

    // search: findings carry failed items and the latest correction; date range and firstOnly filter
    $found = $store->searchInspections(['roundId' => $roundId, 'dateFrom' => null, 'dateTo' => null, 'customerCode' => null,
        'status' => null, 'firstOnly' => true, 'findings' => true], null);
    storeAssert(count($found) === 1 && $found[0]['vehicleCode'] !== null && $found[0]['failedItems'][0]['itemNo'] === 3 && array_key_exists('vehicleCode', $found[0]) && array_key_exists('latestCorrection', $found[0]), 'Search shape wrong.');
    $withCorrection = array_values(array_filter($found, static function (array $e) use ($first): bool { return $e['id'] === $first; }))[0];
    storeAssert($withCorrection['latestCorrection'] !== null && $withCorrection['latestCorrection']['id'] === $correction && $withCorrection['correctionCount'] === 1, 'Latest correction wrong.');
    storeAssert($store->searchInspections(['roundId' => null, 'dateFrom' => '2098-01-01', 'dateTo' => '2098-12-31', 'customerCode' => null,
        'status' => null, 'firstOnly' => false, 'findings' => false], null) === [], 'Date filter leaks.');
    $byFactory = $store->searchInspections(['roundId' => null, 'dateFrom' => null, 'dateTo' => null, 'customerCode' => $found[0]['customerCode'],
        'status' => null, 'firstOnly' => true, 'findings' => false], null);
    storeAssert($found[0]['customerCode'] === null || in_array($found[0]['id'], array_column($byFactory, 'id'), true), 'Factory-only search misses the entry.');
    $assertions += 3;

    // deleting a correction leaves the first inspection; deleting the first removes everything
    $store->deleteInspection($correction);
    storeAssert(count($store->listInspections($roundId, null)) === 1, 'Deleting a correction removed more.');
    // correction agenda: the first inspection is the latest entry again and still pending, so it is due
    $due = array_values(array_filter($store->correctionAgenda(null), static function (array $c) use ($first): bool { return $c['id'] === $first; }));
    storeAssert(count($due) === 1 && $due[0]['date'] === '2099-12-09' && $due[0]['issueCount'] === 2, 'Correction agenda entry wrong (1 failed item + 1 Addition).');
    storeAssert($store->correctionAgenda(['~none']) === [] && $store->correctionAgenda([]) === [], 'Correction agenda ignores the factory scope.');
    $assertions += 2;
    $second = $store->createInspection(storeInput($roundId, $v1, $first, [3 => 'Still out']), $actor)['id'];
    $store->addImage($second, 3, null, str_repeat('d', 32) . '.jpg', 100);
    storeAssert($store->deleteInspection($first) === [str_repeat('d', 32) . '.jpg'], 'Delete did not return the correction image.');
    storeAssert($store->listInspections($roundId, null) === [], 'Delete did not remove corrections.');
    storeAssert((int) $db->query("SELECT COUNT(*) FROM vi_inspection_items WHERE inspection_id IN ({$first}, {$second})")->fetchColumn() === 0, 'Items left behind.');
    $assertions += 4;
    // round status toggle and whole-round delete: a new round starts closed; delete takes plans, entries, corrections, images
    $fresh = $plans->createPlan(['roundNo' => 2, 'open' => false] + $planInput, $actor);
    $freshRound = static function () use ($store, $fresh): array {
        return array_values(array_filter($store->listRounds(null), static function (array $r) use ($fresh): bool { return $r['id'] === $fresh['roundId']; }))[0];
    };
    storeAssert($freshRound()['status'] === 'closed', 'New round did not start closed.');
    $store->openRound($fresh['roundId']);
    storeAssert($freshRound()['status'] === 'open', 'Round did not reopen.');
    $plans->createPlan(['roundNo' => 2, 'vehicleGroup' => 'company'] + $planInput, $actor);
    $delFirst = $store->createInspection(storeInput($fresh['roundId'], $v1, null, [3 => 'Broken']), $actor)['id'];
    $delCorrection = $store->createInspection(storeInput($fresh['roundId'], $v1, $delFirst, [3 => 'Still']), $actor)['id'];
    $store->addImage($delCorrection, 3, null, str_repeat('e', 32) . '.jpg', 100);
    storeAssert($store->roundDeletePreview($fresh['roundId']) === ['plans' => 2, 'inspections' => 2, 'images' => 1], 'Delete preview counts wrong.');
    storeAssert($store->deleteRound($fresh['roundId']) === [str_repeat('e', 32) . '.jpg'], 'Round delete did not return the image file.');
    $left = $db->prepare('SELECT (SELECT COUNT(*) FROM vi_rounds WHERE id = ?) + (SELECT COUNT(*) FROM vi_plans WHERE round_id = ?) + (SELECT COUNT(*) FROM vi_inspections WHERE round_id = ?)');
    $left->execute([$fresh['roundId'], $fresh['roundId'], $fresh['roundId']]);
    storeAssert((int) $left->fetchColumn() === 0, 'Round delete left rows behind.');
    storeExpect(VehicleInspectionNotFound::class, static function () use ($store, $fresh): void { $store->deleteRound($fresh['roundId']); }, 'deleting a round twice');
    $assertions += 7;
    // registrations: pending is editable; accepted waits for AdminHR; decided ones are locked
    $registrations = new VehicleInspectionRegistrationStore($db);
    $regItems = array_map(static function (int $no): array { return ['itemNo' => $no, 'result' => $no === 5 ? 'FAIL' : 'PASS', 'problemType' => 'Test', 'description' => 'Synthetic']; }, range(1, 32));
    $regInput = VehicleInspectionInput::registration(['registrationPlate' => 'SYN-2099', 'driverName' => 'Synthetic Driver', 'drivingLicenseType' => 'ท.2', 'formType' => 'VAN',
        'mileage' => 100, 'customerCode' => 'SYN', 'customerName' => 'Synthetic Factory',
        'inspectionDate' => '2099-12-02', 'items' => $regItems], true);
    $regId = $registrations->create($regInput, $actor);
    $registrations->update(['id' => $regId, 'driverName' => 'Synthetic Driver 2'] + $regInput, $actor);
    $reg = $registrations->get($regId);
    storeAssert($reg['driverName'] === 'Synthetic Driver 2' && $reg['result'] === 'PENDING_CORRECTION' && $reg['items'][4]['result'] === 'FAIL'
        && $reg['decision'] === 'pending' && $reg['updatedBy'] === 'Synthetic Tester', 'Registration create/update wrong.');
    storeExpect(VehicleInspectionConflict::class, static function () use ($registrations, $regId, $actor): void { $registrations->receive($regId, $actor); }, 'receive before accept');
    // accepted with a failed item: allowed since 2026-12-24
    $registrations->decide($regId, 'accepted', $actor);
    storeAssert(in_array($regId, array_column($registrations->list(true), 'id'), true), 'Accepted registration not waiting for HR.');
    storeExpect(VehicleInspectionConflict::class, static function () use ($registrations, $regId, $actor): void { $registrations->decide($regId, 'rejected', $actor); }, 'decide twice');
    storeExpect(VehicleInspectionConflict::class, static function () use ($registrations, $regId): void { $registrations->delete($regId); }, 'delete decided');
    $registrations->receive($regId, ['id' => 1, 'name' => 'Synthetic HR']);
    storeAssert(!in_array($regId, array_column($registrations->list(true), 'id'), true) && $registrations->get($regId)['hrReceivedBy'] === 'Synthetic HR', 'HR receive wrong.');
    $pendingId = $registrations->create($regInput, $actor);
    $registrations->delete($pendingId);
    storeExpect(VehicleInspectionNotFound::class, static function () use ($registrations, $pendingId): void { $registrations->get($pendingId); }, 'deleted registration');
    $assertions += 7;
} finally {
    $db->exec("DELETE FROM vi_registrations WHERE registration_plate = 'SYN-2099'");
    $cleanup();
}
storeAssert((int) $db->query('SELECT COUNT(*) FROM vi_rounds WHERE year = 2099')->fetchColumn() === 0, 'Cleanup failed.');
echo "VehicleInspectionStoreLocalIntegration: " . ($assertions + 1) . " assertions passed\n";
