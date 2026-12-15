<?php

declare(strict_types=1);

require_once __DIR__ . '/AuthRequestSecurity.php';

/** Direct-loopback restriction for explicitly enabled Local-only auth and protected APIs. */
final class LocalRequestPolicy
{
    /** Require a loopback peer; honor an Origin only when it matches configured Frontend URL. */
    public static function allowsLoopbackRequest(bool $requireTrustedOrigin = false): bool
    {
        if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
            return false;
        }

        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($requireTrustedOrigin || (is_string($origin) && $origin !== '')) {
            try {
                return AuthRequestSecurity::hasTrustedOrigin();
            } catch (Throwable $exception) {
                return false;
            }
        }

        return true;
    }
}
