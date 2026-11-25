<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

/**
 * Server-side PHP session helpers for the authentication foundation.
 *
 * Callers must pass only identity and role values obtained from trusted,
 * server-validated Microsoft and ERP responses.
 */
final class AuthSession
{
    private const PREAUTH_KEY = 'auth_preauth';
    private const AUTH_KEY = 'auth';
    private const NONCE_BYTES = 32;
    private const CSRF_BYTES = 32;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent()) {
            throw new RuntimeException('Session cannot start after response output.');
        }

        session_name(AuthConfig::sessionName());
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) AuthConfig::sessionGcMaxLifetime());
        if (ini_get('session.use_cookies') !== '1') {
            throw new RuntimeException('Session cookies are not enabled.');
        }

        if (!session_set_cookie_params(AuthConfig::cookieOptions())) {
            throw new RuntimeException('Unable to configure authentication cookie.');
        }

        if (!@session_start()) {
            throw new RuntimeException('Unable to start authentication session.');
        }
    }

    /** Create and return a one-time nonce for the current pre-auth session. */
    public static function createPreAuthNonce(?int $now = null): string
    {
        self::start();
        $now = $now ?? time();

        if (isset($_SESSION[self::AUTH_KEY])) {
            if (self::authenticatedUser($now) !== null) {
                throw new LogicException('An authenticated session already exists.');
            }

            self::start();
        }

        if (!@session_regenerate_id(true)) {
            throw new RuntimeException('Unable to renew pre-authentication session.');
        }

        $nonce = bin2hex(random_bytes(self::NONCE_BYTES));
        $_SESSION[self::PREAUTH_KEY] = [
            'nonce_hash' => hash('sha256', $nonce),
            'created_at' => $now,
            'expires_at' => $now + AuthConfig::preAuthTimeout()
        ];

        return $nonce;
    }

    public static function isPreAuthSessionValid(?int $now = null): bool
    {
        self::start();
        $now = $now ?? time();
        $preAuth = $_SESSION[self::PREAUTH_KEY] ?? null;

        if (!is_array($preAuth)) {
            return false;
        }

        if (array_key_exists('consumed_at', $preAuth)) {
            $consumedAt = $preAuth['consumed_at'];
            $expiresAt = $preAuth['expires_at'] ?? null;

            if (
                is_int($consumedAt) &&
                is_int($expiresAt) &&
                $consumedAt <= $now &&
                $expiresAt > $now
            ) {
                return false;
            }

            unset($_SESSION[self::PREAUTH_KEY]);
            return false;
        }

        $nonceHash = $preAuth['nonce_hash'] ?? null;
        $expiresAt = $preAuth['expires_at'] ?? null;
        $createdAt = $preAuth['created_at'] ?? null;

        if (
            !is_string($nonceHash) ||
            !preg_match('/^[a-f0-9]{64}$/', $nonceHash) ||
            !is_int($createdAt) ||
            !is_int($expiresAt) ||
            $expiresAt <= $now ||
            $createdAt > $now
        ) {
            unset($_SESSION[self::PREAUTH_KEY]);
            return false;
        }

        return true;
    }

    /**
     * Verify the nonce claim and consume it once. A mismatch does not consume
     * the valid challenge, while an expired challenge is discarded.
     */
    public static function consumePreAuthNonce(string $nonce, ?int $now = null): bool
    {
        $now = $now ?? time();

        if ($nonce === '' || !self::isPreAuthSessionValid($now)) {
            return false;
        }

        $expectedHash = $_SESSION[self::PREAUTH_KEY]['nonce_hash'];
        $providedHash = hash('sha256', $nonce);

        if (!hash_equals($expectedHash, $providedHash)) {
            return false;
        }

        unset($_SESSION[self::PREAUTH_KEY]['nonce_hash']);
        $_SESSION[self::PREAUTH_KEY]['consumed_at'] = $now;

        return true;
    }

    /**
     * Establish an authenticated session using normalized, trusted ERP data.
     * The ERP access token remains in the PHP session and is never returned.
     */
    public static function createAuthenticatedSession(
        string $erpAccessToken,
        string $erpUserId,
        string $erpRole,
        ?string $displayName = null,
        ?string $email = null,
        ?int $now = null
    ): string {
        self::start();
        $now = $now ?? time();

        $preAuth = $_SESSION[self::PREAUTH_KEY] ?? null;
        $consumedAt = is_array($preAuth) ? ($preAuth['consumed_at'] ?? null) : null;
        $preAuthExpiresAt = is_array($preAuth) ? ($preAuth['expires_at'] ?? null) : null;

        if (
            !is_int($consumedAt) ||
            !is_int($preAuthExpiresAt) ||
            $consumedAt > $now ||
            $preAuthExpiresAt <= $now
        ) {
            throw new LogicException('A valid, consumed pre-authentication nonce is required.');
        }

        if (
            trim($erpAccessToken) === '' ||
            trim($erpUserId) === '' ||
            trim($erpRole) === ''
        ) {
            throw new InvalidArgumentException('Required ERP authentication data is missing.');
        }

        if (!@session_regenerate_id(true)) {
            throw new RuntimeException('Unable to renew authenticated session.');
        }

        $csrfToken = bin2hex(random_bytes(self::CSRF_BYTES));
        $user = [
            'id' => trim($erpUserId),
            'role' => trim($erpRole)
        ];

        if ($displayName !== null && trim($displayName) !== '') {
            $user['displayName'] = trim($displayName);
        }

        if ($email !== null && trim($email) !== '') {
            $user['email'] = trim($email);
        }

        $_SESSION = [
            self::AUTH_KEY => [
                'state' => 'authenticated',
                'authenticated_at' => $now,
                'last_activity_at' => $now,
                'idle_expires_at' => $now + AuthConfig::sessionIdleTimeout(),
                'absolute_expires_at' => $now + AuthConfig::sessionAbsoluteTimeout(),
                'user' => $user,
                'erp_access_token' => $erpAccessToken,
                'csrf_token' => $csrfToken
            ]
        ];

        return $csrfToken;
    }

    /** Return the ERP-backed user profile when the session is currently valid. */
    public static function authenticatedUser(?int $now = null): ?array
    {
        self::start();
        $now = $now ?? time();
        $auth = $_SESSION[self::AUTH_KEY] ?? null;

        if (!is_array($auth)) {
            return null;
        }

        $user = $auth['user'] ?? null;
        $requiredFieldsValid =
            is_array($user) &&
            isset($user['id'], $user['role']) &&
            is_string($user['id']) && $user['id'] !== '' &&
            is_string($user['role']) && $user['role'] !== '' &&
            isset($auth['erp_access_token']) &&
            is_string($auth['erp_access_token']) && $auth['erp_access_token'] !== '' &&
            isset($auth['authenticated_at'], $auth['last_activity_at']) &&
            is_int($auth['authenticated_at']) &&
            is_int($auth['last_activity_at']) &&
            isset($auth['idle_expires_at'], $auth['absolute_expires_at']) &&
            is_int($auth['idle_expires_at']) &&
            is_int($auth['absolute_expires_at']) &&
            isset($auth['csrf_token']) &&
            is_string($auth['csrf_token']) &&
            preg_match('/^[a-f0-9]{64}$/', $auth['csrf_token']) === 1;

        if (($auth['state'] ?? null) !== 'authenticated' || !$requiredFieldsValid) {
            self::destroy();
            return null;
        }

        if (
            $auth['authenticated_at'] > $now ||
            $auth['last_activity_at'] > $now ||
            min(
                $auth['idle_expires_at'],
                $auth['last_activity_at'] + AuthConfig::sessionIdleTimeout(),
                $auth['absolute_expires_at'],
                $auth['authenticated_at'] + AuthConfig::sessionAbsoluteTimeout()
            ) <= $now
        ) {
            self::destroy();
            return null;
        }

        $_SESSION[self::AUTH_KEY]['last_activity_at'] = $now;
        $_SESSION[self::AUTH_KEY]['idle_expires_at'] = min(
            $now + AuthConfig::sessionIdleTimeout(),
            $auth['absolute_expires_at']
        );

        return $user;
    }

    /**
     * Return the ERP credential to trusted backend code only.
     * Callers must never include this value in an HTTP response or log.
     */
    public static function erpAccessToken(): ?string
    {
        if (self::authenticatedUser() === null) {
            return null;
        }

        return $_SESSION[self::AUTH_KEY]['erp_access_token'];
    }

    public static function csrfToken(?int $now = null): ?string
    {
        if (self::authenticatedUser($now) === null) {
            return null;
        }

        return $_SESSION[self::AUTH_KEY]['csrf_token'];
    }

    public static function verifyCsrfToken(?string $submittedToken, ?int $now = null): bool
    {
        if ($submittedToken === null || $submittedToken === '') {
            return false;
        }

        self::start();
        $storedToken = $_SESSION[self::AUTH_KEY]['csrf_token'] ?? null;

        if (
            !is_string($storedToken) ||
            !hash_equals($storedToken, $submittedToken)
        ) {
            return false;
        }

        return self::authenticatedUser($now) !== null;
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $sessionCookie = $_COOKIE[AuthConfig::sessionName()] ?? null;

            if (
                session_id() === '' &&
                (!is_string($sessionCookie) || $sessionCookie === '')
            ) {
                return;
            }

            self::start();
        }

        $_SESSION = [];

        $cookieOptions = session_get_cookie_params();
        unset($cookieOptions['lifetime']);
        $cookieOptions['expires'] = time() - 42000;

        if (!headers_sent()) {
            setcookie(session_name(), '', $cookieOptions);
        }

        session_destroy();
    }
}
