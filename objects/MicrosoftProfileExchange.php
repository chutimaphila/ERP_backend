<?php

declare(strict_types=1);

require_once __DIR__ . '/VerifiedMicrosoftIdentity.php';
require_once __DIR__ . '/AccountProfileLookup.php';

/** One-time ID-token exchange bound to the server-issued pre-auth nonce. */
final class MicrosoftProfileExchange
{
    private $validateToken;
    private $consumeNonce;
    private $loadProfile;
    private $establishSession;

    public function __construct(callable $validateToken, callable $consumeNonce, callable $loadProfile, callable $establishSession)
    {
        $this->validateToken = $validateToken;
        $this->consumeNonce = $consumeNonce;
        $this->loadProfile = $loadProfile;
        $this->establishSession = $establishSession;
    }

    /** @return array{fullname:?string, role:string, posit:string} */
    public function exchange(string $idToken): array
    {
        try {
            $identity = ($this->validateToken)($idToken);
        } catch (Throwable $compatException) {
            throw new MicrosoftProfileAuthenticationException('Microsoft authentication failed.');
        }
        if (!$identity instanceof VerifiedMicrosoftIdentity) {
            throw new MicrosoftProfileAuthenticationException('Microsoft authentication failed.');
        }

        try {
            $nonceAccepted = ($this->consumeNonce)($identity->nonce());
        } catch (Throwable $compatException) {
            $nonceAccepted = false;
        }
        if ($nonceAccepted !== true) {
            throw new MicrosoftProfileAuthenticationException('Microsoft authentication failed.');
        }
        if ($identity->email() === null || trim($identity->email()) === '') {
            throw new AccountProfileMissingEmailException('Verified identity does not contain an email claim.');
        }

        $profile = ($this->loadProfile)($identity);
        if (
            !is_array($profile) ||
            array_keys($profile) !== ['fullname', 'role', 'posit'] ||
            (!is_string($profile['fullname']) && $profile['fullname'] !== null) ||
            !is_string($profile['role']) || !is_string($profile['posit'])
        ) {
            throw new AccountProfileLookupException('Account profile data is invalid.');
        }

        ($this->establishSession)($identity);
        return $profile;
    }
}

final class MicrosoftProfileAuthenticationException extends RuntimeException {}
final class AccountProfileMissingEmailException extends RuntimeException {}
