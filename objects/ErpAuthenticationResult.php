<?php

declare(strict_types=1);

/** Validated ERP authentication data; accessToken is for trusted server-side use only. */
final class ErpAuthenticationResult
{
    private string $userId;
    private string $role;
    private string $accessToken;
    private ?string $bio;
    private ?string $firstName;
    private ?string $lastName;

    public function __construct(string $userId, string $role, string $accessToken, ?string $bio = null, ?string $firstName = null, ?string $lastName = null)
    {
        if (trim($userId) === '' || trim($role) === '' || trim($accessToken) === '' || preg_match('/[\x00-\x20\x7f]/', $accessToken)) {
            throw new InvalidArgumentException('ERP authentication result is invalid.');
        }
        $this->userId = $userId;
        $this->role = $role;
        $this->accessToken = $accessToken;
        $this->bio = $bio;
        $this->firstName = $firstName;
        $this->lastName = $lastName;
    }

    public function userId(): string { return $this->userId; }
    public function role(): string { return $this->role; }
    public function accessToken(): string { return $this->accessToken; }
    public function bio(): ?string { return $this->bio; }
    public function firstName(): ?string { return $this->firstName; }
    public function lastName(): ?string { return $this->lastName; }

    public function __debugInfo(): array
    {
        return [
            'userId' => $this->userId,
            'role' => $this->role,
            'accessToken' => '[REDACTED]',
            'bio' => $this->bio,
            'firstName' => $this->firstName,
            'lastName' => $this->lastName,
        ];
    }

    public function __serialize(): array
    {
        throw new LogicException('ERP authentication results cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('ERP authentication results cannot be unserialized.');
    }
}
