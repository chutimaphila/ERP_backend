<?php

declare(strict_types=1);

require_once __DIR__ . '/AccountProfileLookup.php';
require_once __DIR__ . '/ErpUserPrincipal.php';
require_once __DIR__ . '/StandaloneAuthConfig.php';

final class StandaloneAuthenticationRequired extends RuntimeException {}
final class StandaloneIdentityRejected extends RuntimeException {}
final class StandaloneAccountIneligible extends RuntimeException {}

/** Revalidates a standalone session against current ERP identity and eligibility. */
final class StandalonePrincipalResolver
{
    private string $trustedTenantId;
    private $getAuthenticationType;
    private $getIdentity;
    private $lookupPrincipal;
    private ErpAccountEligibilityPolicy $eligibilityPolicy;
    private $refreshSession;
    private $invalidateSession;

    /** @internal Callbacks make resolution behavior testable without a live ERP database. */
    public function __construct(
        string $trustedTenantId,
        callable $getAuthenticationType,
        callable $getIdentity,
        callable $lookupPrincipal,
        ErpAccountEligibilityPolicy $eligibilityPolicy,
        callable $refreshSession,
        callable $invalidateSession
    ) {
        $trustedTenantId = strtolower(trim($trustedTenantId));
        if (preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i', $trustedTenantId) !== 1) {
            throw new InvalidArgumentException('Trusted Microsoft tenant is invalid.');
        }
        $this->trustedTenantId = $trustedTenantId;
        $this->getAuthenticationType = $getAuthenticationType;
        $this->getIdentity = $getIdentity;
        $this->lookupPrincipal = $lookupPrincipal;
        $this->eligibilityPolicy = $eligibilityPolicy;
        $this->refreshSession = $refreshSession;
        $this->invalidateSession = $invalidateSession;
    }

    public static function forCurrentSession(
        AccountProfileLookup $lookup,
        string $trustedTenantId,
        ErpAccountEligibilityPolicy $eligibilityPolicy
    ): self {
        require_once __DIR__ . '/../objects/AuthSession.php';
        return new self(
            $trustedTenantId,
            static fn(): ?string => session_name() === AuthConfig::sessionName()
                ? AuthSession::authenticationType()
                : null,
            static fn(): ?array => session_name() === AuthConfig::sessionName()
                ? AuthSession::standaloneIdentity()
                : null,
            static fn(string $tenant, string $object, ?string $email): ErpUserPrincipal =>
                $lookup->findForStandaloneSessionIdentity($tenant, $object, $email),
            $eligibilityPolicy,
            static fn(ErpUserPrincipal $principal): bool => AuthSession::refreshStandalonePrincipal($principal),
            static function (): void {
                if (session_name() === AuthConfig::sessionName()) {
                    AuthSession::destroy();
                }
            }
        );
    }

    public function resolve(): ErpUserPrincipal
    {
        if (($this->getAuthenticationType)() !== 'standalone') {
            throw new StandaloneAuthenticationRequired('Standalone application authentication is required.');
        }

        $identity = ($this->getIdentity)();
        $tenant = is_array($identity) ? ($identity['tenant_id'] ?? null) : null;
        $object = is_array($identity) ? ($identity['object_id'] ?? null) : null;
        if (!is_string($tenant) || !is_string($object) ||
            !hash_equals($this->trustedTenantId, strtolower($tenant)) ||
            preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i', $object) !== 1) {
            $this->rejectIdentity();
        }

        try {
            $principal = ($this->lookupPrincipal)(strtolower($tenant), strtolower($object), is_string($identity['email'] ?? null) ? $identity['email'] : null);
        } catch (AccountProfileNotFoundException | AccountProfileAmbiguousException | AccountProfileIdentityMismatchException | AccountProfileDataInvalidException | InvalidArgumentException $compatException) {
            $this->rejectIdentity();
        }
        if (!$principal instanceof ErpUserPrincipal ||
            !hash_equals($this->trustedTenantId, $principal->tenantId()) ||
            !hash_equals(strtolower($object), $principal->objectId())) {
            $this->rejectIdentity();
        }

        if (!$this->eligibilityPolicy->isEligible($principal)) {
            ($this->invalidateSession)();
            throw new StandaloneAccountIneligible('Application account is not eligible.');
        }

        if (($this->refreshSession)($principal) !== true) {
            $this->rejectIdentity();
        }

        return $principal;
    }

    private function rejectIdentity(): void
    {
        ($this->invalidateSession)();
        throw new StandaloneIdentityRejected('Standalone identity mapping is no longer valid.');
    }
}
