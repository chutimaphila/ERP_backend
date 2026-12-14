<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';
require_once __DIR__ . '/../objects/DriverFileAccessPolicy.php';

function driverPrivacyAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$roles = ['Admin', 'AdminHR', 'AdminIT', 'Safety', 'Account', 'Operation', 'Marketing', 'Maintenance', 'Managing Director'];
$restricted = [
    'ID', 'RFID', 'BDATE', 'IDENNO', 'IDCARD_EXP', 'ADDRESS', 'DISTRICTS', 'AMPHURES', 'PROVINCES', 'ZIPCODE',
    'IDCARD_NAME', 'DRIVINGLICENSE_NAME', 'HEALTHCHECKUP_NAME', 'CRIMINALRECORD_NAME',
];
$general = [
    'CODE' => 'synthetic-code', 'EMPLOYEE_CODE' => 'SYN001', 'DRIVER_LC_NO' => 'synthetic-license',
    'DRIVER_LC_TYPE' => 'B', 'DRIVER_LC_EXP' => '2030-01-01', 'HEALTHCHECKUP_DATE' => '2026-01-01',
    'DRIVER_LC_ISSUE' => 'synthetic-issuer', 'DRIVER_LC_ISSUE_LOCA' => 'synthetic-location',
    'ID' => 'private-id', 'RFID' => 'private-rfid', 'BDATE' => 'private-birth-date', 'IDENNO' => 'private-idno',
    'IDCARD_EXP' => 'private-id-expiry', 'ADDRESS' => 'private-address', 'DISTRICTS' => 'private-district',
    'AMPHURES' => 'private-amphure', 'PROVINCES' => 'private-province', 'ZIPCODE' => 'private-zip',
    'BANK_OWNER' => 'private-bank-owner', 'BANK_ACCOUNT' => 'private-bank-account', 'BANK_NAME' => 'private-bank-name',
    'IDCARD_NAME' => 'private-idcard-ref', 'DRIVINGLICENSE_NAME' => 'private-license-ref',
    'HEALTHCHECKUP_NAME' => 'private-health-ref', 'CRIMINALRECORD_NAME' => 'private-criminal-ref',
];
$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');

