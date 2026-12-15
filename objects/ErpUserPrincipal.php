<?php

declare(strict_types=1);

/** Trusted ERP account resolved from a server-verified Microsoft identity. */
final class ErpUserPrincipal
{
    private string $userId;
    private string $role;
    private string $tenantId;
    private string $objectId;
    private ?string $displayName;
    private ?string $posit;
    private ?string $verifiedEmail;

    public function __construct(
        string $userId,
        string $role,
        string $tenantId,
        string $objectId,
        ?string $displayName = null,
        ?string $posit = null,
        ?string $verifiedEmail = null
    ) {
        if (
            trim($userId) === '' ||
            trim($role) === '' ||
            !self::isGuid($tenantId) ||
            !self::isGuid($objectId) ||
            ($displayName !== null && !is_string($displayName)) ||
            ($posit !== null && !is_string($posit)) ||
            ($verifiedEmail !== null && filter_var(trim($verifiedEmail), FILTER_VALIDATE_EMAIL) === false)
        ) {
            throw new InvalidArgumentException('ERP user principal is invalid.');
        }

        $this->userId = $userId;
        $this->role = $role;
        $this->tenantId = $tenantId;
        $this->objectId = $objectId;
        $this->displayName = $displayName;
        $this->posit = $posit;
        $this->verifiedEmail = $verifiedEmail;
    }

    public function userId(): string { return trim($this->userId); }
    public function role(): string { return trim($this->role); }
    public function tenantId(): string { return strtolower(trim($this->tenantId)); }
    public function objectId(): string { return strtolower(trim($this->objectId)); }
    public function displayName(): ?string { return $this->displayName; }
    public function posit(): ?string { return $this->posit; }
    public function verifiedEmail(): ?string { return $this->verifiedEmail === null ? null : strtolower(trim($this->verifiedEmail)); }

    public function sessionUser(): array
    {
        $user = ['id' => $this->userId(), 'role' => $this->role()];
        if ($this->displayName !== null) $user['displayName'] = $this->displayName;
        if ($this->posit !== null) $user['posit'] = $this->posit;
        return $user;
    }

    private static function isGuid(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i', $value) === 1;
    }
}
