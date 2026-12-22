<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DailyCheckReport.php';
require_once __DIR__ . '/../objects/KpnDriverClient.php';

function dcAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// Who may open the report (owner 2026-12-22: Maintenance viewers, not OP), against the real policy.
$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
dcAssert(DailyCheckReport::allowed($policy, 'Maintenance'), 'Maintenance must see the daily check report.');
dcAssert(DailyCheckReport::allowed($policy, 'AdminIT'), 'AdminIT must see the daily check report.');
dcAssert(!DailyCheckReport::allowed($policy, 'Operation'), 'Operation must not see the daily check report.');
dcAssert(!DailyCheckReport::allowed($policy, 'Account'), 'A role without vehicle_inspection.read must not see it.');
dcAssert(!DailyCheckReport::allowed($policy, 'NoSuchRole'), 'An unknown role must not see it.');

dcAssert(DailyCheckReport::id('1234') === 1234, 'A numeric id must be accepted.');
foreach ([null, '', '0', '-1', '12a', '1/2', '12345678901', 12] as $bad) {
    try {
        DailyCheckReport::id($bad);
        throw new LogicException('Accepted id ' . var_export($bad, true));
    } catch (InvalidArgumentException $expected) {
    }
}

$sample = [
    'id' => 1234,
    'busNo' => 'S01',
    'plate' => '1นฆ5157',
    'date' => '2026-12-01',
    'submittedAt' => '2026-11-30T23:40:00Z',
    'submittedAtThai' => '06:40',
    'driver' => ['name' => 'สมมติ ทดสอบ', 'employeeCode' => 'KPN006', 'phone' => '0800000000'],
    'formVersion' => 'Daily check 35 (2026-12-08)',
    'odometer' => 152340,
    'vehicleType' => 'bus',
    'licenseType' => 'ท.2',
    'passed' => false,
    'itemCount' => 35,
    'failedItems' => [['no' => 3, 'name' => 'ระบบเบรก', 'note' => 'เบรกมีเสียงดัง'], 'junk'],
    'addition' => '  ',
    'secret' => 'x',
    'items' => [['no' => 1, 'name' => 'ระดับของเหลวต่างๆ', 'passed' => true, 'note' => null]],
];
$rows = DailyCheckReport::rows([$sample, 'junk']);
dcAssert(count($rows) === 1, 'Non-object rows must be skipped.');
$row = $rows[0];
dcAssert($row['id'] === 1234 && $row['plate'] === '1นฆ5157' && $row['submittedAtThai'] === '06:40', 'Fields must pass through.');
dcAssert($row['driver'] === ['name' => 'สมมติ ทดสอบ', 'employeeCode' => 'KPN006'], 'Only the driver name and code may pass.');
dcAssert(!isset($row['secret']) && !isset($row['items']), 'Unknown fields and the item list must not pass in the list.');
dcAssert($row['passed'] === false && $row['addition'] === null, 'Blank text must become null.');
dcAssert($row['failedItems'] === [['no' => 3, 'name' => 'ระบบเบรก', 'note' => 'เบรกมีเสียงดัง']], 'Failed items must be kept, junk dropped.');
$detail = DailyCheckReport::row($sample, true);
dcAssert($detail['items'] === [['no' => 1, 'name' => 'ระดับของเหลวต่างๆ', 'note' => null, 'passed' => true]], 'The detail must list every item.');
dcAssert(DailyCheckReport::row(['passed' => 'true'], false)['passed'] === false, 'Only a real true counts as passed.');
try {
    DailyCheckReport::rows(null);
    throw new LogicException('A missing list must be refused.');
} catch (UnexpectedValueException $expected) {
}

// The client must reach /inspections/{id}.
$seen = null;
$client = new KpnDriverClient('https://example.test/kpndriver/api/partner/v1', str_repeat('t', 40), 5, static function (string $url) use (&$seen): array {
    $seen = $url;
    return ['status' => 404, 'body' => '{"error":"not_found"}'];
});
dcAssert($client->request('GET', '/inspections/1234')['status'] === 404, 'A 404 must come back as an answer.');
dcAssert($seen === 'https://example.test/kpndriver/api/partner/v1/inspections/1234', 'The id must be in the path.');

echo "DailyCheckReportTest passed\n";
