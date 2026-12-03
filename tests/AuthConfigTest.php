<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

function authConfigAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function authConfigReject(callable $call, string $key): void
{
    try {
        $call();
    } catch (InvalidArgumentException $exception) {
        authConfigAssert(str_contains($exception->getMessage(), $key), 'Wrong auth configuration error.');
        return;
    }
    throw new RuntimeException('Invalid auth configuration was accepted.');
}

$originalEnvironment = $_ENV;
$originalServer = $_SERVER;
try {
    $_SERVER['HTTPS'] = 'off';
    $_ENV = array_merge($originalEnvironment, [
        'APP_ENV' => 'production',
        'SESSION_NAME' => 'SAFEOP_TEST',
        'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'SAFEOP_PROFILE_TEST',
        'AUTH_SESSION_IDLE_TIMEOUT' => '1800',
        'AUTH_SESSION_ABSOLUTE_TIMEOUT' => '3600',
        'AUTH_PREAUTH_TIMEOUT' => '300',
        'AUTH_COOKIE_PATH' => '/',
        'AUTH_COOKIE_DOMAIN' => '',
        'AUTH_COOKIE_SAMESITE' => 'Lax',
        'AUTH_COOKIE_SECURE' => 'auto',
        'AUTH_CSRF_HEADER' => 'X-CSRF-Token',
    ]);

    authConfigAssert(AuthConfig::sessionName() === 'SAFEOP_TEST', 'Session name mismatch.');
    authConfigAssert(AuthConfig::localProfileSessionName() === 'SAFEOP_PROFILE_TEST', 'Local profile session name mismatch.');
    authConfigAssert(AuthConfig::sessionIdleTimeout() === 1800, 'Idle timeout mismatch.');
    authConfigAssert(AuthConfig::sessionAbsoluteTimeout() === 3600, 'Absolute timeout mismatch.');
    authConfigAssert(AuthConfig::preAuthTimeout() === 300, 'Pre-auth timeout mismatch.');
    authConfigAssert(AuthConfig::cookieOptions()['secure'] === true, 'Production cookie was not Secure.');

    $_ENV['AUTH_COOKIE_SECURE'] = 'false';
    authConfigReject(static fn() => AuthConfig::cookieOptions(), 'Insecure cookie');
    $_ENV['AUTH_COOKIE_SECURE'] = 'auto';

    $_ENV['AUTH_SESSION_IDLE_TIMEOUT'] = '0';
    authConfigAssert(AuthConfig::sessionIdleTimeout() === 0, 'Zero must disable idle expiration.');
    $_ENV['AUTH_SESSION_ABSOLUTE_TIMEOUT'] = '604800';
    $_ENV['AUTH_PREAUTH_TIMEOUT'] = '300';
    $_ENV['APP_ENV'] = 'local';
    authConfigAssert(AuthConfig::sessionAbsoluteTimeout() === 604800, 'Local absolute timeout mismatch.');
    authConfigAssert(AuthConfig::preAuthTimeout() === 300, 'Local pre-auth timeout mismatch.');
    authConfigAssert(AuthConfig::sessionGcMaxLifetime() === 604800, 'Local PHP GC lifetime mismatch.');
    $_ENV['APP_ENV'] = 'production';
    $_ENV['AUTH_SESSION_ABSOLUTE_TIMEOUT'] = '43200';
    authConfigAssert(AuthConfig::sessionAbsoluteTimeout() === 43200, 'Production absolute timeout mismatch.');
    authConfigAssert(AuthConfig::sessionGcMaxLifetime() === 43200, 'Production PHP GC lifetime mismatch.');

    foreach (['-1', '90000', 'bad', '01'] as $invalidTimeout) {
        $_ENV['AUTH_SESSION_IDLE_TIMEOUT'] = $invalidTimeout;
        authConfigReject(static fn() => AuthConfig::sessionIdleTimeout(), 'AUTH_SESSION_IDLE_TIMEOUT');
    }
    $_ENV['AUTH_SESSION_IDLE_TIMEOUT'] = '1800';
    $_ENV['AUTH_SESSION_ABSOLUTE_TIMEOUT'] = '3600';
    $_ENV['AUTH_PREAUTH_TIMEOUT'] = '300';

    $_ENV['SESSION_NAME'] = 'bad name';
    authConfigReject(static fn() => AuthConfig::sessionName(), 'SESSION_NAME');
    $_ENV['SESSION_NAME'] = 'SAFEOP_TEST';
    $_ENV['AUTH_LOCAL_PROFILE_SESSION_NAME'] = 'SAFEOP_TEST';
    authConfigReject(static fn() => AuthConfig::localProfileSessionName(), 'AUTH_LOCAL_PROFILE_SESSION_NAME');
    $_ENV['AUTH_LOCAL_PROFILE_SESSION_NAME'] = 'SAFEOP_PROFILE_TEST';

    $_ENV['AUTH_COOKIE_SAMESITE'] = 'invalid';
    authConfigReject(static fn() => AuthConfig::cookieOptions(), 'AUTH_COOKIE_SAMESITE');
    $_ENV['AUTH_COOKIE_SAMESITE'] = 'Lax';
    $_ENV['AUTH_COOKIE_PATH'] = '/safe;path';
    authConfigReject(static fn() => AuthConfig::cookieOptions(), 'AUTH_COOKIE_PATH');
    $_ENV['AUTH_COOKIE_PATH'] = '/';

    $_ENV['APP_ENV'] = 'local';
    $_ENV['AUTH_COOKIE_SECURE'] = 'false';
    authConfigAssert(AuthConfig::cookieOptions()['secure'] === false, 'Explicit local HTTP cookie mode changed.');
    $_ENV['AUTH_COOKIE_SAMESITE'] = 'None';
    authConfigAssert(AuthConfig::cookieOptions()['secure'] === true, 'SameSite=None did not force Secure.');

    $_ENV['AUTH_SESSION_IDLE_TIMEOUT'] = '0';
    $_ENV['AUTH_SESSION_ABSOLUTE_TIMEOUT'] = '604800';
    $_ENV['AUTH_PREAUTH_TIMEOUT'] = '300';
    session_save_path(sys_get_temp_dir());
    AuthConfig::startSession();
    authConfigAssert((int) ini_get('session.gc_maxlifetime') === 604800, 'PHP session.gc_maxlifetime did not use the absolute lifetime.');
    $_SESSION = [];
    session_destroy();
} finally {
    $_ENV = $originalEnvironment;
    $_SERVER = $originalServer;
}

echo "AuthConfig tests passed.\n";
