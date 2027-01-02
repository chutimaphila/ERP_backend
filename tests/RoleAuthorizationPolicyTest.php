<?php

declare(strict_types=1);

$initialSessionStatus = session_status();
$initialSessionId = session_id();
$initialSessionData = $_SESSION ?? null;
$initialComposerAutoloadLoaded = class_exists('Composer\\Autoload\\ClassLoader', false);
$initialDotenvLoaded = class_exists('Dotenv\\Dotenv', false);
$initialDatabaseClassLoaded = class_exists('Database', false);
$initialErpClientClassLoaded = class_exists('ErpApiClient', false);
$initialAuthConfigClassLoaded = class_exists('AuthConfig', false);
$initialCoreResponseFunctionLoaded = function_exists('sendResponse');
$repositoryEntriesBefore = scandir(dirname(__DIR__));
rolePolicyAssert(is_array($repositoryEntriesBefore), 'Unable to snapshot repository root entries.');

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

if (!interface_exists('Stringable')) {
    interface Stringable
    {
        public function __toString(): string;
    }
}

function rolePolicyAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rolePolicyExpectInvalid(array $policy, array $forbiddenValues = []): void
{
    try {
        RoleAuthorizationPolicy::fromArray($policy);
    } catch (InvalidArgumentException $exception) {
        rolePolicyAssert(
            $exception->getMessage() === 'Invalid role authorization policy configuration.',
            'Unexpected or unsanitized policy exception.'
        );
        foreach ($forbiddenValues as $forbiddenValue) {
            if ($forbiddenValue !== '') {
                rolePolicyAssert(
                    strpos($exception->getMessage(), $forbiddenValue) === false,
                    'Policy exception exposed an invalid value.'
                );
            }
        }
        return;
    }

    throw new RuntimeException('Expected invalid policy to be rejected.');
}

$knownPermissions = [
    Permission::SAFEOP_LOGIN,
    Permission::DRIVER_SEARCH,
    Permission::DRIVER_READ,
    Permission::DRIVER_EXPORT,
    Permission::DRIVER_SENSITIVE_READ,
    Permission::VEHICLE_READ,
    Permission::VEHICLE_EXPORT,
    Permission::VEHICLE_UPDATE,
];
foreach ($knownPermissions as $permission) {
    rolePolicyAssert(Permission::isKnown($permission), 'Known permission was rejected.');
}

$resource = fopen('php://memory', 'r');
rolePolicyAssert(is_resource($resource), 'Synthetic resource fixture could not be created.');
try {
    $unknownPermissions = [
        'driver.unknown',
        '*',
        '',
        ' ',
        'DRIVER.READ',
        ' driver.read',
        'driver.read ',
        1,
        1.5,
        true,
        false,
        null,
        [],
        new stdClass(),
        $resource,
    ];
    foreach ($unknownPermissions as $permission) {
        rolePolicyAssert(!Permission::isKnown($permission), 'Unknown or malformed permission was accepted.');
    }
} finally {
    fclose($resource);
}

$validPolicy = RoleAuthorizationPolicy::fromArray([
    'Synthetic Safety' => [Permission::SAFEOP_LOGIN, Permission::DRIVER_SEARCH],
    'Empty Grant Role' => [],
]);
rolePolicyAssert($validPolicy->allows('Synthetic Safety', Permission::SAFEOP_LOGIN), 'Valid role with internal spaces was rejected.');
rolePolicyAssert(!$validPolicy->allows('Empty Grant Role', Permission::DRIVER_SEARCH), 'Empty permission list granted access.');
rolePolicyAssert(RoleAuthorizationPolicy::fromArray([]) instanceof RoleAuthorizationPolicy, 'Empty policy was rejected.');

$invalidRoleNames = [
    '',
    ' ',
    "\t",
    ' Leading',
    'Trailing ',
    "\u{00A0}Leading Unicode Space",
    "Trailing Unicode Space\u{2003}",
    "Control\x01Character",
    "Invalid UTF-8 \xC3\x28",
    '12345',
    '1e3',
];
foreach ($invalidRoleNames as $invalidRole) {
    rolePolicyExpectInvalid([$invalidRole => [Permission::DRIVER_SEARCH]]);
}
rolePolicyExpectInvalid(["SECRET_ROLE_MARKER\n" => [Permission::DRIVER_SEARCH]], ['SECRET_ROLE_MARKER']);
rolePolicyExpectInvalid([123 => [Permission::DRIVER_SEARCH]]);
rolePolicyExpectInvalid(['123' => [Permission::DRIVER_SEARCH]]);
rolePolicyExpectInvalid(['00123' => [Permission::DRIVER_SEARCH]], ['00123']);

