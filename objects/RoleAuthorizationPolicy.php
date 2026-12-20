<?php

declare(strict_types=1);

require_once __DIR__ . '/PhpCompatibility.php';

require_once __DIR__ . '/Permission.php';

/**
 * Immutable, exact-match role-to-permission policy.
 *
 * PHP coerces some numeric string array keys to integers before this class
 * receives them. Duplicate role keys overwritten by PHP before construction
 * likewise cannot be detected from the resulting array.
 */
final class RoleAuthorizationPolicy
{
    private array $permissionsByRole;

    private function __construct(array $permissionsByRole)
    {
        $this->permissionsByRole = $permissionsByRole;
    }

    /**
     * @param array<string, list<string>> $policy
     * @throws InvalidArgumentException when any entry is malformed
     */
    public static function fromArray(array $policy): self
    {
        $validatedPolicy = [];

        foreach ($policy as $role => $permissions) {
            if (!is_string($role) || !self::isValidRole($role)) {
                throw new InvalidArgumentException('Invalid role authorization policy configuration.');
            }

            if (!is_array($permissions) || !PhpCompatibility::isList($permissions)) {
                throw new InvalidArgumentException('Invalid role authorization policy configuration.');
            }

            $validatedPermissions = [];
            foreach ($permissions as $permission) {
                if (!Permission::isKnown($permission) || in_array($permission, $validatedPermissions, true)) {
                    throw new InvalidArgumentException('Invalid role authorization policy configuration.');
                }

                $validatedPermissions[] = $permission;
            }

            $validatedPolicy[$role] = $validatedPermissions;
        }

        return new self($validatedPolicy);
    }

    /** @param mixed $role @param mixed $permission */
    public function allows($role, $permission): bool
    {
        if (!self::isValidRole($role) || !Permission::isKnown($permission)) {
            return false;
        }

        return in_array($permission, $this->permissionsByRole[$role] ?? [], true);
    }

    /** @return list<string> Effective permissions for a role, or an empty list when unknown. */
    /** @param mixed $role */
    public function permissionsForRole($role): array
    {
        if (!self::isValidRole($role)) {
            return [];
        }

        return array_values($this->permissionsByRole[$role] ?? []);
    }

    /** @param mixed $role */
    /** Positions that, in a role writing vehicle inspections, also confirm new subcontract vehicles. */
    public const REGISTRATION_APPROVER_POSITS = ['Supervisor', 'Assist Manager', 'Manager'];

    /**
     * permissionsForRole plus the one position-based permission: vehicle_inspection.registration_approve
     * for a Supervisor-level user of a role that holds vehicle_inspection.write.
     * @param mixed $role
     * @param mixed $posit
     */
    public function permissionsFor($role, $posit): array
    {
        $permissions = $this->permissionsForRole($role);
        if (is_string($posit) && in_array(trim($posit), self::REGISTRATION_APPROVER_POSITS, true)
            && in_array(Permission::VEHICLE_INSPECTION_WRITE, $permissions, true)
            && !in_array(Permission::VEHICLE_INSPECTION_REGISTRATION_APPROVE, $permissions, true)) {
            $permissions[] = Permission::VEHICLE_INSPECTION_REGISTRATION_APPROVE;
        }
        return $permissions;
    }

    private static function isValidRole($role): bool
    {
        if (!is_string($role) || $role === '' || preg_match('//u', $role) !== 1) {
            return false;
        }

        if (preg_match('/\p{Cc}/u', $role) !== 0) {
            return false;
        }

        if (preg_match('/\A(?:\s|\p{Z})|(?:\s|\p{Z})\z/u', $role) !== 0) {
            return false;
        }

        return !is_numeric($role);
    }
}
