<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/ErpUserPrincipal.php';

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
        AuthConfig::startSession();
    }

    /** Create and return a one-time nonce for the current pre-auth session. */
    public static function createPreAuthNonce(?int $now = null): string
    {
        self::start();
        $now = $now ?? time();

        if (isset($_SESSION[self::AUTH_KEY])) {
            if (self::authenticatedApplicationUser($now) !== null) {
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

        $csrfToken = self::generateCsrfToken();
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
                'auth_type' => 'upstream_erp',
                'state' => 'authenticated',
                'authenticated_at' => $now,
                'last_activity_at' => $now,
                'absolute_expires_at' => $now + AuthConfig::sessionAbsoluteTimeout(),
                'user' => $user,
                'erp_access_token' => $erpAccessToken,
                'csrf_token' => $csrfToken
            ]
        ];
        $_SESSION[self::AUTH_KEY]['idle_expires_at'] = AuthConfig::sessionIdleExpiresAt(
            $now,
            $_SESSION[self::AUTH_KEY]['absolute_expires_at']
        );

        return $csrfToken;
    }

    /**
     * Establish a standalone ERP application session from a trusted account
     * principal after its Microsoft nonce has been consumed.
     */
    public static function createStandaloneAuthenticatedSession(
        ErpUserPrincipal $principal,
        ?int $now = null
    ): string {
        self::start();
        if (session_name() !== AuthConfig::sessionName()) {
            throw new LogicException('Standalone ERP sessions require the ERP session namespace.');
        }

        $now = $now ?? time();
        self::assertConsumedPreAuthNonce($now);

        if (!@session_regenerate_id(true)) {
            throw new RuntimeException('Unable to renew authenticated session.');
        }

        $csrfToken = self::generateCsrfToken();
        $_SESSION = [
            self::AUTH_KEY => [
                'auth_type' => 'standalone',
                'state' => 'authenticated',
                'authenticated_at' => $now,
                'last_activity_at' => $now,
                'absolute_expires_at' => $now + AuthConfig::sessionAbsoluteTimeout(),
                'identity' => [
                    'provider' => 'microsoft',
                    'tenant_id' => $principal->tenantId(),
                    'object_id' => $principal->objectId(),
                    ...($principal->verifiedEmail() !== null ? ['email' => $principal->verifiedEmail()] : []),
                ],
                'user' => $principal->sessionUser(),
                'csrf_token' => $csrfToken,
            ]
        ];
        $_SESSION[self::AUTH_KEY]['idle_expires_at'] = AuthConfig::sessionIdleExpiresAt(
            $now,
            $_SESSION[self::AUTH_KEY]['absolute_expires_at']
        );

        return $csrfToken;
    }

    private static function assertConsumedPreAuthNonce(int $now): void
    {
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
    }

    /** Return the ERP-backed user profile when the session is currently valid. */
    public static function authenticatedUser(?int $now = null): ?array
    {
        return self::readAuthenticatedUser($now, false);
    }

    /** Return a valid standalone or upstream ERP application user. */
    public static function authenticatedApplicationUser(?int $now = null): ?array
    {
        return self::readAuthenticatedUser($now, true);
    }

    /** Return the current validated application session type without its credentials. */
    public static function authenticationType(?int $now = null): ?string
    {
        if (self::authenticatedApplicationUser($now) === null) {
            return null;
        }
        $type = $_SESSION[self::AUTH_KEY]['auth_type'] ?? null;
        if ($type === null && isset($_SESSION[self::AUTH_KEY]['erp_access_token'])) {
            return 'upstream_erp';
        }
        return is_string($type) ? $type : null;
    }

    /** Return the verified identity identifiers held only in a valid standalone session. */
    public static function standaloneIdentity(?int $now = null): ?array
    {
        if (self::authenticationType($now) !== 'standalone') {
            return null;
        }
        $identity = $_SESSION[self::AUTH_KEY]['identity'];
        $result = ['tenant_id' => $identity['tenant_id'], 'object_id' => $identity['object_id']];
        $email = $identity['email'] ?? null;
        if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $result['email'] = strtolower(trim($email));
        }
        return $result;
    }

    /** Refresh profile fields from the ERP mapping while preserving the session identity. */
    public static function refreshStandalonePrincipal(ErpUserPrincipal $principal, ?int $now = null): bool
    {
        $identity = self::standaloneIdentity($now);
        $user = self::authenticatedApplicationUser($now);
        if ($identity === null || $user === null ||
            !hash_equals($identity['tenant_id'], $principal->tenantId()) ||
            !hash_equals($identity['object_id'], $principal->objectId()) ||
            !hash_equals($user['id'], $principal->userId())) {
            return false;
        }
        $_SESSION[self::AUTH_KEY]['user'] = $principal->sessionUser();
        return true;
    }

    private static function readAuthenticatedUser(?int $now, bool $allowStandalone): ?array
    {
        self::start();
        $now = $now ?? time();
        $auth = $_SESSION[self::AUTH_KEY] ?? null;

        if (!is_array($auth)) {
            return null;
        }

        $user = $auth['user'] ?? null;
        $authType = $auth['auth_type'] ?? null;
        $legacyUpstreamSession = $authType === null && isset($auth['erp_access_token']);
        $isUpstreamSession = $authType === 'upstream_erp' || $legacyUpstreamSession;
        $isStandaloneSession = $authType === 'standalone';
        $identity = $auth['identity'] ?? null;
        $standaloneIdentityValid =
            is_array($identity) &&
            ($identity['provider'] ?? null) === 'microsoft' &&
            is_string($identity['tenant_id'] ?? null) && self::isGuid($identity['tenant_id']) &&
            is_string($identity['object_id'] ?? null) && self::isGuid($identity['object_id']);
        $userFieldsValid =
            is_array($user) &&
            isset($user['id'], $user['role']) &&
            is_string($user['id']) && trim($user['id']) !== '' &&
            is_string($user['role']) && trim($user['role']) !== '' &&
            (!array_key_exists('displayName', $user) || $user['displayName'] === null || is_string($user['displayName'])) &&
            (!array_key_exists('posit', $user) || $user['posit'] === null || is_string($user['posit']));
        $upstreamCredentialValid =
            is_string($auth['erp_access_token'] ?? null) && trim($auth['erp_access_token']) !== '';
        $credentialShapeValid = $isUpstreamSession
            ? $upstreamCredentialValid && !$isStandaloneSession
            : $isStandaloneSession && !array_key_exists('erp_access_token', $auth) && $standaloneIdentityValid;
        $requiredFieldsValid =
            $userFieldsValid &&
            $credentialShapeValid &&
            isset($auth['authenticated_at'], $auth['last_activity_at']) &&
            is_int($auth['authenticated_at']) &&
            is_int($auth['last_activity_at']) &&
            isset($auth['idle_expires_at'], $auth['absolute_expires_at']) &&
            is_int($auth['idle_expires_at']) &&
            is_int($auth['absolute_expires_at']) &&
            isset($auth['csrf_token']) &&
            is_string($auth['csrf_token']) &&
            preg_match('/^[a-f0-9]{64}$/', $auth['csrf_token']) === 1;

        if (
            ($auth['state'] ?? null) !== 'authenticated' ||
            !$requiredFieldsValid
        ) {
            self::destroy();
            return null;
        }

        $idleTimeout = AuthConfig::sessionIdleTimeout();
        $expired =
            $auth['absolute_expires_at'] <= $now ||
            $auth['authenticated_at'] + AuthConfig::sessionAbsoluteTimeout() <= $now;
        if ($idleTimeout > 0) {
            $expired = $expired ||
                $auth['idle_expires_at'] <= $now ||
                $auth['last_activity_at'] + $idleTimeout <= $now;
        }

        if ($auth['authenticated_at'] > $now || $auth['last_activity_at'] > $now || $expired) {
            self::destroy();
            return null;
        }

        if ($isStandaloneSession && !$allowStandalone) {
            return null;
        }

        $_SESSION[self::AUTH_KEY]['last_activity_at'] = $now;
        $_SESSION[self::AUTH_KEY]['idle_expires_at'] = AuthConfig::sessionIdleExpiresAt(
            $now,
            $auth['absolute_expires_at']
        );

        return $user;
    }

    private static function isGuid(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i', $value) === 1;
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
        if (self::authenticatedApplicationUser($now) === null) {
            return null;
        }

        return $_SESSION[self::AUTH_KEY]['csrf_token'];
    }

    /** Generate the existing 256-bit CSRF token format for isolated authenticated sessions. */
    public static function generateCsrfToken(): string
    {
        return bin2hex(random_bytes(self::CSRF_BYTES));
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

        return self::authenticatedApplicationUser($now) !== null;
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
