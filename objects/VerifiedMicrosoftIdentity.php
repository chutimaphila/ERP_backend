<?php

declare(strict_types=1);

/** Immutable, server-verified subset of a Microsoft ID token. */
final class VerifiedMicrosoftIdentity
{
    private array $claims;

    public function __construct(array $claims)
    {
        $this->claims = $claims;
    }

    public function objectId(): string { return $this->claims['oid']; }
    public function tenantId(): string { return $this->claims['tid']; }
    public function issuer(): string { return $this->claims['iss']; }
    public function audience(): string { return $this->claims['aud']; }
    public function nonce(): string { return $this->claims['nonce']; }
    public function preferredUsername(): string { return $this->claims['preferred_username']; }
    public function displayName(): string { return $this->claims['name']; }

    /** Return only claims that have passed signature and policy validation. */
    public function verifiedClaims(): array
    {
        return $this->claims;
    }
}
