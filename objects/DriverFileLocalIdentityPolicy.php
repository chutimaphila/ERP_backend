<?php

declare(strict_types=1);

/** Local-only allowlist for the two employee file endpoints. */
final class DriverFileLocalIdentityPolicy
{
    private const TENANT_VARIABLE = 'DRIVER_FILE_LOCAL_M365_TENANT_ID';
    private const OBJECT_VARIABLE = 'DRIVER_FILE_LOCAL_M365_OBJECT_ID';

    public static function localProfileFlowEnabled(): bool
    {
        $appEnv = self::consistentEnvironmentValue('APP_ENV');
        $profileEnabled = self::consistentEnvironmentValue('ACCOUNT_PROFILE_LOCAL_M365_ENABLED');
        return $appEnv === 'local' && $profileEnabled === 'true';
    }

    public static function allows(array $identity): bool
    {
        $tenant = self::configuredGuid(self::TENANT_VARIABLE);
        $object = self::configuredGuid(self::OBJECT_VARIABLE);
        $verifiedTenant = $identity['tenant'] ?? null;
        $verifiedObject = $identity['oid'] ?? null;

        return $tenant !== null && $object !== null &&
            is_string($verifiedTenant) && self::isGuid($verifiedTenant) &&
            is_string($verifiedObject) && self::isGuid($verifiedObject) &&
            hash_equals($tenant, strtolower($verifiedTenant)) &&
            hash_equals($object, strtolower($verifiedObject));
    }

    public static function isConfigured(): bool
    {
        return self::configuredGuid(self::TENANT_VARIABLE) !== null &&
            self::configuredGuid(self::OBJECT_VARIABLE) !== null;
    }

    /** Return null unless all environment sources agree on a valid GUID. */
    private static function configuredGuid(string $name): ?string
    {
        $value = self::consistentEnvironmentValue($name);
        if ($value === null) return null;
        $value = strtolower(trim($value));
        return self::isGuid($value) ? $value : null;
    }

    private static function consistentEnvironmentValue(string $name): ?string
    {
        $values = [];
        foreach ([$_ENV, $_SERVER] as $source) {
            if (array_key_exists($name, $source)) {
                if (!is_string($source[$name])) return null;
                $values[] = $source[$name];
            }
        }
        $processValue = getenv($name);
        if ($processValue !== false) $values[] = $processValue;
        if ($values === [] || count(array_unique($values, SORT_STRING)) !== 1) return null;
        return $values[0];
    }

    private static function isGuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $value) === 1;
    }
}