foreach ($roles as $role) {
    $permissions = $policy->permissionsForRole($role);
    $isSensitive = in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true);
    driverPrivacyAssert($policy->allows($role, Permission::DRIVER_READ), $role . ' lost driver.read.');
    driverPrivacyAssert($policy->allows($role, Permission::DRIVER_EXPORT), $role . ' lost driver.export.');
    driverPrivacyAssert($policy->allows($role, Permission::VEHICLE_READ), $role . ' lost unrelated vehicle.read.');
    driverPrivacyAssert($policy->allows($role, Permission::DRIVER_SENSITIVE_READ) === $isSensitive, $role . ' has incorrect driver.sensitive.read access.');

    $list = DriverFieldPolicy::toApiResponse($general, $permissions);
    $detail = DriverFieldPolicy::toDetailApiResponse($general, $permissions);
    if ($isSensitive) {
        foreach ($restricted as $field) {
            driverPrivacyAssert(array_key_exists($field, $list), $role . ' lost its authorized full field: ' . $field);
        }
        driverPrivacyAssert(isset($detail['documents']), $role . ' lost authorized document availability metadata.');
    } else {
        foreach ($restricted as $field) {
            driverPrivacyAssert(!array_key_exists($field, $list) && !array_key_exists($field, $detail), $role . ' received restricted field: ' . $field);
        }
        driverPrivacyAssert(!array_key_exists('documents', $detail), $role . ' received restricted document metadata.');
        if ($role !== 'Account') {
            driverPrivacyAssert(!str_contains(json_encode([$list, $detail]), 'private-'), $role . ' received a restricted value in JSON.');
        }
    }
    foreach (['BANK_OWNER', 'BANK_ACCOUNT', 'BANK_NAME'] as $field) {
        $canReadBank = in_array($role, ['Account', 'Admin', 'AdminHR', 'AdminIT'], true);
        driverPrivacyAssert(array_key_exists($field, $list) === $canReadBank, $role . ' bank field projection mismatch: ' . $field);
        driverPrivacyAssert(array_key_exists($field, $detail) === $canReadBank, $role . ' bank detail projection mismatch: ' . $field);
    }
    foreach (['DRIVER_LC_NO', 'DRIVER_LC_TYPE', 'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE', 'DRIVER_LC_ISSUE', 'DRIVER_LC_ISSUE_LOCA'] as $field) {
        driverPrivacyAssert(array_key_exists($field, $list), $role . ' lost general field ' . $field . '.');
    }
}
foreach (['Unknown', 'AdminIT-preview', 'admin', ''] as $role) {
    driverPrivacyAssert(!$policy->allows($role, Permission::DRIVER_READ), 'Unknown role obtained driver.read.');
    driverPrivacyAssert(!$policy->allows($role, Permission::DRIVER_SENSITIVE_READ), 'Unknown role obtained driver.sensitive.read.');
}
$policyWithoutExport = RoleAuthorizationPolicy::fromArray(['ReadOnly' => [Permission::DRIVER_READ]]);
driverPrivacyAssert(!$policyWithoutExport->allows('ReadOnly', Permission::DRIVER_EXPORT), 'driver.read implicitly granted driver.export.');
$policyWithoutSensitive = RoleAuthorizationPolicy::fromArray(['AdminIT' => [Permission::DRIVER_READ, Permission::DRIVER_EXPORT]]);
driverPrivacyAssert(!$policyWithoutSensitive->allows('AdminIT', DriverFileAccessPolicy::requiredPermission('idcard')), 'AdminIT obtained National ID document access.');
foreach (['healthcheck', 'criminalrecord', 'drivinglicense', 'idcard'] as $fileKind) {
    driverPrivacyAssert(DriverFileAccessPolicy::requiredPermission($fileKind) === Permission::DRIVER_SENSITIVE_READ, $fileKind . ' file did not require sensitive permission.');
}
driverPrivacyAssert(DriverFileAccessPolicy::requiredPermission('profile') === Permission::DRIVER_READ, 'General profile image access was restricted.');

$csvFields = DriverFieldPolicy::csvFields();
driverPrivacyAssert(!array_intersect($csvFields, array_merge($restricted, ['BANK_OWNER', 'BANK_ACCOUNT', 'BANK_NAME'])), 'CSV allowlist includes a restricted field.');
$exportEndpoint = file_get_contents(__DIR__ . '/../driver/export.php');
$fileMiddleware = file_get_contents(__DIR__ . '/../middleware/require_driver_file_access.php');
$fileEndpoint = file_get_contents(__DIR__ . '/../objects/DriverFileEndpoint.php');
driverPrivacyAssert(is_string($exportEndpoint) && strpos($exportEndpoint, 'requireDriverPermission(Permission::DRIVER_EXPORT)') !== false, 'CSV endpoint does not enforce driver.export.');
driverPrivacyAssert(strpos($exportEndpoint, 'if (!array_key_exists($column, $exportColumns))') !== false, 'CSV endpoint does not reject non-allowlisted requested columns.');
driverPrivacyAssert(is_string($fileMiddleware) && strpos($fileMiddleware, 'DriverFileAccessPolicy::requiredPermission($fileKind)') !== false, 'Restricted document proxy does not resolve its required permission.');
driverPrivacyAssert(is_string($fileEndpoint) && strpos($fileEndpoint, 'requireDriverFileAccess($route[\'reference_method\'])') < strpos($fileEndpoint, '$referenceResolver('), 'Restricted file authorization occurs after reference lookup.');
driverPrivacyAssert(strpos($fileEndpoint, 'requireDriverFileAccess($route[\'reference_method\'])') < strpos($fileEndpoint, 'new ErpFileClient(null, ErpApiConfig::getBaseUrl())'), 'Restricted file authorization occurs after upstream retrieval.');

echo "Driver privacy policy tests passed for all nine office roles.\n";
