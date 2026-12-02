<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/StandalonePrincipalResolver.php';
require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function principalResolverAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class ResolverEligibilityFixture implements ErpAccountEligibilityPolicy
{
    public function __construct(private bool $eligible) {}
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
$safety = resolverFixture(events: $events, invalidated: $invalidated)->resolve();
principalResolverAssert($safety->role() === 'Safety', 'Current ERP role was not returned.');
principalResolverAssert($events === ['session', 'identity', 'lookup', 'refresh'] && !$invalidated, 'Identity refresh sequence changed or invalidated a valid session.');

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
principalResolverAssert($policy->allows($safety->role(), Permission::DRIVER_READ), 'Safety did not pass the protected permission check.');
principalResolverAssert($policy->allows('AdminIT', Permission::DRIVER_READ), 'AdminIT did not pass the protected permission check.');
principalResolverAssert($policy->allows('Admin', Permission::DRIVER_READ), 'Admin did not pass the protected permission check.');
foreach (['AdminHR', 'Operation', 'Account', 'Marketing', 'Maintenance', 'Managing Director', 'unknown', 'safety'] as $role) {
    principalResolverAssert(!$policy->allows($role, Permission::DRIVER_READ), 'Non-authorized role obtained access: ' . $role);
}

foreach ([null, 'upstream_erp'] as $type) {
    $events = [];
    $invalidated = false;
    try {
        resolverFixture(authType: $type, events: $events, invalidated: $invalidated)->resolve();
        throw new RuntimeException('Missing or upstream session was accepted as standalone authentication.');
    } catch (StandaloneAuthenticationRequired) {
        principalResolverAssert($events === ['session'] && !$invalidated, 'Non-standalone session was queried or invalidated.');
    }
}

try {
    resolverFixture(authType: null)->resolve();
    throw new RuntimeException('Local profile identity was accepted as Production application authentication.');
} catch (StandaloneAuthenticationRequired) {
}

foreach ([
    ['deleted', static fn() => throw new AccountProfileNotFoundException()],
    ['duplicate', static fn() => throw new AccountProfileAmbiguousException()],
] as [$case, $lookup]) {
    $events = [];
    $invalidated = false;
    try {
        resolverFixture(lookup: $lookup, events: $events, invalidated: $invalidated)->resolve();
        throw new RuntimeException($case . ' mapping was accepted.');
    } catch (StandaloneIdentityRejected) {
        principalResolverAssert($invalidated && end($events) === 'invalidate', $case . ' mapping did not invalidate the session.');
    }
}

$events = [];
$invalidated = false;
try {
    resolverFixture(
        eligibility: new ResolverEligibilityFixture(false),
        events: $events,
        invalidated: $invalidated
    )->resolve();
    throw new RuntimeException('Ineligible ERP account was accepted.');
} catch (StandaloneAccountIneligible) {
    principalResolverAssert($invalidated && end($events) === 'invalidate', 'Eligibility denial did not invalidate the session.');
}

$events = [];
$invalidated = false;
try {
    resolverFixture(
        lookup: static fn() => throw new RuntimeException('synthetic database outage'),
        events: $events,
        invalidated: $invalidated
    )->resolve();
    throw new RuntimeException('Database failure was accepted.');
} catch (RuntimeException $exception) {
    principalResolverAssert($exception->getMessage() === 'synthetic database outage', 'Infrastructure failure was transformed unexpectedly.');
    principalResolverAssert(!$invalidated && !in_array('refresh', $events, true), 'Database failure refreshed or invalidated the session.');
}

$events = [];
$invalidated = false;
$changedSafetyToOperation = resolverFixture(
    lookup: static fn() => resolverPrincipal('Operation'),
    events: $events,
    invalidated: $invalidated
)->resolve();
principalResolverAssert($changedSafetyToOperation->role() === 'Operation', 'Current ERP role change was not refreshed.');
principalResolverAssert(!$policy->allows($changedSafetyToOperation->role(), Permission::DRIVER_READ), 'A stale Safety role continued to authorize after ERP role change.');

$changedAdminItToOperation = resolverFixture(
    lookup: static fn() => resolverPrincipal('Operation'),
    refresh: static fn() => true
)->resolve();
principalResolverAssert(!$policy->allows($changedAdminItToOperation->role(), Permission::DRIVER_READ), 'An authorized AdminIT session continued to authorize after its role changed to Operation.');

$invalidUserMapping = resolverFixture(
    lookup: static fn() => resolverPrincipal('Safety', '99'),
    refresh: static fn() => false
);
try {
    $invalidUserMapping->resolve();
    throw new RuntimeException('Changed ERP user mapping was accepted.');
} catch (StandaloneIdentityRejected) {
}

$denyAllInvalidated = false;
try {
    resolverFixture(
        eligibility: new DenyAllErpAccountEligibilityPolicy(),
        invalidated: $denyAllInvalidated
    )->resolve();
    throw new RuntimeException('Production DenyAll eligibility policy was bypassed.');
} catch (StandaloneAccountIneligible) {
    principalResolverAssert($denyAllInvalidated, 'DenyAll eligibility did not revoke the session.');
}

$originalPolicyEnvironment = $_ENV;
try {
    $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = 'mapped_user';
    $mappedNonDriver = resolverFixture(
        lookup: static fn() => resolverPrincipal('Managing Director'),
        eligibility: StandaloneAuthConfig::createEligibilityPolicy()
    )->resolve();
    principalResolverAssert($mappedNonDriver->role() === 'Managing Director', 'Mapped-user policy rejected a non-driver role.');

    $_ENV['ERP_ACCOUNT_ELIGIBILITY_POLICY'] = 'deny_all';
    $revokedByPolicyChange = false;
    try {
        resolverFixture(
            lookup: static fn() => resolverPrincipal('Managing Director'),
            eligibility: StandaloneAuthConfig::createEligibilityPolicy(),
            invalidated: $revokedByPolicyChange
        )->resolve();
        throw new RuntimeException('Existing mapped-user session survived a switch to deny_all.');
    } catch (StandaloneAccountIneligible) {
        principalResolverAssert($revokedByPolicyChange, 'Switching policy to deny_all did not revoke the session.');
    }
} finally {
    $_ENV = $originalPolicyEnvironment;
}

echo "Standalone principal resolver tests passed.\n";
