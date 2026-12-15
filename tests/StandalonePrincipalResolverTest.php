<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';
require_once __DIR__ . '/../objects/DriverFieldPolicy.php';
require_once __DIR__ . '/../objects/DriverFileAccessPolicy.php';

function principalResolverAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class ResolverEligibilityFixture implements ErpAccountEligibilityPolicy
{
    private bool $eligible;
    public function __construct(bool $eligible) { $this->eligible = $eligible; }
    public function isEligible(ErpUserPrincipal $principal): bool { return $this->eligible; }
}

function resolverPrincipal(string $role, string $userId = '42'): ErpUserPrincipal
{
    return new ErpUserPrincipal(
        $userId,
        $role,
        '11111111-2222-4333-8444-555555555555',
        'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
        'Synthetic ERP User',
        'Staff'
    );
}

$trustedFixtureIdentity = [
    'tenant_id' => '11111111-2222-4333-8444-555555555555',
    'object_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
];

function resolverFixture(
    ?string $authType = 'standalone',
    ?array $identity = ['tenant_id' => '11111111-2222-4333-8444-555555555555', 'object_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'],
    ?callable $lookup = null,
    ?ErpAccountEligibilityPolicy $eligibility = null,
    ?callable $refresh = null,
    ?array &$events = null,
    ?bool &$invalidated = null
): StandalonePrincipalResolver {
    $events ??= [];
    $invalidated = false;
    return new StandalonePrincipalResolver(
        '11111111-2222-4333-8444-555555555555',
        static function () use (&$events, $authType): ?string { $events[] = 'session'; return $authType; },
        static function () use (&$events, $identity): ?array { $events[] = 'identity'; return $identity; },
        static function (string $tenant, string $object) use (&$events, $lookup): ErpUserPrincipal {
            $events[] = 'lookup';
            principalResolverAssert($tenant === '11111111-2222-4333-8444-555555555555', 'Lookup tenant did not come from the trusted session.');
            principalResolverAssert($object === 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'Lookup object ID did not come from the trusted session.');
            return $lookup === null ? resolverPrincipal('Safety') : $lookup($tenant, $object);
        },
        $eligibility ?? new ResolverEligibilityFixture(true),
        static function (ErpUserPrincipal $principal) use (&$events, $refresh): bool {
            $events[] = 'refresh';
            return $refresh === null ? true : $refresh($principal);
        },
        static function () use (&$events, &$invalidated): void { $events[] = 'invalidate'; $invalidated = true; }
    );
}

$events = [];
$invalidated = false;
$safety = resolverFixture(
    'standalone',
    ['tenant_id' => '11111111-2222-4333-8444-555555555555', 'object_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'],
    null,
    null,
    null,
    $events,
    $invalidated
)->resolve();
principalResolverAssert($safety->role() === 'Safety', 'Current ERP role was not returned.');
principalResolverAssert($events === ['session', 'identity', 'lookup', 'refresh'] && !$invalidated, 'Identity refresh sequence changed or invalidated a valid session.');

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
principalResolverAssert($policy->allows($safety->role(), Permission::DRIVER_READ), 'Safety did not pass the protected permission check.');
$officeRoles = ['Admin', 'AdminHR', 'AdminIT', 'Safety', 'Account', 'Operation', 'Marketing', 'Maintenance', 'Managing Director'];
$restrictedFields = [
    'ID', 'RFID', 'BDATE', 'IDENNO', 'IDCARD_EXP', 'ADDRESS', 'DISTRICTS', 'AMPHURES', 'PROVINCES', 'ZIPCODE',
    'IDCARD_NAME', 'DRIVINGLICENSE_NAME', 'HEALTHCHECKUP_NAME', 'CRIMINALRECORD_NAME',
];
$syntheticDriver = [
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
$restrictedFileKinds = ['healthcheck', 'criminalrecord', 'drivinglicense', 'idcard'];

// Principal-resolution and authorization-policy integration: synthetic callback identities,
// with production policy and projection implementations left intact.
foreach ($officeRoles as $role) {
    $resolved = resolverFixture(
        'standalone',
        $trustedFixtureIdentity,
        static function () use ($role) { return resolverPrincipal($role); }
    )->resolve();
    principalResolverAssert($resolved->role() === $role, 'Resolver did not return current office role: ' . $role);
    $permissions = $policy->permissionsForRole($resolved->role());
    $isSensitive = in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true);
    principalResolverAssert($policy->allows($role, Permission::DRIVER_READ), $role . ' was denied driver.read.');
    principalResolverAssert($policy->allows($role, Permission::DRIVER_EXPORT), $role . ' was denied driver.export.');
    principalResolverAssert($policy->allows($role, Permission::DRIVER_SENSITIVE_READ) === $isSensitive, $role . ' has incorrect sensitive permission.');

    $list = DriverFieldPolicy::toApiResponse($syntheticDriver, $permissions);
    $detail = DriverFieldPolicy::toDetailApiResponse($syntheticDriver, $permissions);
    foreach ($restrictedFields as $field) {
        principalResolverAssert(array_key_exists($field, $list) === $isSensitive, $role . ' field projection mismatch for ' . $field . '.');
        principalResolverAssert(array_key_exists($field, $detail) === $isSensitive, $role . ' detail projection mismatch for ' . $field . '.');
    }
    foreach (['BANK_OWNER', 'BANK_ACCOUNT', 'BANK_NAME'] as $field) {
        $bankAllowed = in_array($role, ['Account', 'Admin', 'AdminHR', 'AdminIT'], true);
        principalResolverAssert(array_key_exists($field, $list) === $bankAllowed, $role . ' bank list projection mismatch.');
        principalResolverAssert(array_key_exists($field, $detail) === $bankAllowed, $role . ' bank detail projection mismatch.');
    }
    principalResolverAssert(array_key_exists('documents', $detail) === $isSensitive, $role . ' document metadata projection mismatch.');
    foreach (['DRIVER_LC_NO', 'DRIVER_LC_TYPE', 'DRIVER_LC_EXP', 'HEALTHCHECKUP_DATE'] as $field) {
        principalResolverAssert(array_key_exists($field, $list), $role . ' lost general field ' . $field . '.');
    }
    principalResolverAssert(
        $policy->allows($role, DriverFileAccessPolicy::requiredPermission('profile')),
        $role . ' was denied general profile image access.'
    );
    foreach ($restrictedFileKinds as $fileKind) {
        principalResolverAssert(
            $policy->allows($role, DriverFileAccessPolicy::requiredPermission($fileKind)) === $isSensitive,
            $role . ' has incorrect restricted file access for ' . $fileKind . '.'
        );
    }
}

