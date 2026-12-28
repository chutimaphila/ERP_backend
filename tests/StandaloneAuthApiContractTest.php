<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';

function standaloneContractAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$login = file_get_contents(__DIR__ . '/../auth/microsoft-login.php');
$challenge = file_get_contents(__DIR__ . '/../auth/challenge.php');
$profile = file_get_contents(__DIR__ . '/../account/profile.php');
$driverAuthorization = file_get_contents(__DIR__ . '/../middleware/require_driver_read_permission.php');
$resolver = file_get_contents(__DIR__ . '/../objects/StandalonePrincipalResolver.php');
$logout = file_get_contents(__DIR__ . '/../account/logout.php');
$routes = file_get_contents(__DIR__ . '/../config/api_routes.php');
foreach ([$login, $challenge, $profile, $driverAuthorization, $resolver, $logout, $routes] as $source) {
    standaloneContractAssert(is_string($source), 'Authentication API source or routing file is missing.');
}
standaloneContractAssert(str_contains($routes, "'/api/auth/microsoft-login'"), 'Standalone login route is not registered.');
standaloneContractAssert(str_contains($login, 'MicrosoftIdTokenValidator') || str_contains($login, 'createTokenValidator'), 'Login does not use the trusted Microsoft validator.');
standaloneContractAssert(str_contains($login, 'StandaloneAuthConfig::createEligibilityPolicy()'), 'Production login does not use the shared fail-closed eligibility policy.');
standaloneContractAssert(str_contains($challenge, 'AuthSession::createPreAuthNonce()'), 'Challenge does not create a server-bound nonce.');
standaloneContractAssert(str_contains($resolver, 'AuthSession::authenticationType()'), 'Profile restore does not use the validated application session type.');
standaloneContractAssert(str_contains($resolver, 'findForStandaloneSessionIdentity'), 'Reusable session resolver does not recheck the current ERP mapping.');
standaloneContractAssert(str_contains($profile, 'StandaloneAuthConfig::createEligibilityPolicy()'), 'Profile restore does not re-evaluate the shared eligibility policy.');
standaloneContractAssert(str_contains($driverAuthorization, 'StandaloneAuthConfig::createEligibilityPolicy()'), 'Protected Driver requests do not use the shared eligibility policy.');
standaloneContractAssert(str_contains($profile, '$rolePolicy->permissionsFor($principal->role(), $principal->posit()),'), 'Profile response does not expose Backend-calculated effective permissions.');
standaloneContractAssert(str_contains($logout, 'AuthSession::verifyCsrfToken'), 'Standalone logout does not validate CSRF.');
standaloneContractAssert(str_contains($logout, "AuthSession::authenticationType() !== 'standalone'"), 'Standalone logout could destroy an upstream ERP session.');

echo "Standalone authentication API contract tests passed.\n";
