<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/Driver.php';

function driverFileRefAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class DriverFileRefStatement extends PDOStatement
{
    private array $bindings = [];
    private $connection;
    private $query;

    public function __construct(DriverFileRefPdo $connection, string $query)
    {
        $this->connection = $connection;
        $this->query = $query;
    }

    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->connection->executed[] = ['query' => $this->query, 'bindings' => $this->bindings];
        return true;
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        return $this->connection->rows;
    }
}

final class DriverFileRefPdo extends PDO
{
    public array $executed = [];
    public array $rows;

    public function __construct(array $rows = [])
    {
        $this->rows = $rows;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        return new DriverFileRefStatement($this, $query);
    }
}

$code = '0000-abcd';
$health = 'health reference/+ β';
$healthPdo = new DriverFileRefPdo([['HEALTHCHECKUP_NAME' => $health]]);
$healthDriver = new Driver($healthPdo);
driverFileRefAssert($healthDriver->getHealthCheckFileReferenceByCode($code) === $health, 'Health reference was transformed.');
$healthQuery = $healthPdo->executed[0];
$select = [];
driverFileRefAssert(preg_match('/SELECT\s+(.*?)\s+FROM/s', $healthQuery['query'], $select) === 1, 'Health lookup SELECT list missing.');
driverFileRefAssert(trim($select[1]) === 'HEALTHCHECKUP_NAME', 'Health lookup selected unrelated columns.');
driverFileRefAssert(str_contains($healthQuery['query'], "TRIM(POSIT) IN ('Driver', 'Driver Subcontract', 'Driver Addon', 'Driver Standy')"), 'Driver position scope changed.');
driverFileRefAssert(str_contains($healthQuery['query'], 'RESIGN IS NULL'), 'Active driver scope changed.');
driverFileRefAssert(str_contains($healthQuery['query'], 'TRIM(CODE) = :code') && str_contains($healthQuery['query'], 'LIMIT 2'), 'Lookup did not use CODE and detect duplicates.');
driverFileRefAssert($healthQuery['bindings'][':code'] === [$code, PDO::PARAM_STR], 'CODE was not bound as a string.');

$profilePdo = new DriverFileRefPdo([['PROFILEIMAGE_NAME' => 'synthetic-image-reference']]);
driverFileRefAssert((new Driver($profilePdo))->getProfileImageFileReferenceByCode($code) === 'synthetic-image-reference', 'Profile reference lookup failed.');
$profileSelect = [];
preg_match('/SELECT\s+(.*?)\s+FROM/s', $profilePdo->executed[0]['query'], $profileSelect);
driverFileRefAssert(trim($profileSelect[1]) === 'PROFILEIMAGE_NAME', 'Profile lookup selected unrelated columns.');

