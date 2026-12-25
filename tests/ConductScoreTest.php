<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/ConductScore.php';
require_once __DIR__ . '/../objects/ConductDirectory.php';

function conductAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function conductExpectInvalid(callable $call): void
{
    try {
        $call();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException('Expected InvalidArgumentException was not thrown.');
}

$assertions = 0;
$today = '2026-12-18';
$valid = [
    'employeeCode' => ' kpn030 ',
    'kind' => 'deduct',
    'score' => 5,
    'reason' => "  ลูกค้าร้องเรียน\tขับเร็ว  ",
    'date' => '2026-12-18',
    'requestId' => str_repeat('ab', 16),
];

// employee code
conductAssert(ConductScore::employeeCode('sub948') === 'SUB948', 'Code is not upper-cased.');
foreach ([null, '', 'A', 'KPN 030', 'KPN;030', str_repeat('A', 21), ['KPN030'], 30] as $bad) {
    conductExpectInvalid(static function () use ($bad): void {
        ConductScore::employeeCode($bad);
    });
    $assertions++;
}

// record request: cleaned, ref from the request id
$request = ConductScore::recordRequest($valid, $today);
conductAssert($request === [
    'employeeCode' => 'KPN030',
    'kind' => 'deduct',
    'score' => 5,
    'reason' => 'ลูกค้าร้องเรียน ขับเร็ว',
    'date' => '2026-12-18',
    'ref' => 'erp-' . str_repeat('ab', 16),
], 'Valid record request was not normalized.');
conductAssert(ConductScore::recordRequest(['kind' => 'add', 'score' => 100] + $valid, $today)['kind'] === 'add', 'Add was refused.');
$assertions += 2;
$badBodies = [
    null,
    'x',
    ['by' => 'someone else'] + $valid,
    ['kind' => 'remove'] + $valid,
    ['kind' => null] + $valid,
    ['score' => 0] + $valid,
    ['score' => 101] + $valid,
    ['score' => '5'] + $valid,
    ['score' => 1.5] + $valid,
    ['points' => 5] + $valid, // the old page's points (full 50) are never taken as a score
    ['reason' => '   '] + $valid,
    ['reason' => null] + $valid,
    ['reason' => str_repeat('ก', 256)] + $valid,
    ['reason' => "\xff"] + $valid,
    ['date' => '2026-12-19'] + $valid,
    ['date' => '2026-02-30'] + $valid,
    ['date' => '18/12/2026'] + $valid,
    ['requestId' => 'short'] + $valid,
    ['requestId' => str_repeat('AB', 16)] + $valid,
    ['employeeCode' => 'KPN 030'] + $valid,
];
foreach ($badBodies as $bad) {
    conductExpectInvalid(static function () use ($bad, $today): void {
        ConductScore::recordRequest($bad, $today);
    });
    $assertions++;
}
$missing = $valid;
unset($missing['requestId']);
conductExpectInvalid(static function () use ($missing, $today): void {
    ConductScore::recordRequest($missing, $today);
});
$assertions++;

// cancel request
conductAssert(ConductScore::cancelRequest(['employeeCode' => 'kpn030', 'ref' => 'erp-abc']) === ['employeeCode' => 'KPN030', 'ref' => 'erp-abc'], 'Cancel request rejected.');
foreach ([null, ['ref' => 'erp-abc'], ['employeeCode' => 'KPN030'], ['employeeCode' => 'KPN030', 'ref' => 'a/b'], ['employeeCode' => 'KPN030', 'ref' => 'x', 'extra' => 1]] as $bad) {
    conductExpectInvalid(static function () use ($bad): void {
        ConductScore::cancelRequest($bad);
    });
    $assertions++;
}

// driver rows: a person with no entry has the full score; lowest first
$rows = ConductScore::driverRows(
    [['employeeCode' => 'KPN001', 'name' => 'A'], ['employeeCode' => 'KPN002', 'name' => 'B'], ['employeeCode' => 'KPN003', 'name' => 'C']],
    [
        ['employeeCode' => 'KPN002', 'score' => 88, 'points' => 44, 'deducted' => 2, 'added' => 1, 'lastDate' => '2026-12-17'],
        ['employeeCode' => 'kpn003', 'score' => 999, 'deducted' => -1],
        'junk',
    ]
);
conductAssert(array_column($rows, 'employeeCode') === ['KPN002', 'KPN001', 'KPN003'], 'Drivers are not sorted by score.');
conductAssert($rows[0] === ['employeeCode' => 'KPN002', 'name' => 'B', 'score' => 88, 'deducted' => 2, 'added' => 1, 'lastDate' => '2026-12-17'], 'Scored driver row is wrong.');
conductAssert($rows[1]['score'] === 100 && $rows[1]['deducted'] === 0 && $rows[1]['lastDate'] === null, 'Unscored driver is not full.');
conductAssert($rows[2]['score'] === 100 && $rows[2]['deducted'] === 0, 'Out-of-range values were not dropped.');
$assertions += 4;

// history: newest first, bad entries dropped
$history = ConductScore::history([
    'score' => 97,
    'points' => 48,
    'entries' => [
        ['ref' => 'erp-1', 'kind' => 'deduct', 'points' => 1, 'reason' => 'มาสาย', 'date' => '2026-12-10', 'givenBy' => 'OP A', 'createdAt' => '2026-12-10T01:00:00Z', 'scoreChange' => -2],
        ['ref' => 'erp-2', 'kind' => 'add', 'points' => 1, 'scoreChange' => 1, 'reason' => 'ลูกค้าชม', 'date' => '2026-12-12', 'givenBy' => 'OP B', 'createdAt' => '2026-12-12T01:00:00Z'],
        ['ref' => 'erp-3', 'scoreChange' => '2'],
        null,
    ],
]);
conductAssert($history['score'] === 97 && array_column($history['entries'], 'ref') === ['erp-2', 'erp-1'], 'History is not newest first.');
conductAssert(array_column($history['entries'], 'score') === [1, 2] && !array_key_exists('scoreChange', $history['entries'][1]) && $history['entries'][1]['givenBy'] === 'OP A', 'History fields are wrong.');
conductAssert(ConductScore::history(null) === ['score' => 100, 'entries' => []], 'Empty history is wrong.');
$assertions += 3;

// cases
$cases = ConductScore::cases(['cases' => [
    ['key' => 'late', 'label' => 'มาสาย', 'kind' => 'deduct', 'minScore' => 2, 'maxScore' => 2, 'minPoints' => 1, 'maxPoints' => 1],
    ['key' => 'alcohol', 'label' => 'เป่าไม่ผ่าน', 'kind' => 'deduct', 'minScore' => 26, 'maxScore' => 34, 'minPoints' => 13, 'maxPoints' => 17],
    ['key' => 'bad', 'label' => 'x', 'minScore' => 5, 'maxScore' => 2],
    ['key' => 'huge', 'label' => 'x', 'minScore' => 1, 'maxScore' => 101],
]]);
conductAssert(array_column($cases, 'key') === ['late', 'alcohol'] && $cases[1]['min'] === 26 && $cases[1]['max'] === 34, 'Cases are wrong.');
$assertions++;

// results
conductAssert(ConductScore::recordResult(['status' => 201, 'data' => ['duplicate' => false, 'score' => 95, 'points' => 47, 'entry' => ['ref' => 'erp-1', 'scoreChange' => -5, 'date' => '2026-12-18']]])[2]['score'] === 95, 'Record result is wrong.');
conductAssert(ConductScore::recordResult(['status' => 200, 'data' => ['duplicate' => true, 'score' => 95]])[2]['duplicate'] === true, 'Duplicate is lost.');
conductAssert(ConductScore::recordResult(['status' => 422, 'data' => ['message' => 'The date field must be…']]) === [422, 'INVALID_REQUEST', null], 'Validation error is wrong.');
conductAssert(ConductScore::cancelResult(['status' => 200, 'data' => ['score' => 100, 'points' => 50]]) === [200, 'CONDUCT_CANCELLED', ['score' => 100]], 'Cancel result is wrong.');
conductAssert(ConductScore::cancelResult(['status' => 404, 'data' => ['message' => 'not_found']]) === [404, 'CONDUCT_ENTRY_NOT_FOUND', null], 'Cancel 404 is wrong.');
$assertions += 5;

// directory: working drivers under their factory's short name; unknown customer = no factory
$directory = ConductDirectory::fromRows([
    ['EMPLOYEE_CODE' => 'kpn030', 'TITLE_NAME' => 'นาย', 'FNAME' => 'สมชาย ', 'LNAME' => ' ใจดี', 'M_CUSTOMER' => 'CL077'],
    ['EMPLOYEE_CODE' => 'SUB948', 'TITLE_NAME' => '', 'FNAME' => 'สมศรี', 'LNAME' => '', 'M_CUSTOMER' => 'CL001'],
    ['EMPLOYEE_CODE' => 'SUB100', 'TITLE_NAME' => 'นาง', 'FNAME' => 'ก', 'LNAME' => 'ข', 'M_CUSTOMER' => 'CL999'],
    ['EMPLOYEE_CODE' => 'KPN030', 'TITLE_NAME' => 'นาย', 'FNAME' => 'ซ้ำ', 'LNAME' => '', 'M_CUSTOMER' => 'CL001'],
    ['EMPLOYEE_CODE' => 'BAD CODE', 'FNAME' => 'x', 'M_CUSTOMER' => 'CL077'],
], ['CL077' => 'Solstice', 'CL001' => 'AFT', 'CL999' => null]);
conductAssert($directory->factories(null) === [['company' => 'AFT', 'drivers' => 1], ['company' => 'SOLSTICE', 'drivers' => 1]], 'Factory list is wrong.');
conductAssert($directory->factories(['SOLSTICE']) === [['company' => 'SOLSTICE', 'drivers' => 1]], 'Factory scope is not applied.');
conductAssert($directory->factories([]) === [], 'An Operation user with no factory sees factories.');
conductAssert($directory->driversOf('solstice') === [['employeeCode' => 'KPN030', 'name' => 'นายสมชาย ใจดี']], 'Drivers of a factory are wrong.');
$noFactory = $directory->find('sub100');
conductAssert($noFactory !== null && $noFactory['company'] === null, 'A driver with an unknown customer was lost.');
conductAssert(ConductDirectory::driverAllowed($noFactory, null) && !ConductDirectory::driverAllowed($noFactory, ['SOLSTICE']), 'A driver with no factory is open to a restricted user.');
$aft = $directory->find('SUB948');
conductAssert($aft !== null && !ConductDirectory::driverAllowed($aft, ['SOLSTICE']) && ConductDirectory::driverAllowed($aft, ['AFT']), 'Driver scope is wrong.');
conductAssert($directory->find('NOPE') === null && $directory->find('BAD CODE') === null, 'Unknown code found.');
$assertions += 8;

echo "ConductScore tests passed ({$assertions} assertions).\n";