// Resolve the same identity twice and recalculate policy from the newly looked-up principal.
$currentRole = 'Admin';
$roleLookupCount = 0;
$revocationResolver = resolverFixture(
    'standalone',
    $trustedFixtureIdentity,
    static function () use (&$currentRole, &$roleLookupCount) {
        $roleLookupCount++;
        return resolverPrincipal($currentRole);
    }
);
$firstPrincipal = $revocationResolver->resolve();
$firstPermissions = $policy->permissionsForRole($firstPrincipal->role());
principalResolverAssert($firstPrincipal->role() === 'Admin', 'Initial synthetic role was not Admin.');
principalResolverAssert($policy->allows('Admin', Permission::DRIVER_SENSITIVE_READ), 'Admin did not receive sensitive permission before revocation.');
principalResolverAssert(array_key_exists('IDENNO', DriverFieldPolicy::toApiResponse($syntheticDriver, $firstPermissions)), 'Admin sensitive field was not projected before revocation.');
principalResolverAssert($policy->allows('Admin', DriverFileAccessPolicy::requiredPermission('idcard')), 'Admin restricted file access was denied before revocation.');

$currentRole = 'Safety';
$secondPrincipal = $revocationResolver->resolve();
$secondPermissions = $policy->permissionsForRole($secondPrincipal->role());
$secondList = DriverFieldPolicy::toApiResponse($syntheticDriver, $secondPermissions);
principalResolverAssert($secondPrincipal->role() === 'Safety', 'Updated Safety role was not resolved.');
principalResolverAssert($roleLookupCount === 2, 'Role lookup was not repeated for the same identity.');
principalResolverAssert(!$policy->allows($secondPrincipal->role(), Permission::DRIVER_SENSITIVE_READ), 'Revoked sensitive permission remained granted.');
principalResolverAssert(!array_key_exists('IDENNO', $secondList), 'Revoked sensitive field remained projected.');
principalResolverAssert(!$policy->allows($secondPrincipal->role(), DriverFileAccessPolicy::requiredPermission('idcard')), 'Revoked restricted file access remained permitted.');
principalResolverAssert($policy->allows($secondPrincipal->role(), Permission::DRIVER_READ), 'Safety lost general driver read after role refresh.');
principalResolverAssert($policy->allows($secondPrincipal->role(), Permission::DRIVER_EXPORT), 'Safety lost export after role refresh.');

foreach ([null, '', 'unknown', 'safety', 'AdminIT-preview', "Safety\n", '123'] as $role) {
    foreach ([Permission::DRIVER_READ, Permission::DRIVER_EXPORT, Permission::DRIVER_SENSITIVE_READ] as $permission) {
        principalResolverAssert(!$policy->allows($role, $permission), 'Invalid or unknown role obtained ' . $permission . '.');
    }
    principalResolverAssert($policy->permissionsForRole($role) === [], 'Invalid or unknown role received a permission list.');
}

foreach ([null, 'upstream_erp'] as $type) {
    $events = [];
    $invalidated = false;
    try {
        resolverFixture($type, null, null, null, null, $events, $invalidated)->resolve();
        throw new RuntimeException('Missing or upstream session was accepted as standalone authentication.');
    } catch (StandaloneAuthenticationRequired $exception) {
        principalResolverAssert($events === ['session'] && !$invalidated, 'Non-standalone session was queried or invalidated.');
    }
}

