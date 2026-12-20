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
$permissionsPosition = strpos($source, '$profile[\'permissions\'] = $rolePolicy->permissionsFor($profile[\'role\'], $profile[\'posit\'] ?? null);');
$responsePosition = strpos($source, 'sendResponse(200, \'success\', \'Account profile retrieved successfully.\', $profile);');
localProfilePermissionsAssert(
    $lookupPosition !== false && $permissionsPosition !== false && $responsePosition !== false &&
    $lookupPosition < $permissionsPosition && $permissionsPosition < $responsePosition,
    'Local profile permissions must be calculated from Backend policy before the response.'
);

$exchangeSource = file_get_contents(__DIR__ . '/../auth/microsoft-profile-exchange.php');
localProfilePermissionsAssert(is_string($exchangeSource), 'Microsoft profile exchange endpoint source is missing.');
$exchangePolicyPosition = strpos($exchangeSource, 'RoleAuthorizationPolicy::fromArray');
$exchangePermissionsPosition = strpos($exchangeSource, '$profile[\'permissions\'] = $rolePolicy->permissionsFor(');
$exchangeResponsePosition = strpos($exchangeSource, 'sendResponse(200, \'success\', \'Account profile retrieved successfully.\', $profile);');
localProfilePermissionsAssert(
    $exchangePolicyPosition !== false && $exchangePermissionsPosition !== false &&
    $exchangeResponsePosition !== false &&
    $exchangePolicyPosition < $exchangePermissionsPosition &&
    $exchangePermissionsPosition < $exchangeResponsePosition,
    'Local profile exchange must return Backend-calculated permissions from the same role policy.'
);

$policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
foreach (['Account', 'Operation', 'Marketing', 'Maintenance', 'Admin', 'AdminHR', 'Managing Director', 'Safety', 'AdminIT'] as $role) {
    localProfilePermissionsAssert(
        $policy->allows($role, Permission::DRIVER_READ) &&
        $policy->allows($role, Permission::DRIVER_EXPORT) &&
        $policy->allows($role, Permission::VEHICLE_READ) &&
        $policy->allows($role, Permission::DRIVER_SENSITIVE_READ) === in_array($role, ['Admin', 'AdminHR', 'AdminIT'], true),
        'Confirmed role did not receive the Backend-calculated privacy-aware permission set.'
    );
}
foreach (['Unknown Role'] as $role) {
    localProfilePermissionsAssert(
        $policy->permissionsForRole($role) === [],
        'Unauthorized role received a permission in the Local profile contract.'
    );
}

echo "Local profile permissions contract tests passed.\n";