$documentReference = 'synthetic-document-reference';
$documentPdo = new DriverFileRefPdo([['EMPLOYEE_CODE' => '001234', 'CRIMINALRECORD_NAME' => $documentReference]]);
driverFileRefAssert((new Driver($documentPdo))->getDocumentReferenceByEmployeeCode('001234', 'criminalrecord') === $documentReference, 'Criminal record reference lookup failed.');
$documentQuery = $documentPdo->executed[0];
driverFileRefAssert(str_contains($documentQuery['query'], 'SELECT EMPLOYEE_CODE, CRIMINALRECORD_NAME'), 'Criminal record lookup selected an incorrect source column.');
driverFileRefAssert(str_contains($documentQuery['query'], 'EMPLOYEE_CODE = :employee_code') && str_contains($documentQuery['query'], 'LIMIT 2'), 'Document lookup did not enforce driver scope and duplicate detection.');
driverFileRefAssert($documentQuery['bindings'][':employee_code'] === ['001234', PDO::PARAM_STR], 'Employee code was not bound as a string.');
$licensePdo = new DriverFileRefPdo([['EMPLOYEE_CODE' => '001234', 'DRIVINGLICENSE_NAME' => 'synthetic-license-file']]);
driverFileRefAssert((new Driver($licensePdo))->getDocumentReferenceByEmployeeCode('001234', 'drivinglicense') === 'synthetic-license-file', 'Driving license reference lookup failed.');
driverFileRefAssert(str_contains($licensePdo->executed[0]['query'], 'SELECT EMPLOYEE_CODE, DRIVINGLICENSE_NAME'), 'License lookup selected an incorrect source column.');
$idCardPdo = new DriverFileRefPdo([['EMPLOYEE_CODE' => '000123', 'IDCARD_NAME' => 'synthetic-id-card-reference']]);
driverFileRefAssert((new Driver($idCardPdo))->getDocumentReferenceByEmployeeCode('000123', 'idcard') === 'synthetic-id-card-reference', 'ID-card reference lookup failed.');
driverFileRefAssert(str_contains($idCardPdo->executed[0]['query'], 'SELECT EMPLOYEE_CODE, IDCARD_NAME'), 'ID-card lookup selected an incorrect source column.');
$storedReferenceMappings = [
    'healthcheck' => ['HEALTHCHECKUP_NAME', 'synthetic-health-reference'],
    'profile' => ['PROFILEIMAGE_NAME', 'synthetic-profile-reference'],
    'criminalrecord' => ['CRIMINALRECORD_NAME', 'synthetic-criminal-reference'],
    'drivinglicense' => ['DRIVINGLICENSE_NAME', 'synthetic-license-reference'],
    'idcard' => ['IDCARD_NAME', 'synthetic-idcard-reference'],
];
foreach ($storedReferenceMappings as $type => [$column, $reference]) {
    $storedReferencePdo = new DriverFileRefPdo([[$column => $reference]]);
    driverFileRefAssert(
        (new Driver($storedReferencePdo))->getDocumentReferenceByStoredValue($type, $reference) === $reference,
        'Stored database reference was not verified for ' . $type . '.'
    );
    $query = $storedReferencePdo->executed[0];
    driverFileRefAssert(str_contains($query['query'], 'SELECT ' . $column), 'Stored reference lookup used the wrong source column.');
    driverFileRefAssert(str_contains($query['query'], 'BINARY ' . $column . ' = BINARY :reference'), 'Stored reference lookup did not perform an exact match.');
    driverFileRefAssert(str_contains($query['query'], 'RESIGN IS NULL'), 'Stored reference lookup did not limit access to active drivers.');
    driverFileRefAssert($query['bindings'][':reference'] === [$reference, PDO::PARAM_STR], 'Stored reference was not bound as a string.');
}
driverFileRefAssert(
    (new Driver(new DriverFileRefPdo()))->getDocumentReferenceByStoredValue('idcard', 'missing-reference') === null,
    'Unknown stored document reference was not rejected.'
);
foreach ([[], [['CRIMINALRECORD_NAME' => null]], [['CRIMINALRECORD_NAME' => '']], [['CRIMINALRECORD_NAME' => '   ']]] as $rows) {
    driverFileRefAssert((new Driver(new DriverFileRefPdo($rows)))->getDocumentReferenceByEmployeeCode('001234', 'criminalrecord') === null, 'Missing criminal record reference was not handled as absent.');
}
try {
    (new Driver(new DriverFileRefPdo()))->getDocumentReferenceByEmployeeCode('001234', 'PROFILEIMAGE_NAME');
    throw new RuntimeException('Unapproved document type was accepted.');
} catch (InvalidArgumentException $exception) {
}
foreach (['', '1234567', "bad\ncode"] as $invalidEmployeeCode) {
    $invalidDocumentPdo = new DriverFileRefPdo();
    try {
        (new Driver($invalidDocumentPdo))->getDocumentReferenceByEmployeeCode($invalidEmployeeCode, 'drivinglicense');
        throw new RuntimeException('Invalid employee code was accepted.');
    } catch (InvalidArgumentException $exception) {
        driverFileRefAssert($invalidDocumentPdo->executed === [], 'Invalid employee code reached the database.');
    }
}
try {
    (new Driver(new DriverFileRefPdo([
        ['EMPLOYEE_CODE' => '001234', 'DRIVINGLICENSE_NAME' => 'synthetic-private-file'],
        ['EMPLOYEE_CODE' => '001234', 'DRIVINGLICENSE_NAME' => 'synthetic-private-file'],
    ])))->getDocumentReferenceByEmployeeCode('001234', 'drivinglicense');
    throw new RuntimeException('Ambiguous employee document lookup was accepted.');
} catch (DriverDocumentReferenceAmbiguousException $exception) {
    driverFileRefAssert(!str_contains($exception->getMessage(), 'synthetic-private-file'), 'Document reference leaked in ambiguity error.');
}

foreach ([[], [['HEALTHCHECKUP_NAME' => null]], [['HEALTHCHECKUP_NAME' => '']], [['HEALTHCHECKUP_NAME' => '   ']]] as $rows) {
    driverFileRefAssert((new Driver(new DriverFileRefPdo($rows)))->getHealthCheckFileReferenceByCode($code) === null, 'Missing/empty health reference was not handled as absent.');
}
foreach ([[], [['PROFILEIMAGE_NAME' => null]], [['PROFILEIMAGE_NAME' => '']], [['PROFILEIMAGE_NAME' => '   ']]] as $rows) {
    driverFileRefAssert((new Driver(new DriverFileRefPdo($rows)))->getProfileImageFileReferenceByCode($code) === null, 'Missing/empty profile reference was not handled as absent.');
}

$ambiguousReference = 'synthetic-sensitive-reference';
try {
    (new Driver(new DriverFileRefPdo([
        ['HEALTHCHECKUP_NAME' => $ambiguousReference],
        ['HEALTHCHECKUP_NAME' => $ambiguousReference],
    ])))->getHealthCheckFileReferenceByCode($code);
    throw new RuntimeException('Ambiguous driver records were accepted.');
} catch (DriverFileReferenceAmbiguousException $exception) {
    driverFileRefAssert(!str_contains($exception->getMessage(), $ambiguousReference), 'Ambiguous reference leaked in exception.');
}

$invalidPdo = new DriverFileRefPdo([]);
try {
    (new Driver($invalidPdo))->getProfileImageFileReferenceByCode('../invalid');
    throw new RuntimeException('Invalid CODE was accepted.');
    } catch (InvalidArgumentException $exception) {
    driverFileRefAssert($invalidPdo->executed === [], 'Invalid CODE reached the database.');
}

echo "Driver file reference tests passed.\n";