$invalidPolicyConfigurations = [
    ['Role' => 'driver.search'],
    ['Role' => null],
    ['Role' => new stdClass()],
    ['Role' => ['permission' => Permission::DRIVER_SEARCH]],
    ['Role' => [1 => Permission::DRIVER_SEARCH]],
    ['Role' => [Permission::DRIVER_SEARCH, 2 => Permission::DRIVER_READ]],
    ['Role' => [123]],
    ['Role' => [true]],
    ['Role' => [null]],
    ['Role' => [[]]],
    ['Role' => [new stdClass()]],
    ['Role' => [Permission::DRIVER_SEARCH, 'driver.unknown']],
    ['Role' => [Permission::DRIVER_SEARCH, Permission::DRIVER_SEARCH]],
    ['Role' => ['*']],
    [123 => [Permission::DRIVER_SEARCH]],
];
foreach ($invalidPolicyConfigurations as $invalidPolicy) {
    rolePolicyExpectInvalid($invalidPolicy, ['driver.unknown', '*']);
}

$mixedValidAndInvalidPolicy = [
    'Valid Synthetic Role' => [Permission::DRIVER_SEARCH],
    'Invalid Synthetic Role' => ['driver.unknown'],
];
rolePolicyExpectInvalid($mixedValidAndInvalidPolicy, ['driver.unknown']);

$syntheticSafetyPolicy = RoleAuthorizationPolicy::fromArray([
    'SyntheticSafety' => [
        Permission::SAFEOP_LOGIN,
        Permission::DRIVER_SEARCH,
        Permission::DRIVER_READ,
        Permission::DRIVER_EXPORT,
        Permission::DRIVER_SENSITIVE_READ,
        Permission::VEHICLE_READ,
        Permission::VEHICLE_EXPORT,
        Permission::VEHICLE_UPDATE,
    ],
]);
foreach ($knownPermissions as $permission) {
    rolePolicyAssert($syntheticSafetyPolicy->allows('SyntheticSafety', $permission), 'Synthetic Safety grant missing.');
}

$unconfiguredRoles = [
    'Safety',
    'Managing Director',
    'Admin',
    'AdminHR',
    'Operation',
    'Marketing',
    'Account',
    'Unknown Role',
];
foreach ($unconfiguredRoles as $role) {
    foreach ($knownPermissions as $permission) {
        rolePolicyAssert(!$syntheticSafetyPolicy->allows($role, $permission), 'Unconfigured role received access.');
    }
}

$independentPermissions = RoleAuthorizationPolicy::fromArray([
    'ExportOnly' => [Permission::DRIVER_EXPORT],
]);
rolePolicyAssert($independentPermissions->allows('ExportOnly', Permission::DRIVER_EXPORT), 'Explicit export grant was denied.');
rolePolicyAssert(!$independentPermissions->allows('ExportOnly', Permission::DRIVER_READ), 'Export permission implicitly granted driver.read.');
rolePolicyAssert(!$independentPermissions->allows('ExportOnly', Permission::SAFEOP_LOGIN), 'Export permission implicitly granted login.');

$emptyPolicy = RoleAuthorizationPolicy::fromArray([]);
foreach (['SyntheticSafety', 'Safety', 'Admin', 'Managing Director'] as $role) {
    foreach ($knownPermissions as $permission) {
        rolePolicyAssert(!$emptyPolicy->allows($role, $permission), 'Empty production policy granted access.');
    }
}