try {
    resolverFixture(null)->resolve();
    throw new RuntimeException('Local profile identity was accepted as Production application authentication.');
} catch (StandaloneAuthenticationRequired $exception) {
}

foreach ([
    ['deleted', static function () { throw new AccountProfileNotFoundException(); }],
    ['duplicate', static function () { throw new AccountProfileAmbiguousException(); }],
] as [$case, $lookup]) {
    $events = [];
    $invalidated = false;
    try {
        resolverFixture('standalone', $trustedFixtureIdentity, $lookup, null, null, $events, $invalidated)->resolve();
        throw new RuntimeException($case . ' mapping was accepted.');
    } catch (StandaloneIdentityRejected $exception) {
        principalResolverAssert($invalidated && end($events) === 'invalidate', $case . ' mapping did not invalidate the session.');
    }
}

$events = [];
$invalidated = false;
try {
    resolverFixture(
        'standalone',
        $trustedFixtureIdentity,
        null,
        new ResolverEligibilityFixture(false),
        null,
        $events,
        $invalidated
    )->resolve();
    throw new RuntimeException('Ineligible ERP account was accepted.');
} catch (StandaloneAccountIneligible $exception) {
    principalResolverAssert($invalidated && end($events) === 'invalidate', 'Eligibility denial did not invalidate the session.');
}

$events = [];
$invalidated = false;
try {
    resolverFixture(
        'standalone',
        $trustedFixtureIdentity,
        static function () { throw new RuntimeException('synthetic database outage'); },
        null,
        null,
        $events,
        $invalidated
    )->resolve();
    throw new RuntimeException('Database failure was accepted.');
} catch (RuntimeException $exception) {
    principalResolverAssert($exception->getMessage() === 'synthetic database outage', 'Infrastructure failure was transformed unexpectedly.');
    principalResolverAssert(!$invalidated && !in_array('refresh', $events, true), 'Database failure refreshed or invalidated the session.');
}

$events = [];
$invalidated = false;
$changedSafetyToUnknown = resolverFixture(
    'standalone',
    $trustedFixtureIdentity,
    static function () { return resolverPrincipal('Unlisted Role'); },
    null,
    null,
    $events,
    $invalidated
)->resolve();
principalResolverAssert($changedSafetyToUnknown->role() === 'Unlisted Role', 'Current ERP role change was not refreshed.');
principalResolverAssert(!$policy->allows($changedSafetyToUnknown->role(), Permission::DRIVER_READ), 'A stale Safety role continued to authorize after ERP role changed to an unlisted role.');

$changedAdminItToUnknown = resolverFixture(
    'standalone',
    $trustedFixtureIdentity,
    static function () { return resolverPrincipal('Unlisted Role'); },
    null,
    static function () { return true; }
)->resolve();
principalResolverAssert(!$policy->allows($changedAdminItToUnknown->role(), Permission::DRIVER_READ), 'An authorized AdminIT session continued to authorize after its role changed to an unlisted role.');

$invalidUserMapping = resolverFixture(
    'standalone',
    $trustedFixtureIdentity,
    static function () { return resolverPrincipal('Safety', '99'); },
    null,
    static function () { return false; }
);
try {
    $invalidUserMapping->resolve();
    throw new RuntimeException('Changed ERP user mapping was accepted.');
} catch (StandaloneIdentityRejected $exception) {
}

$denyAllInvalidated = false;
$denyAllEvents = [];
try {
    resolverFixture(
        'standalone',
        $trustedFixtureIdentity,
        null,
        new DenyAllErpAccountEligibilityPolicy(),
        null,
        $denyAllEvents,
        $denyAllInvalidated
    )->resolve();
    throw new RuntimeException('Production DenyAll eligibility policy was bypassed.');
} catch (StandaloneAccountIneligible $exception) {
    principalResolverAssert($denyAllInvalidated, 'DenyAll eligibility did not revoke the session.');
}

$originalPolicyEnvironment = $_ENV;
try {
    $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = 'mapped_user';
    $mappedNonDriver = resolverFixture(
        'standalone',
        $trustedFixtureIdentity,
        static function () { return resolverPrincipal('Managing Director'); },
        StandaloneAuthConfig::createEligibilityPolicy()
    )->resolve();
    principalResolverAssert($mappedNonDriver->role() === 'Managing Director', 'Mapped-user policy rejected a non-driver role.');

    $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = 'deny_all';
    $revokedByPolicyChange = false;
    $revokedByPolicyEvents = [];
    try {
        resolverFixture(
            'standalone',
            $trustedFixtureIdentity,
            static function () { return resolverPrincipal('Managing Director'); },
            StandaloneAuthConfig::createEligibilityPolicy(),
            null,
            $revokedByPolicyEvents,
            $revokedByPolicyChange
        )->resolve();
        throw new RuntimeException('Existing mapped-user session survived a switch to deny_all.');
    } catch (StandaloneAccountIneligible $exception) {
        principalResolverAssert($revokedByPolicyChange, 'Switching policy to deny_all did not revoke the session.');
    }
} finally {
    $_ENV = $originalPolicyEnvironment;
}

echo "Standalone principal resolver tests passed.\n";
