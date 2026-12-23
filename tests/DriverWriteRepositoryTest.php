<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/DriverWriteRepository.php';
require_once __DIR__ . '/../objects/DocumentReplaceRepository.php';

function assertDriverWrite(bool $passed): void
{
    if (!$passed) throw new RuntimeException('Synthetic driver write assertion failed.');
}

assertDriverWrite(DriverWriteRepository::nextEmployeeCode(['SUB625', 'SUB626']) === 'SUB627');
assertDriverWrite(DriverWriteRepository::nextEmployeeCode(['000999']) === '001000');
// KPN: restored old-series codes (393, 394) do not move the counter; gaps inside the run (079) stay unused.
$kpn = array_map(static function ($n) { return sprintf('KPN%03d', $n); }, array_merge(range(1, 78), range(80, 128), [393, 394]));
assertDriverWrite(DriverWriteRepository::nextEmployeeCode($kpn, true) === 'KPN129');
assertDriverWrite(DriverWriteRepository::nextEmployeeCode($kpn) === 'KPN395');
assertDriverWrite(DriverWriteRepository::nextEmployeeCode(['KPN127', 'KPN128', 'KPN129', 'KPN135'], true) === 'KPN136');
assertDriverWrite(DriverWriteRepository::nextEmployeeCode(['KPN128', 'KPN129', 'KPN130', 'KPN131'], true) === 'KPN132');
foreach ([[], ['SUB999'], ['ABC12', 'DEF14'], ['XX']] as $invalid) {
    try {
        DriverWriteRepository::nextEmployeeCode($invalid);
        throw new RuntimeException('Invalid series accepted.');
    } catch (DomainException $expected) {}
}
// Reason: optional (blank or missing = NULL), trimmed, at most 100 characters (Thai counts per character), no control characters.
assertDriverWrite(DriverWriteRepository::validateReason('  ขาดงานเกิน 3 วัน  ') === 'ขาดงานเกิน 3 วัน');
assertDriverWrite(DriverWriteRepository::validateReason(str_repeat('ก', 100)) === str_repeat('ก', 100));
assertDriverWrite(DriverWriteRepository::validateReason(null) === null);
assertDriverWrite(DriverWriteRepository::validateReason('   ') === null);
foreach ([str_repeat('ก', 101), "line\nbreak", 5] as $invalidReason) {
    try {
        DriverWriteRepository::validateReason($invalidReason);
        throw new RuntimeException('Invalid reason accepted.');
    } catch (InvalidArgumentException $expected) {}
}
// Scope: driver positions belong to the driver registry, every other position to the employee registry.
assertDriverWrite(DriverWriteRepository::inScope('driver', ' Driver Subcontract '));
assertDriverWrite(!DriverWriteRepository::inScope('driver', 'Accountant'));
assertDriverWrite(DriverWriteRepository::inScope('employee', 'Accountant'));
assertDriverWrite(DriverWriteRepository::inScope('employee', null));
assertDriverWrite(!DriverWriteRepository::inScope('employee', 'Driver'));
try {
    DriverWriteRepository::validate(['POSIT' => 'Driver'], false, 'employee');
    throw new RuntimeException('Employee scope accepted a driver position.');
} catch (InvalidArgumentException $expected) {}
assertDriverWrite(DriverWriteRepository::validate(['POSIT' => 'Accountant'], false, 'employee') === ['POSIT' => 'Accountant']);
try {
    new DriverWriteRepository(new PDO('sqlite::memory:'), 'vehicle');
    throw new RuntimeException('Unknown scope accepted.');
} catch (InvalidArgumentException $expected) {
} catch (PDOException $noSqlite) {}
// RFID: optional, letters/digits only, null clears it.
assertDriverWrite(DriverWriteRepository::validate(['RFID' => ' 0012345678 '], false) === ['RFID' => '0012345678']);
assertDriverWrite(DriverWriteRepository::validate(['RFID' => null], false) === ['RFID' => null]);
foreach (['12-34', str_repeat('1', 11)] as $badRfid) {
    try {
        DriverWriteRepository::validate(['RFID' => $badRfid], false);
        throw new RuntimeException('Invalid RFID accepted.');
    } catch (InvalidArgumentException $expected) {}
}
// Create: company employees are always KPN, drivers always Operation with type KPN or SUB.
$createFields = [
    'EMPLOYEE_TYPE'=>'SUB', 'TITLE_NAME'=>'T', 'FNAME'=>'Test', 'LNAME'=>'Fixture', 'DEPT'=>'Test',
    'POSIT'=>'Accountant', 'BDATE'=>'2000-01-01', 'REGISTOR'=>'2026-01-01', 'IDENNO'=>'0000000000000',
    'TEL'=>'000', 'ADDRESS'=>'Test', 'DISTRICTS'=>'Test', 'AMPHURES'=>'Test', 'PROVINCES'=>'Test', 'ZIPCODE'=>'00000'
];
$employee = DriverWriteRepository::validate($createFields, true, 'employee');
assertDriverWrite($employee['EMPLOYEE_TYPE'] === 'KPN' && $employee['DEPT'] === 'Test');
$driver = DriverWriteRepository::validate(['POSIT' => 'Driver'] + $createFields, true, 'driver');
assertDriverWrite($driver['EMPLOYEE_TYPE'] === 'SUB' && $driver['DEPT'] === 'Operation');
try {
    DriverWriteRepository::validate(['POSIT' => 'Driver', 'EMPLOYEE_TYPE' => 'ABC'] + $createFields, true, 'driver');
    throw new RuntimeException('Driver employee type outside KPN/SUB accepted.');
} catch (InvalidArgumentException $expected) {}
assertDriverWrite(DriverWriteRepository::validate(['DEPT' => 'Sales'], false, 'employee') === ['DEPT' => 'Sales']);
try {
    DriverWriteRepository::validate(['M_CUSTOMER' => 'CL001'], false, 'employee');
    throw new RuntimeException('Employee scope accepted a customer.');
} catch (InvalidArgumentException $expected) {}
assertDriverWrite(DriverWriteRepository::validate(['M_CUSTOMER' => null], false, 'employee') === ['M_CUSTOMER' => null]);
assertDriverWrite(DriverWriteRepository::validate(['M_CUSTOMER' => 'CL001'], false) === ['M_CUSTOMER' => 'CL001']);
// Only POSIT, EMPLOYEE_TYPE, FNAME, LNAME and IDENNO are mandatory on create; BDATE and REGISTOR may be null.
$minimal = ['EMPLOYEE_TYPE'=>'SUB', 'FNAME'=>'Test', 'LNAME'=>'Fixture', 'POSIT'=>'Accountant',
    'BDATE'=>'2000-01-01', 'REGISTOR'=>'2026-01-01', 'IDENNO'=>'0000000000000'];
