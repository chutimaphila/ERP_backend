<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/LegacyDocumentStorage.php';
require_once __DIR__ . '/../objects/DocumentReplaceRepository.php';

function assertStorage(bool $passed, string $what): void
{
    if (!$passed) throw new RuntimeException('Legacy document storage check failed: ' . $what);
}

assertStorage(LegacyDocumentStorage::columnForType('employee', 'healthcheckup') === 'HEALTHCHECKUP_NAME', 'health column');
assertStorage(LegacyDocumentStorage::columnForType('vehicles', 'insurance') === 'INRC_FILENAME', 'insurance column');
assertStorage(LegacyDocumentStorage::columnForType('vehicles', 'profile') === null, 'unknown type');
assertStorage(LegacyDocumentStorage::typeForColumn('vehicles', 'TAX_FILENAME') === 'tax', 'column type');
// Legacy names: *_healthcheck in healthcheckup, *_insurace in insurance, png allowed for employee files.
assertStorage(LegacyDocumentStorage::validReference('employee', 'HEALTHCHECKUP_NAME', base64_encode('1761273241_healthcheck.pdf')), 'health name');
assertStorage(LegacyDocumentStorage::validReference('employee', 'IDCARD_NAME', base64_encode('1758610456_idcard.png')), 'png idcard');
assertStorage(!LegacyDocumentStorage::validReference('employee', 'IDCARD_NAME', base64_encode('1758610456_profile.jpg')), 'wrong suffix');

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newerp-doc-' . bin2hex(random_bytes(6));
foreach (['employee/idcard', 'venhicles/insurance'] as $folder) mkdir($root . '/' . $folder, 0700, true);
file_put_contents($root . '/employee/idcard/1700000000_idcard.pdf', 'synthetic');
file_put_contents($root . '/venhicles/insurance/1700000000_insurace.pdf', 'synthetic');
file_put_contents($root . '/outside.pdf', 'synthetic');
$_ENV['ERP_DOCUMENT_ROOT'] = $root;
try {
    $employee = new LegacyDocumentStorage('employee');
    assertStorage(!$employee->remove('idcard', base64_encode('../../outside.pdf')), 'traversal');
    assertStorage(!$employee->remove('profile', base64_encode('1700000000_idcard.pdf')), 'other folder');
    assertStorage(!$employee->remove('idcard', 'not base64!'), 'bad reference');
    assertStorage($employee->remove('idcard', base64_encode('1700000000_idcard.pdf')), 'employee delete');
    assertStorage(!is_file($root . '/employee/idcard/1700000000_idcard.pdf'), 'employee file gone');
    assertStorage((new LegacyDocumentStorage('vehicles'))->remove('insurance', base64_encode('1700000000_insurace.pdf')), 'venhicles folder');
    assertStorage(is_file($root . '/outside.pdf'), 'outside kept');
} finally {
    @unlink($root . '/outside.pdf');
    foreach (['employee/idcard', 'employee', 'venhicles/insurance', 'venhicles', ''] as $folder) @rmdir($root . '/' . $folder);
}
try {
    new DocumentReplaceRepository(new PDO('sqlite::memory:'), 'vehicles');
    throw new RuntimeException('Unknown scope accepted.');
} catch (InvalidArgumentException $expected) {
} catch (PDOException $noSqlite) {}
echo "Legacy document storage mapping, reference and removal checks passed.\n";