$stringableValue = new class implements Stringable {
    public function __toString(): string
    {
        return 'SyntheticSafety';
    }
};
$invalidRoleResource = fopen('php://memory', 'r');
$invalidPermissionResource = fopen('php://memory', 'r');
try {
    rolePolicyAssert(is_resource($invalidRoleResource) && is_resource($invalidPermissionResource), 'Unable to create invalid-input resource fixtures.');
    $invalidRoles = [
        null,
        false,
        true,
        1,
        1.5,
        [],
        new stdClass(),
        $stringableValue,
        $invalidRoleResource,
        '',
        ' ',
        "Role\n",
        "\xFF",
        '12345',
        "\u{00A0}SyntheticSafety",
        "SyntheticSafety\u{2003}",
        "Synthetic\x01Safety",
        'syntheticsafety',
        ' SyntheticSafety',
        'SyntheticSafety ',
    ];
    foreach ($invalidRoles as $role) {
        rolePolicyAssert(!$syntheticSafetyPolicy->allows($role, Permission::DRIVER_SEARCH), 'Invalid role argument obtained access.');
    }

    $invalidPermissions = [
        null,
        false,
        true,
        1,
        1.5,
        [],
        new stdClass(),
        $stringableValue,
        $invalidPermissionResource,
        'driver.unknown',
        '*',
        'DRIVER.SEARCH',
        ' driver.search',
        'driver.search ',
    ];
    foreach ($invalidPermissions as $permission) {
        rolePolicyAssert(!$syntheticSafetyPolicy->allows('SyntheticSafety', $permission), 'Invalid permission argument obtained access.');
    }
} finally {
    if (is_resource($invalidRoleResource)) {
        fclose($invalidRoleResource);
    }
    if (is_resource($invalidPermissionResource)) {
        fclose($invalidPermissionResource);
    }
}

$weakCallerDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-weak-role-test-' . bin2hex(random_bytes(8));
if (!mkdir($weakCallerDirectory, 0700) || !is_dir($weakCallerDirectory)) {
    throw new RuntimeException('Unable to create isolated weak-call fixture directory.');
}
$weakCallerPath = $weakCallerDirectory . DIRECTORY_SEPARATOR . 'weak_caller.php';
$weakCallerSource = <<<'PHP'
<?php
function safeopWeakRolePolicyCalls($policy): array
{
    return [
        $policy->allows(123, 'driver.search'),
        $policy->allows(1.5, 'driver.search'),
        $policy->allows('SyntheticSafety', 1),
        $policy->allows('SyntheticSafety', 1.5),
    ];
}
PHP;
try {
    $writtenBytes = file_put_contents($weakCallerPath, $weakCallerSource, LOCK_EX);
    if ($writtenBytes !== strlen($weakCallerSource)) {
        throw new RuntimeException('Unable to write complete weak-call fixture.');
    }

    require $weakCallerPath;
    foreach (safeopWeakRolePolicyCalls($syntheticSafetyPolicy) as $result) {
        rolePolicyAssert($result === false, 'Weakly typed call site obtained access through scalar coercion.');
    }
} finally {
    $cleanupFailures = [];
    if (is_file($weakCallerPath) && !unlink($weakCallerPath)) {
        $cleanupFailures[] = 'file';
    }
    if (is_dir($weakCallerDirectory) && !rmdir($weakCallerDirectory)) {
        $cleanupFailures[] = 'directory';
    }
    if ($cleanupFailures !== []) {
        throw new RuntimeException('Unable to clean up weak-call fixture.');
    }
}
rolePolicyAssert(!file_exists($weakCallerDirectory), 'Weak-call fixture cleanup left a runtime path.');

$nonAdminPolicy = RoleAuthorizationPolicy::fromArray([
    'SyntheticSafety' => [Permission::SAFEOP_LOGIN],
]);
rolePolicyAssert(!$nonAdminPolicy->allows('Admin', Permission::SAFEOP_LOGIN), 'Admin received implicit login privilege.');
rolePolicyAssert(!$nonAdminPolicy->allows('Managing Director', Permission::SAFEOP_LOGIN), 'Managing Director received implicit login privilege.');
rolePolicyAssert(!$nonAdminPolicy->allows('Safety', Permission::SAFEOP_LOGIN), 'Safety received implicit privilege without an explicit grant.');

$mutableInput = ['Mutable Role' => [Permission::DRIVER_SEARCH]];
$copiedPolicy = RoleAuthorizationPolicy::fromArray($mutableInput);
$mutableInput['Mutable Role'][0] = Permission::DRIVER_EXPORT;
$mutableInput['Mutable Role'][] = Permission::DRIVER_READ;
rolePolicyAssert($copiedPolicy->allows('Mutable Role', Permission::DRIVER_SEARCH), 'Caller mutation changed the validated policy.');
rolePolicyAssert(!$copiedPolicy->allows('Mutable Role', Permission::DRIVER_EXPORT), 'Caller mutation added a permission.');
rolePolicyAssert(!$copiedPolicy->allows('Mutable Role', Permission::DRIVER_READ), 'Caller mutation added a permission.');