$blankFilled = DriverWriteRepository::validate($minimal, true, 'employee');
foreach (['TITLE_NAME', 'DEPT', 'TEL', 'ADDRESS', 'DISTRICTS', 'AMPHURES', 'PROVINCES', 'ZIPCODE'] as $blankable) {
    assertDriverWrite($blankFilled[$blankable] === '');
}
foreach (['POSIT', 'FNAME', 'LNAME', 'IDENNO'] as $mandatory) {
    $missing = $minimal;
    unset($missing[$mandatory]);
    try {
        DriverWriteRepository::validate($missing, true, 'employee');
        throw new RuntimeException('Missing mandatory field accepted: ' . $mandatory);
    } catch (InvalidArgumentException $expected) {}
}
assertDriverWrite(DriverWriteRepository::validate(['TEL' => null, 'ADDRESS' => '  '], false) === ['TEL' => '', 'ADDRESS' => '']);
try {
    DriverWriteRepository::validate(['FNAME' => ''], false);
    throw new RuntimeException('Blank first name accepted on update.');
} catch (InvalidArgumentException $expected) {}
// Dates must use the C.E. year: a B.E. year (2569) or an implausible one is refused.
assertDriverWrite(DriverWriteRepository::validate(['BDATE' => '1990-05-01'], false) === ['BDATE' => '1990-05-01']);
foreach (['2569-05-01', '0990-05-01', '2101-01-01'] as $notGregorian) {
    try {
        DriverWriteRepository::validate(['BDATE' => $notGregorian], false);
        throw new RuntimeException('Non C.E. year accepted: ' . $notGregorian);
    } catch (InvalidArgumentException $expected) {
        assertDriverWrite(strpos($expected->getMessage(), 'C.E.') !== false);
    }
}
$port = getenv('NEWERP_SYNTHETIC_MARIADB_PORT');
if (!$port) {
    echo "Driver allocator, reason and scope checks passed. Set NEWERP_SYNTHETIC_MARIADB_PORT for transaction fixtures.\n";
    exit;
}
if (!ctype_digit($port) || (int) $port < 10000 || (int) $port > 65535) throw new RuntimeException('Invalid fixture port.');
$db = new PDO("mysql:host=127.0.0.1;port={$port};dbname=newerp_synthetic_test;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false
]);
$db->exec("CREATE TEMPORARY TABLE employee_mt (
    ID INT AUTO_INCREMENT PRIMARY KEY, CODE VARCHAR(100), EMPLOYEE_TYPE VARCHAR(5), EMPLOYEE_CODE VARCHAR(6),
    TITLE_NAME VARCHAR(6), FNAME VARCHAR(50), LNAME VARCHAR(50), DEPT VARCHAR(50), POSIT VARCHAR(50),
    BDATE DATE, REGISTOR DATE, RESIGN DATE, IDENNO VARCHAR(13), TEL VARCHAR(11), ADDRESS VARCHAR(100),
    DISTRICTS VARCHAR(20), AMPHURES VARCHAR(20), PROVINCES VARCHAR(20), ZIPCODE VARCHAR(20),
    BANK_NAME VARCHAR(50), UDATE DATETIME, CDATE DATETIME, EMAIL VARCHAR(200), VACCINE_COVID19 CHAR(1) DEFAULT 'N'
) ENGINE=InnoDB");
$db->exec('CREATE TEMPORARY TABLE employee_mt_resign LIKE employee_mt');
$repository = new DriverWriteRepository($db);
$db->exec("INSERT INTO employee_mt_resign (ID, EMPLOYEE_TYPE, EMPLOYEE_CODE) VALUES (10, 'SUB', 'SUB626')");
$fields = [
    'EMPLOYEE_TYPE'=>'SUB', 'TITLE_NAME'=>'T', 'FNAME'=>'Test', 'LNAME'=>'Fixture', 'DEPT'=>'Test',
    'POSIT'=>'Driver', 'BDATE'=>'2000-01-01', 'REGISTOR'=>'2026-01-01', 'IDENNO'=>'0000000000000',
    'TEL'=>'000', 'ADDRESS'=>'Test', 'DISTRICTS'=>'Test', 'AMPHURES'=>'Test', 'PROVINCES'=>'Test', 'ZIPCODE'=>'00000'
];
$code = $repository->save('create', null, $fields);
assertDriverWrite((bool) preg_match('/^[a-f0-9]{32}$/D', $code));
assertDriverWrite($db->query('SELECT EMPLOYEE_CODE FROM employee_mt')->fetchColumn() === 'SUB627');
$repository->save('update', $code, ['FNAME'=>'Updated']);
$db->exec("INSERT INTO employee_mt (CODE, TITLE_NAME, DEPT, POSIT, BANK_NAME) VALUES ('opt1', 'Ms', ' Sales ', 'Accountant', ''), ('opt2', 'Mr', 'Sales', 'Clerk', 'Bank B')");
$driverOptions = $repository->options();
assertDriverWrite($driverOptions['DEPT'] === ['Operation'] && $driverOptions['POSIT'] === ['Driver']);
$employeeOptions = (new DriverWriteRepository($db, 'employee'))->options();
assertDriverWrite($employeeOptions === ['DEPT' => ['Sales'], 'POSIT' => ['Accountant', 'Clerk'], 'TITLE_NAME' => ['Mr', 'Ms'], 'BANK_NAME' => ['Bank B']]);
$db->exec("DELETE FROM employee_mt WHERE CODE IN ('opt1', 'opt2')");
$db->exec("UPDATE employee_mt SET EMAIL='fixture@example.invalid'");
$db->exec("INSERT INTO employee_mt_resign (ID) SELECT ID FROM employee_mt");
try {
    $repository->save('resign', $code, [], [], 'Synthetic reason');
    throw new RuntimeException('Archive without DDATE/REASON accepted.');
} catch (DomainException $expected) {}
$db->exec('ALTER TABLE employee_mt_resign ADD COLUMN DDATE DATETIME NULL, ADD COLUMN REASON VARCHAR(100) NULL');
try {
    $repository->save('resign', $code, [], [], 'Synthetic reason');
    throw new RuntimeException('Archive collision accepted.');
} catch (PDOException $expected) {}
try {
    (new DriverWriteRepository($db, 'employee'))->save('resign', $code, [], [], 'Synthetic reason');
    throw new RuntimeException('Employee scope archived a driver.');
} catch (OutOfBoundsException $expected) {}
assertDriverWrite((int) $db->query('SELECT COUNT(*) FROM employee_mt')->fetchColumn() === 1);
$db->exec('DELETE FROM employee_mt_resign WHERE EMPLOYEE_TYPE IS NULL');
$repository->save('resign', $code, [], [], '  Synthetic reason  ');
assertDriverWrite((int) $db->query('SELECT COUNT(*) FROM employee_mt')->fetchColumn() === 0);
assertDriverWrite((int) $db->query("SELECT COUNT(*) FROM employee_mt_resign WHERE RESIGN IS NOT NULL AND DDATE IS NOT NULL AND REASON='Synthetic reason' AND FNAME='Updated' AND EMAIL='fixture@example.invalid'")->fetchColumn() === 1);
try {
    $repository->save('resign', $code, [], [], 'Synthetic reason');
    throw new RuntimeException('Repeat archive succeeded.');
} catch (OutOfBoundsException $expected) {}
// Document replacement: new reference committed, a file still used by another row is reported as shared.
$db->exec('ALTER TABLE employee_mt ADD COLUMN IDCARD_NAME VARCHAR(255) NULL');
$db->exec('ALTER TABLE employee_mt_resign ADD COLUMN IDCARD_NAME VARCHAR(255) NULL');
$docCode = $repository->save('create', null, $fields);
$documents = new DocumentReplaceRepository($db, 'driver');
$first = $documents->replace($docCode, 'IDCARD_NAME', 'MTcwMDAwMDAwMV9pZGNhcmQucGRm', '2026-12-19 10:00:00');
assertDriverWrite($first === ['previous' => null, 'stillUsed' => false]);
$db->exec("UPDATE employee_mt_resign SET IDCARD_NAME='MTcwMDAwMDAwMV9pZGNhcmQucGRm'");
$second = $documents->replace($docCode, 'IDCARD_NAME', 'MTcwMDAwMDAwMl9pZGNhcmQucGRm', '2026-12-19 10:01:00');
assertDriverWrite($second === ['previous' => 'MTcwMDAwMDAwMV9pZGNhcmQucGRm', 'stillUsed' => true]);
assertDriverWrite($db->query('SELECT IDCARD_NAME FROM employee_mt')->fetchColumn() === 'MTcwMDAwMDAwMl9pZGNhcmQucGRm');
try {
    (new DocumentReplaceRepository($db, 'employee'))->replace($docCode, 'IDCARD_NAME', 'x', '2026-12-19 10:02:00');
    throw new RuntimeException('Employee scope replaced a driver document.');
} catch (OutOfBoundsException $expected) {}
try {
    $documents->replace($docCode, 'IDCARD_NAME; DROP', 'x', '2026-12-19 10:02:00');
    throw new RuntimeException('Unsafe column accepted.');
} catch (InvalidArgumentException $expected) {}
$db->exec('ALTER TABLE employee_mt ADD COLUMN RFID VARCHAR(10) NULL');
$db->exec('ALTER TABLE employee_mt_resign ADD COLUMN RFID VARCHAR(10) NULL');
$rfidCode = $repository->save('create', null, $fields);
$repository->save('update', $docCode, ['RFID' => '0012345678']);
try {
    $repository->save('update', $rfidCode, ['RFID' => '0012345678']);
    throw new RuntimeException('Duplicate RFID accepted.');
} catch (DomainException $expected) {}
$repository->save('update', $docCode, ['RFID' => '0012345678']);
$repository->save('update', $docCode, ['RFID' => null]);
$repository->save('update', $rfidCode, ['RFID' => '0012345678']);
assertDriverWrite((int) $db->query("SELECT COUNT(*) FROM employee_mt WHERE RFID='0012345678'")->fetchColumn() === 1);
// KPN codes: resigned before 2026-12-22 are reusable, resigned from that date on stay taken.
$db->exec("INSERT INTO employee_mt (CODE, EMPLOYEE_TYPE, EMPLOYEE_CODE) VALUES ('kpn-active', 'KPN', 'KPN127')");
$db->exec("INSERT INTO employee_mt_resign (ID, EMPLOYEE_TYPE, EMPLOYEE_CODE, RESIGN) VALUES
    (9001, 'KPN', 'KPN128', '2026-04-09'), (9002, 'KPN', 'KPN392', '2026-12-21')");
$kpnFields = ['EMPLOYEE_TYPE' => 'KPN'] + $fields;
$employeeCode = $db->prepare('SELECT EMPLOYEE_CODE FROM employee_mt WHERE CODE = ?');
$employeeCode->execute([$repository->save('create', null, $kpnFields)]);
assertDriverWrite($employeeCode->fetchColumn() === 'KPN128');
$db->exec("INSERT INTO employee_mt_resign (ID, EMPLOYEE_TYPE, EMPLOYEE_CODE, RESIGN) VALUES (9003, 'KPN', 'KPN129', '2026-12-22')");
$employeeCode->execute([$repository->save('create', null, $kpnFields)]);
assertDriverWrite($employeeCode->fetchColumn() === 'KPN130');
// Legacy CODE with padding: the list shows it trimmed, and update/resign must still find it.
$db->exec("INSERT INTO employee_mt (CODE, EMPLOYEE_TYPE, EMPLOYEE_CODE, POSIT, FNAME) VALUES (' padded-code', 'SUB', 'SUB900', 'Driver', 'Pad')");
$repository->save('update', 'padded-code', ['FNAME' => 'Padded']);
assertDriverWrite($db->query("SELECT FNAME FROM employee_mt WHERE CODE = ' padded-code'")->fetchColumn() === 'Padded');
$repository->save('resign', 'padded-code', [], [], 'Synthetic reason');
assertDriverWrite((int) $db->query("SELECT COUNT(*) FROM employee_mt WHERE CODE = ' padded-code'")->fetchColumn() === 0);
// Restore moves the archived row back with RESIGN cleared and removes it from the archive.
require_once __DIR__ . '/../objects/ArchiveRepository.php';
$db->exec('ALTER TABLE employee_mt ADD COLUMN M_CUSTOMER VARCHAR(5) NULL');
$db->exec('ALTER TABLE employee_mt_resign ADD COLUMN M_CUSTOMER VARCHAR(5) NULL');
$archive = new ArchiveRepository($db);
$listed = static function (bool $withReason) use ($archive): array {
    foreach ($archive->employees($withReason) as $row) if ($row['CODE'] === ' padded-code') return $row;
    throw new RuntimeException('Archived row not listed.');
};
assertDriverWrite(!array_key_exists('REASON', $listed(false)) && $listed(true)['REASON'] === 'Synthetic reason');
assertDriverWrite($archive->restoreEmployee('padded-code', '2026-12-22 10:00:00') === 'padded-code');
assertDriverWrite($db->query("SELECT CONCAT(FNAME, '|', COALESCE(RESIGN, 'null'), '|', UDATE) FROM employee_mt WHERE CODE = ' padded-code'")->fetchColumn() === 'Padded|null|2026-12-22 10:00:00');
assertDriverWrite((int) $db->query("SELECT COUNT(*) FROM employee_mt_resign WHERE CODE = ' padded-code'")->fetchColumn() === 0);
try {
    $archive->restoreEmployee('padded-code', '2026-12-22 10:00:00');
    throw new RuntimeException('Restored twice.');
} catch (OutOfBoundsException $expected) {}
// A restored employee can be deleted again.
$repository->save('resign', 'padded-code', [], [], null);
assertDriverWrite((int) $db->query("SELECT COUNT(*) FROM employee_mt WHERE CODE = ' padded-code'")->fetchColumn() === 0);
assertDriverWrite((int) $db->query("SELECT COUNT(*) FROM employee_mt_resign WHERE CODE = ' padded-code' AND REASON IS NULL")->fetchColumn() === 1);
// A resigned code that was issued again cannot be restored over the new holder.
$db->exec("INSERT INTO employee_mt_resign (ID, CODE, EMPLOYEE_TYPE, EMPLOYEE_CODE, RESIGN) VALUES (9100, 'reused-code', 'KPN', 'KPN128', '2026-01-01')");
try {
    $archive->restoreEmployee('reused-code', '2026-12-22 10:00:00');
    throw new RuntimeException('Restore over a reissued employee code accepted.');
} catch (DomainException $expected) {}
echo "Driver create, update, archive rollback, full-row copy and repeat archive checks passed.\n";
