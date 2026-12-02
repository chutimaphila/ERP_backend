<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/Permission.php';
require_once __DIR__ . '/../objects/RoleAuthorizationPolicy.php';

function localProfilePermissionsAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$source = file_get_contents(__DIR__ . '/../account/profile.php');
localProfilePermissionsAssert(is_string($source), 'Account profile endpoint source is missing.');
$lookupPosition = strpos($source, '->findForTrustedIdentity(');
$permissionsPosition = strpos($source, '$profile[\'permissions\'] = $rolePolicy->permissionsForRole($profile[\'role\']);');
$responsePosition = strpos($source, 'sendResponse(200, \'success\', \'Account profile retrieved successfully.\', $profile);');
localProfilePermissionsAssert(
    $lookupPosition !== false && $permissionsPosition !== false && $responsePosition !== false &&
    $lookupPosition < $permissionsPosition && $permissionsPosition < $responsePosition,
    'Local profile permissions must be calculated from Backend policy before the response.'
);

$exchangeSource = file_get_contents(__DIR__ . '/../auth/microsoft-profile-exchange.php');
localProfilePermissionsAssert(is_string($exchangeSource), 'Microsoft profile exchange endpoint source is missing.');
$exchangePolicyPosition = strpos($exchangeSource, 'RoleAuthorizationPolicy::fromArray');
$exchangePermissionsPosition = strpos($exchangeSource, '$profile[\'permissions\'] = $rolePolicy->permissionsForRole');
$exchangeResponsePosition = strpos($exchangeSource, 'sendResponse(200, \'success\', \'Account profile retrieved successfully.\', $profile);');
localProfilePermissionsAssert(
    $exchangePolicyPosition !== false && $exchangePermissionsPosition !== false &&
    $exchangeResponsePosition !== false &&
    $exchangePolicyPosition < $exchangePermissionsPosition &&
    $exchangePermissionsPosition < $exchangeResponsePosition,
    'Local profile exchange must return Backend-calculated permissions from the same role policy.'
);

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach (['AdminIT', 'Admin'] as $role) {
    localProfilePermissionsAssert(
        $policy->permissionsForRole($role) === [Permission::DRIVER_READ, Permission::VEHICLE_READ],
        'Confirmed role did not receive its Backend-calculated permissions.'
    );
}
localProfilePermissionsAssert(
    $policy->permissionsForRole('Safety') === [Permission::DRIVER_READ],
    'Safety profile permissions changed.'
);
localProfilePermissionsAssert(
    $policy->permissionsForRole('Maintenance') === [Permission::VEHICLE_READ],
    'Maintenance did not receive vehicle.read.'
);
foreach (['AdminHR', 'Operation', 'Account', 'Unknown Role'] as $role) {
    localProfilePermissionsAssert(
        $policy->permissionsForRole($role) === [],
        'Unauthorized role received a permission in the Local profile contract.'
    );
}

echo "Local profile permissions contract tests passed.\n";
