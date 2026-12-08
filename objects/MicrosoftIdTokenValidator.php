<?php

declare(strict_types=1);

use MiladRahimi\Jwt\Cryptography\Algorithms\Rsa\RS256Verifier;
use MiladRahimi\Jwt\Cryptography\Keys\RsaPublicKey;
use MiladRahimi\Jwt\Parser;

require_once __DIR__ . '/MicrosoftJwksProvider.php';
require_once __DIR__ . '/VerifiedMicrosoftIdentity.php';

/** Validates Microsoft ID token signature and configured identity policy. */
final class MicrosoftIdTokenValidator
{
    private string $issuer;
    private string $audience;
    private string $tenantId;
    private int $clockSkew;
    private int $maxTokenBytes;
    private MicrosoftJwksProvider $jwks;
    private $clock;

    public function __construct(
        string $issuer,
        string $audience,
        string $tenantId,
        MicrosoftJwksProvider $jwks,
        int $clockSkew = 60,
        int $maxTokenBytes = 16384,
        ?callable $clock = null
    ) {
        if ($issuer === '' || $audience === '' || $tenantId === '' || $clockSkew < 0 || $clockSkew > 300 || $maxTokenBytes < 1024 || $maxTokenBytes > 65536) {
            throw new InvalidArgumentException('Invalid Microsoft token validator configuration.');
        }
        $this->issuer = $issuer;
        $this->audience = $audience;
        $this->tenantId = $tenantId;
        $this->jwks = $jwks;
        $this->clockSkew = $clockSkew;
        $this->maxTokenBytes = $maxTokenBytes;
        $this->clock = $clock ?? static fn(): int => time();
    }

    public function validate(string $idToken): VerifiedMicrosoftIdentity
    {
        if ($idToken === '' || strlen($idToken) > $this->maxTokenBytes) {
            throw new InvalidArgumentException('Microsoft ID token is invalid.');
        }
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Microsoft ID token is malformed.');
        }
        $header = $this->decodeSegment($parts[0]);
        if (($header['typ'] ?? null) !== 'JWT'
            || ($header['alg'] ?? null) !== 'RS256'
            || !is_string($header['kid'] ?? null)
            || $header['kid'] === ''
            || array_key_exists('jku', $header)
            || array_key_exists('x5u', $header)
            || array_key_exists('crit', $header)
            || (array_key_exists('b64', $header) && $header['b64'] !== true)
        ) {
            throw new UnexpectedValueException('Microsoft ID token header is not allowed.');
        }
        $key = $this->jwks->getKey($header['kid']);
        if (!$key instanceof RsaPublicKey) {
            throw new UnexpectedValueException('Microsoft ID token signing key is unavailable.');
        }

        $now = ($this->clock)();
        if (!is_int($now) || $now <= 0) {
            throw new UnexpectedValueException('Microsoft ID token clock must return a positive Unix timestamp.');
        }
        (new Parser(new RS256Verifier($key)))->verify($idToken);
        $claims = $this->decodeSegment($parts[1]);

        foreach (['iss', 'tid', 'ver', 'nonce', 'oid', 'preferred_username', 'name'] as $claim) {
            if (!isset($claims[$claim]) || !is_string($claims[$claim]) || trim($claims[$claim]) === '') {
                throw new UnexpectedValueException('Microsoft ID token is missing a required claim.');
            }
        }
        if (array_key_exists('email', $claims) && (
            !is_string($claims['email']) ||
            trim($claims['email']) === '' ||
            filter_var(trim($claims['email']), FILTER_VALIDATE_EMAIL) === false
        )) {
            throw new UnexpectedValueException('Microsoft ID token email claim is invalid.');
        }
        if (!isset($claims['aud']) || !is_string($claims['aud'])) {
            throw new UnexpectedValueException('Microsoft ID token audience is invalid.');
        }
        foreach (['exp', 'iat', 'nbf'] as $claim) {
            if (!array_key_exists($claim, $claims) || !is_int($claims[$claim]) || $claims[$claim] <= 0) {
                if (array_key_exists($claim, $claims) && (is_bool($claims[$claim]) || is_array($claims[$claim]))) {
                    throw new UnexpectedValueException($claim . ' must be a number.');
                }
                throw new UnexpectedValueException('Microsoft ID token timestamp claim is invalid.');
            }
        }
        if (array_key_exists('sub', $claims) && (!is_string($claims['sub']) || trim($claims['sub']) === '')) {
            throw new UnexpectedValueException('Microsoft ID token optional subject claim is invalid.');
        }
        if ($claims['iss'] !== $this->issuer || $claims['aud'] !== $this->audience || $claims['tid'] !== $this->tenantId || $claims['ver'] !== '2.0') {
            throw new UnexpectedValueException('Microsoft ID token claims do not match configured policy.');
        }
        if (($claims['iat'] > $now && $claims['iat'] - $now > $this->clockSkew)
            || ($claims['nbf'] > $now && $claims['nbf'] - $now > $this->clockSkew)
            || $claims['exp'] <= $now - $this->clockSkew
            || $claims['exp'] <= $claims['iat']
            || $claims['exp'] <= $claims['nbf']
        ) {
            throw new UnexpectedValueException('Microsoft ID token timestamps are invalid.');
        }

        $allowed = ['aud', 'iss', 'iat', 'nbf', 'exp', 'email', 'name', 'nonce', 'oid', 'preferred_username', 'sub', 'tid', 'ver'];
        $verified = array_intersect_key($claims, array_flip($allowed));
        return new VerifiedMicrosoftIdentity($verified);
    }

    private function decodeSegment(string $segment): array
    {
        if ($segment === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $segment)) {
            throw new InvalidArgumentException('Microsoft ID token is malformed.');
        }
        $decoded = base64_decode(strtr($segment, '-_', '+/') . str_repeat('=', (4 - strlen($segment) % 4) % 4), true);
        if (!is_string($decoded)) {
            throw new InvalidArgumentException('Microsoft ID token is malformed.');
        }
        $value = json_decode($decoded, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new InvalidArgumentException('Microsoft ID token is malformed.');
        }
        return $value;
    }
}
