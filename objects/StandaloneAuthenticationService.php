<?php

declare(strict_types=1);

require_once __DIR__ . '/VerifiedMicrosoftIdentity.php';
require_once __DIR__ . '/AccountProfileLookup.php';
require_once __DIR__ . '/StandaloneAuthConfig.php';
require_once __DIR__ . '/RoleAuthorizationPolicy.php';

final class StandaloneAuthenticationFailure extends RuntimeException {}

/** Orchestrates verified Microsoft identity, ERP mapping and app session creation. */
final class StandaloneAuthenticationService
{
    private $validateToken;
    private $consumeNonce;
    private $lookupPrincipal;
    private ErpAccountEligibilityPolicy $eligibilityPolicy;
    private RoleAuthorizationPolicy $authorizationPolicy;
    private $createSession;

    /** Callbacks are injectable so automated tests use synthetic identities and fixtures. */
    public function __construct(
        callable $validateToken,
        callable $consumeNonce,
        callable $lookupPrincipal,
        ErpAccountEligibilityPolicy $eligibilityPolicy,
        callable $createSession
    ) {
        $this->validateToken = $validateToken;
        $this->consumeNonce = $consumeNonce;
        $this->lookupPrincipal = $lookupPrincipal;
        $this->eligibilityPolicy = $eligibilityPolicy;
        $this->authorizationPolicy = RoleAuthorizationPolicy::fromArray(
            require __DIR__ . '/../config/authorization.php'
        );
        $this->createSession = $createSession;
    }

    /** @return array{user:array,csrfToken:string} */
    public function authenticate(string $idToken): array
    {
        try {
            $identity = ($this->validateToken)($idToken);
        } catch (Throwable $compatException) {
            throw new StandaloneAuthenticationFailure('Authentication failed.');
        }
        if (!$identity instanceof VerifiedMicrosoftIdentity) {
            throw new StandaloneAuthenticationFailure('Authentication failed.');
        }

        try {
            $nonceAccepted = ($this->consumeNonce)($identity->nonce());
        } catch (Throwable $compatException) {
            $nonceAccepted = false;
        }
        if ($nonceAccepted !== true) {
            throw new StandaloneAuthenticationFailure('Authentication failed.');
        }

        try {
            $principal = ($this->lookupPrincipal)($identity);
        } catch (AccountProfileNotFoundException | AccountProfileAmbiguousException | AccountProfileIdentityMismatchException $compatException) {
            throw new StandaloneAuthenticationFailure('Authentication failed.');
        }
        if (!$principal instanceof ErpUserPrincipal || !$this->eligibilityPolicy->isEligible($principal)) {
            throw new StandaloneAuthenticationFailure('Authentication failed.');
        }
        if ($this->authorizationPolicy->permissionsForRole($principal->role()) === []) {
            throw new StandaloneAuthenticationFailure('Authentication failed.');
        }

        try {
            $csrfToken = ($this->createSession)($principal);
        } catch (Throwable $compatException) {
            throw new RuntimeException('Unable to establish application session.');
        }
        if (!is_string($csrfToken) || preg_match('/\A[a-f0-9]{64}\z/', $csrfToken) !== 1) {
            throw new RuntimeException('Unable to establish application session.');
        }

        return [
            'user' => [
                'id' => $principal->userId(),
                'fullname' => $principal->displayName(),
                'role' => $principal->role(),
                'posit' => $principal->posit(),
            ],
            'csrfToken' => $csrfToken,
        ];
    }
}
