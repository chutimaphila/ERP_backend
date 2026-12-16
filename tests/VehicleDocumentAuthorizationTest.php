<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';

function vehicleDocumentAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
$roles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
foreach ($roles as $role) {
    // Vehicle documents are limited to the admin roles; Account keeps driver bank access.
    $canReadDocument = in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true);
    $canReadBank = in_array($role, ['Account', 'Admin', 'AdminHR', 'AdminIT'], true);
    vehicleDocumentAssert(
        $policy->allows($role, Permission::VEHICLE_DOCUMENT_READ) === $canReadDocument,
        $role . ' has incorrect vehicle document permission.'
    );
    vehicleDocumentAssert(
        $policy->allows($role, Permission::DRIVER_BANK_READ) === $canReadBank,
        $role . ' has incorrect driver bank permission.'
    );
}
$source = file_get_contents(__DIR__ . '/../vehicle/document.php');
vehicleDocumentAssert(is_string($source), 'Vehicle document handler is unavailable.');
$readGate = strpos($source, 'requireVehicleReadPermission(true)');
$documentGate = strpos($source, 'Permission::VEHICLE_DOCUMENT_READ');
$referenceLookup = strpos($source, '->reference($request[\'id\'], $request[\'type\'])');
$upstream = strpos($source, 'new ErpFileClient');
vehicleDocumentAssert($readGate !== false && $documentGate !== false, 'Document authorization gates are missing.');
vehicleDocumentAssert($readGate < $referenceLookup && $documentGate < $referenceLookup && $referenceLookup < $upstream,
    'Document authorization must precede database reference lookup and upstream file retrieval.');
vehicleDocumentAssert(strpos($source, 'requireLocalDriverProfilePermission(Permission::VEHICLE_DOCUMENT_READ)') !== false,
    'Local Microsoft profile document permission is missing.');

$account = DriverFieldPolicy::toApiResponse([
    'CODE' => 'synthetic-code', 'EMPLOYEE_CODE' => 'SYN001',
    'BANK_ACCOUNT' => 'synthetic-account', 'BANK_NAME' => 'synthetic-bank', 'BANK_OWNER' => 'synthetic-owner',
    'IDENNO' => 'synthetic-private-id',
], $policy->permissionsForRole('Account'));
vehicleDocumentAssert(isset($account['BANK_ACCOUNT']) && !isset($account['IDENNO']),
    'Account bank permission leaked unrelated personal fields.');
$operation = DriverFieldPolicy::toApiResponse([
    'CODE' => 'synthetic-code', 'EMPLOYEE_CODE' => 'SYN001', 'BANK_ACCOUNT' => 'synthetic-account',
], $policy->permissionsForRole('Operation'));
vehicleDocumentAssert(!array_key_exists('BANK_ACCOUNT', $operation), 'General role received a bank field.');

echo "Vehicle document authorization tests passed.\n";