$referencedPermission = Permission::DRIVER_SEARCH;
$referencedInput = ['Reference Role' => [&$referencedPermission]];
$referenceSafePolicy = RoleAuthorizationPolicy::fromArray($referencedInput);
$referencedPermission = Permission::DRIVER_EXPORT;
rolePolicyAssert($referenceSafePolicy->allows('Reference Role', Permission::DRIVER_SEARCH), 'Referenced input mutation changed the policy.');
rolePolicyAssert(!$referenceSafePolicy->allows('Reference Role', Permission::DRIVER_EXPORT), 'Referenced input mutation added a permission.');

$repeatedResult = $syntheticSafetyPolicy->allows('SyntheticSafety', Permission::DRIVER_READ);
for ($iteration = 0; $iteration < 10; $iteration++) {
    rolePolicyAssert($syntheticSafetyPolicy->allows('SyntheticSafety', Permission::DRIVER_READ) === $repeatedResult, 'Repeated authorization evaluation changed result.');
}

// Mixed parameters preserve the integer type, so an integer cannot match a role string.
rolePolicyAssert(!$syntheticSafetyPolicy->allows(123, Permission::DRIVER_SEARCH), 'Integer role input obtained access through coercion.');

$repositoryEntriesBeforeConfig = scandir(dirname(__DIR__));
$productionPolicy = require __DIR__ . '/../config/authorization.php';
$vehicleRoles = ['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'];
$expectedProductionPolicy = [];
foreach ($vehicleRoles as $role) {
    $expectedProductionPolicy[$role] = in_array($role, ['AdminIT', 'Operation', 'Managing Director'], true) ? [Permission::TRIP_READ, Permission::TRIP_UNLOCK, Permission::TRIP_CONFIRM, Permission::TRIP_CUT, Permission::CONDUCT_READ, Permission::CONDUCT_WRITE, Permission::DRIVER_READ, Permission::DRIVER_EXPORT] : [Permission::DRIVER_READ, Permission::DRIVER_EXPORT];
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::DRIVER_SENSITIVE_READ;
    }
    if (in_array($role, ['Account', 'Admin', 'AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::DRIVER_BANK_READ;
    }
    $expectedProductionPolicy[$role][] = Permission::VEHICLE_READ;
    if (in_array($role, ['Account', 'Admin', 'AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::VEHICLE_DOCUMENT_READ;
    }
    $expectedProductionPolicy[$role][] = Permission::VEHICLE_EXPORT;
    // Master Data write access (owner approved 2026-12-19): Admin, AdminHR and AdminIT
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        array_push($expectedProductionPolicy[$role], Permission::VEHICLE_CREATE, Permission::VEHICLE_UPDATE,
            Permission::VEHICLE_DELETE, Permission::DRIVER_CREATE, Permission::DRIVER_UPDATE);
    }
    // Driver and employee resignation (archive with reason): Admin, AdminHR and AdminIT (Admin added 2026-12-22)
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::DRIVER_DELETE;
    }
    if (in_array($role, ['AdminIT', 'Managing Director'], true)) {
        $expectedProductionPolicy[$role][] = Permission::OP_ACCESS_MANAGE;
    }
    // Vehicle Inspection (docs/vehicle-inspection-scope.md): read for six roles, write for Maintenance and AdminIT only
    if (in_array($role, ['Operation', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::VEHICLE_INSPECTION_READ;
    }
    if (in_array($role, ['Maintenance', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::VEHICLE_INSPECTION_WRITE;
    }
    // Operation acknowledges inspection plans of its factories (step 4)
    if ($role === 'Operation') {
        $expectedProductionPolicy[$role][] = Permission::VEHICLE_INSPECTION_ACKNOWLEDGE;
    }
    // Admin and AdminHR confirm an accepted new vehicle was entered into the vehicle data (Admin added 2026-12-24)
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::VEHICLE_INSPECTION_REGISTRATION_RECEIVE;
    }
    // AdminIT always confirms new subcontract vehicles; Maintenance only by position (permissionsFor)
    if ($role === 'AdminIT') {
        $expectedProductionPolicy[$role][] = Permission::VEHICLE_INSPECTION_REGISTRATION_APPROVE;
    }
    // Company employee registry: Admin, AdminHR, AdminIT and Managing Director only
    if (in_array($role, ['Admin', 'AdminHR', 'Managing Director', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::EMPLOYEE_READ;
    }
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        array_push($expectedProductionPolicy[$role], Permission::EMPLOYEE_CREATE, Permission::EMPLOYEE_UPDATE);
    }
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::EMPLOYEE_DELETE;
    }
    // Employee check-in: Admin, AdminHR and AdminIT only
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::CHECKIN_USE;
    }
    // Resigned employee and deleted vehicle archives: list and restore for Admin, AdminHR and AdminIT;
    // resignation reasons for AdminHR and AdminIT only (owner rule 2026-12-19).
    if (in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true)) {
        array_push($expectedProductionPolicy[$role], Permission::ARCHIVE_READ, Permission::ARCHIVE_RESTORE);
    }
    if (in_array($role, ['AdminHR', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::ARCHIVE_REASON_READ;
    }
    // Fuel (จัดการน้ำมัน): the office roles
    if (in_array($role, ['Account', 'Admin', 'AdminHR', 'Managing Director', 'AdminIT'], true)) {
        array_push($expectedProductionPolicy[$role], Permission::FUEL_READ, Permission::FUEL_WRITE);
    }
    // Payment requests (ใบเบิกเงิน): every office role
    $expectedProductionPolicy[$role][] = Permission::PAYMENT_REQUEST_USE;
    // Spending dashboard, budgets and payees: AdminIT only reads payees; the rest on local only (PaymentDashboardTest)
    if ($role === 'Managing Director') {
        array_push($expectedProductionPolicy[$role], Permission::PAYMENT_DASHBOARD_USE, Permission::PAYMENT_BUDGET_WRITE, Permission::PAYEE_READ);
    }
    if ($role === 'Account') {
        array_push($expectedProductionPolicy[$role], Permission::PAYEE_READ, Permission::PAYEE_WRITE, Permission::PAYEE_DOCUMENT_READ, Permission::PAYEE_DOCUMENT_WRITE);
    }
    if ($role === 'AdminIT') {
        array_push($expectedProductionPolicy[$role], Permission::PAYEE_READ, Permission::PAYEE_DOCUMENT_READ, Permission::PAYEE_DOCUMENT_WRITE);
    }
    // Arrange status (สถานะจัดรถ)
    if (in_array($role, ['AdminIT', 'Managing Director'], true)) {
        $expectedProductionPolicy[$role][] = Permission::ARRANGE_STATUS_READ;
    }
    // Trip comparison (ตารางเทียบจำนวนเที่ยว)
    if (in_array($role, ['Account', 'Operation', 'Managing Director', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::TRIP_COMPARE_READ;
        if (in_array($role, ['Operation', 'AdminIT'], true)) {
            $expectedProductionPolicy[$role][] = Permission::TRIP_COMPARE_SUBMIT;
        }
    }
    // Correcting sent totals: Account, with the Managing Director's code (user decision 2027-01-02)
    if ($role === 'Account') {
        $expectedProductionPolicy[$role][] = Permission::TRIP_COMPARE_EDIT;
    }
    if ($role === 'Managing Director') {
        $expectedProductionPolicy[$role][] = Permission::TRIP_EDIT_CODE;
    }
    // Driver readiness (เช็คความพร้อมคนขับ): Operation and AdminIT (user decision 2026-12-30)
    if (in_array($role, ['Operation', 'AdminIT'], true)) {
        $expectedProductionPolicy[$role][] = Permission::DRIVER_READINESS_READ;
    }
    if ($role === 'Operation') {
        $expectedProductionPolicy[$role][] = Permission::ARRANGE_STATUS_READ;
    }
}
rolePolicyAssert($productionPolicy === $expectedProductionPolicy, 'Production role policy does not match the approved Driver privacy permissions.');
$productionPolicyObject = RoleAuthorizationPolicy::fromArray($productionPolicy);
foreach ($vehicleRoles as $role) {
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::DRIVER_READ), 'Confirmed system role did not receive driver.read.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::VEHICLE_READ), 'Approved system role did not receive vehicle.read.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::VEHICLE_EXPORT), 'Approved system role did not receive vehicle.export.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::VEHICLE_UPDATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'vehicle.update must belong to Admin, AdminHR and AdminIT only.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::VEHICLE_CREATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'vehicle.create must belong to Admin, AdminHR and AdminIT only.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::VEHICLE_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'vehicle.delete must belong to Admin, AdminHR and AdminIT only.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::DRIVER_EXPORT), 'Approved system role did not receive driver.export.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::DRIVER_SENSITIVE_READ) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'Sensitive permission assignment differs from the approved role allowlist.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::DRIVER_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'driver.delete must belong to Admin, AdminHR and AdminIT only.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::EMPLOYEE_DELETE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'employee.delete must belong to Admin, AdminHR and AdminIT only.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::EMPLOYEE_UPDATE) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true), 'employee.update must belong to Admin, AdminHR and AdminIT only.');
    rolePolicyAssert($productionPolicyObject->allows($role, Permission::EMPLOYEE_READ) === in_array($role, ['Admin', 'AdminHR', 'Managing Director', 'AdminIT'], true), 'employee.read differs from the approved role allowlist.');
    rolePolicyAssert($productionPolicyObject->permissionsForRole($role) === $expectedProductionPolicy[$role], 'Unexpected effective permission was exposed.');
}
$approve = Permission::VEHICLE_INSPECTION_REGISTRATION_APPROVE;
foreach (['Supervisor', 'Assist Manager', 'Manager', ' Manager '] as $posit) {
    rolePolicyAssert(in_array($approve, $productionPolicyObject->permissionsFor('Maintenance', $posit), true), 'Supervisor-level Maintenance must approve registrations.');
}
foreach (['Staff', 'General Manager', '', null, ['Manager']] as $posit) {
    rolePolicyAssert(!in_array($approve, $productionPolicyObject->permissionsFor('Maintenance', $posit), true), 'Non-supervisor Maintenance must not approve registrations.');
}
rolePolicyAssert(!in_array($approve, $productionPolicyObject->permissionsFor('Operation', 'Manager'), true), 'A role without inspection write must not approve registrations.');
rolePolicyAssert($productionPolicyObject->permissionsFor('AdminIT', 'Manager') === $expectedProductionPolicy['AdminIT'], 'AdminIT approve must not be duplicated.');
rolePolicyAssert($productionPolicyObject->permissionsFor('Maintenance', 'Staff') === $expectedProductionPolicy['Maintenance'], 'Position must not change other permissions.');
foreach (['Safety ', 'safety', 'Unknown Role', ''] as $role) {
    rolePolicyAssert(!$productionPolicyObject->allows($role, Permission::DRIVER_READ), 'Noncanonical or unapproved role obtained driver.read.');
    rolePolicyAssert($productionPolicyObject->permissionsForRole($role) === [], 'Unauthorized role received effective permissions.');
}
foreach (['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'] as $role) {
    foreach ([Permission::SAFEOP_LOGIN, Permission::DRIVER_SEARCH] as $permission) {
        rolePolicyAssert(!$productionPolicyObject->allows($role, $permission), 'Read permissions implicitly granted an unrelated permission.');
    }
}
foreach (['Unknown Role', 'AdminIT-preview', 'Safety ', 'safety'] as $role) {
    rolePolicyAssert(!$productionPolicyObject->allows($role, Permission::VEHICLE_READ), 'Unapproved/client-preview role obtained vehicle.read.');
}
rolePolicyAssert($repositoryEntriesBeforeConfig === scandir(dirname(__DIR__)), 'Production configuration created a runtime file.');
rolePolicyAssert($initialComposerAutoloadLoaded === false, 'Test process began with Composer autoload already loaded.');
rolePolicyAssert(!class_exists('Composer\\Autoload\\ClassLoader', false), 'Policy loading required Composer autoload.');
rolePolicyAssert($initialDotenvLoaded === false, 'Test process began with Dotenv already loaded.');
rolePolicyAssert(!class_exists('Dotenv\\Dotenv', false), 'Policy loading required Dotenv/bootstrap.');
rolePolicyAssert($initialDatabaseClassLoaded === false && !class_exists('Database', false), 'Policy loading required the database layer.');
rolePolicyAssert($initialErpClientClassLoaded === false && !class_exists('ErpApiClient', false), 'Policy loading required ERP integration.');
rolePolicyAssert($initialAuthConfigClassLoaded === false && !class_exists('AuthConfig', false), 'Policy loading required application authentication bootstrap.');
rolePolicyAssert($initialCoreResponseFunctionLoaded === false && !function_exists('sendResponse'), 'Policy loading required application core bootstrap.');

rolePolicyAssert(session_status() === $initialSessionStatus, 'Session status changed during policy tests.');
rolePolicyAssert(session_id() === $initialSessionId, 'Session ID changed during policy tests.');
rolePolicyAssert(($_SESSION ?? null) === $initialSessionData, 'Session data changed during policy tests.');
rolePolicyAssert($repositoryEntriesBefore === scandir(dirname(__DIR__)), 'Policy tests created a runtime file.');

echo "RoleAuthorizationPolicy tests passed.\n";
