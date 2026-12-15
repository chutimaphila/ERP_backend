<?php

declare(strict_types=1);

require_once __DIR__ . '/PhpCompatibility.php';

require_once __DIR__ . '/ErpApiClient.php';
require_once __DIR__ . '/VerifiedMicrosoftIdentity.php';
require_once __DIR__ . '/ErpAuthenticationResult.php';

/** ERP authentication adapter. Phase C must pass only validator-produced identities after nonce consumption. */
final class ErpUserApi
{
    private const LOGIN_ENDPOINT = '/api/user/365login';

    private ErpApiClient $client;

    public function __construct(ErpApiClient $client)
    {
        $this->client = $client;
    }

    public function authenticate(VerifiedMicrosoftIdentity $identity): ErpAuthenticationResult
    {
        $claims = $identity->verifiedClaims();
        $allowed = ['aud', 'iss', 'iat', 'nbf', 'exp', 'name', 'nonce', 'oid', 'preferred_username', 'tid', 'ver', 'sub'];
        $payload = [];
        foreach ($allowed as $claim) {
            if ($claim === 'sub' && !array_key_exists('sub', $claims)) {
                continue;
            }
            if (!array_key_exists($claim, $claims)) {
                throw new InvalidArgumentException('Verified Microsoft identity is missing required ERP mapping data.');
            }
            $payload[$claim] = $claims[$claim];
        }

        try {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Verified Microsoft identity cannot be serialized for ERP authentication.');
        }

        // Phase C must obtain this identity from MicrosoftIdTokenValidator and consume its pre-auth nonce first.
        $response = $this->client->postRaw(self::LOGIN_ENDPOINT, $body, 'application/x-www-form-urlencoded');
        return $this->validateResponse($response);
    }

    private function validateResponse(array $response): ErpAuthenticationResult
    {
        $user = $response['user'] ?? null;
        $token = $response['accessToken'] ?? null;
        if (!is_array($user) || PhpCompatibility::isList($user)) {
            throw new UnexpectedValueException('ERP authentication response is invalid.');
        }
        $userId = $user['id'] ?? null;
        $role = $user['role'] ?? null;
        if (!is_string($userId) || trim($userId) === '' || !is_string($role) || trim($role) === '') {
            throw new UnexpectedValueException('ERP authentication response is invalid.');
        }
        if (!is_string($token) || trim($token) === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new UnexpectedValueException('ERP authentication response is invalid.');
        }
        $optional = [];
        foreach (['bio', 'firstName', 'lastName'] as $field) {
            $value = $user[$field] ?? null;
            if ($value !== null && !is_string($value)) {
                throw new UnexpectedValueException('ERP authentication response is invalid.');
            }
            $optional[$field] = $value;
        }
        return new ErpAuthenticationResult($userId, $role, $token, $optional['bio'], $optional['firstName'], $optional['lastName']);
    }
}
