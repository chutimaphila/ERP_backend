<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/AuthSession.php';
require_once __DIR__ . '/VerifiedMicrosoftIdentity.php';

/** Short-lived Microsoft profile-only session. It is not an ERP-authenticated session. */
final class LocalMicrosoftProfileSession
{
    private const KEY = 'local_microsoft_profile';

    public static function establish(VerifiedMicrosoftIdentity $identity, ?int $now = null): void
    {
        AuthConfig::startLocalProfileSession();
        $now ??= time();
        $preAuth = $_SESSION['auth_preauth'] ?? null;
        $preAuthValid = is_array($preAuth) &&
            is_int($preAuth['consumed_at'] ?? null) &&
            is_int($preAuth['expires_at'] ?? null) &&
            $preAuth['consumed_at'] <= $now &&
            $preAuth['expires_at'] > $now;
        if (!$preAuthValid) {
            throw new LogicException('A consumed, unexpired authentication challenge is required.');
        }
        $erpUser = AuthSession::authenticatedUser($now);
        self::assertNoErpAuthenticatedUser($erpUser);

        $email = $identity->email();
        $oid = trim($identity->objectId());
        $tenant = trim($identity->tenantId());
        if (
            !is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false ||
            $oid === '' || $tenant === ''
        ) {
            throw new InvalidArgumentException('Verified profile identity is incomplete.');
        }
        if (!@session_regenerate_id(true)) {
            throw new RuntimeException('Unable to renew Microsoft profile session.');
        }

        $_SESSION = [self::KEY => [
            'state' => 'authenticated',
            'email' => strtolower(trim($email)),
            'oid' => $oid,
            'tenant' => $tenant,
            'csrf_token' => AuthSession::generateCsrfToken(),
            'authenticated_at' => $now,
            'last_activity_at' => $now,
            'absolute_expires_at' => $now + AuthConfig::sessionAbsoluteTimeout(),
        ]];
        $_SESSION[self::KEY]['idle_expires_at'] = AuthConfig::sessionIdleExpiresAt(
            $now,
            $_SESSION[self::KEY]['absolute_expires_at']
        );
    }

    /** @internal Keep ERP/profile separation testable without fabricating an ERP session. */
    public static function assertNoErpAuthenticatedUser(?array $erpUser): void
    {
        if ($erpUser !== null) {
            throw new LogicException('An ERP-authenticated session already exists.');
        }
    }

    /** Remove a previous profile before a new Microsoft account sign-in begins. */
    public static function clearForNewSignIn(): void
    {
        AuthConfig::startLocalProfileSession();
        unset($_SESSION[self::KEY]);
    }

    /** Idempotently invalidate this profile session while preserving other session data. */
    public static function logout(): void
    {
        AuthConfig::startLocalProfileSession();
        $hadProfile = array_key_exists(self::KEY, $_SESSION);
        unset($_SESSION[self::KEY]);

        if ($hadProfile && !@session_regenerate_id(true)) {
            throw new RuntimeException('Unable to invalidate Microsoft profile session.');
        }
        if ($_SESSION !== []) {
            return;
        }

        $cookieOptions = session_get_cookie_params();
        unset($cookieOptions['lifetime']);
        $cookieOptions['expires'] = time() - 42000;
        if (!headers_sent()) {
            setcookie(session_name(), '', $cookieOptions);
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE && !session_destroy()) {
            throw new RuntimeException('Unable to destroy Microsoft profile session.');
        }
    }

    /** @return array{email:string, oid:string, tenant:string}|null */
    public static function identity(?int $now = null): ?array
    {
        AuthConfig::startLocalProfileSession();
        $now ??= time();
        $session = $_SESSION[self::KEY] ?? null;
        if (!is_array($session)) return null;

        $email = $session['email'] ?? null;
        $oid = $session['oid'] ?? null;
        $tenant = $session['tenant'] ?? null;
        $authenticatedAt = $session['authenticated_at'] ?? null;
        $lastActivityAt = $session['last_activity_at'] ?? null;
        $idleExpiresAt = $session['idle_expires_at'] ?? null;
        $absoluteExpiresAt = $session['absolute_expires_at'] ?? null;
        if (
            ($session['state'] ?? null) !== 'authenticated' ||
            !is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false ||
            !is_string($oid) || $oid === '' || !is_string($tenant) || $tenant === '' ||
            !is_int($authenticatedAt) || !is_int($lastActivityAt) ||
            !is_int($idleExpiresAt) || !is_int($absoluteExpiresAt)
        ) {
            unset($_SESSION[self::KEY]);
            return null;
        }

        $idleTimeout = AuthConfig::sessionIdleTimeout();
        $expired =
            $absoluteExpiresAt <= $now ||
            $authenticatedAt + AuthConfig::sessionAbsoluteTimeout() <= $now;
        if ($idleTimeout > 0) {
            $expired = $expired ||
                $idleExpiresAt <= $now ||
                $lastActivityAt + $idleTimeout <= $now;
        }
        if ($authenticatedAt > $now || $lastActivityAt > $now || $expired) {
            unset($_SESSION[self::KEY]);
            return null;
        }

        $_SESSION[self::KEY]['last_activity_at'] = $now;
        $_SESSION[self::KEY]['idle_expires_at'] = AuthConfig::sessionIdleExpiresAt(
            $now,
            $absoluteExpiresAt
        );
        return ['email' => $email, 'oid' => $oid, 'tenant' => $tenant];
    }

    public static function csrfToken(): ?string
    {
        $identity = self::identity();
        $token = $_SESSION[self::KEY]['csrf_token'] ?? null;
        return $identity !== null && is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1
            ? $token
            : null;
    }

    public static function verifyCsrfToken(?string $submittedToken): bool
    {
        $storedToken = self::csrfToken();
        return $storedToken !== null && is_string($submittedToken) && $submittedToken !== '' && hash_equals($storedToken, $submittedToken);
    }
}
