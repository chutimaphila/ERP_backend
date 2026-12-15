<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/PhpCompatibility.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../objects/MicrosoftJwksProvider.php';
require_once __DIR__ . '/../objects/MicrosoftIdTokenValidator.php';

/**
 * Validated, lazy Microsoft authentication configuration.
 * Production entry points must load config/bootstrap.php before using the
 * no-argument fromEnvironment() path so $_ENV is populated from deployment config.
 */
final class MicrosoftAuthConfig
{
    private string $tenantId;
    private string $clientId;
    private string $cacheDirectory;
    private int $cacheTtl;
    private int $refreshInterval;
    private int $timeout;
    private int $maxResponseBytes;
    private int $clockSkew;
    private int $maxTokenBytes;

    private function __construct(array $values)
    {
        foreach ($values as $key => $value) {
            $this->{$key} = $value;
        }
    }

    public static function fromEnvironment(?array $environment = null): self
    {
        $env = $environment ?? $_ENV;
        $appEnvironment = $env['APP_ENV'] ?? 'production';
        if (!is_string($appEnvironment) || !in_array($appEnvironment, ['local', 'production'], true)) {
            throw new InvalidArgumentException('Invalid configuration: APP_ENV.');
        }
        $tenant = self::requiredGuid($env, 'MICROSOFT_TENANT_ID');
        $client = self::requiredGuid($env, 'MICROSOFT_CLIENT_ID');
        $defaults = [
            'MICROSOFT_JWKS_CACHE_TTL' => [21600, 1, 2592000],
            'MICROSOFT_JWKS_REFRESH_INTERVAL' => [60, 1, 86400],
            'MICROSOFT_JWKS_TIMEOUT' => [5, 1, 30],
            'MICROSOFT_JWKS_MAX_RESPONSE_BYTES' => [1048576, 1024, 10485760],
            'MICROSOFT_CLOCK_SKEW' => [60, 0, 300],
            'MICROSOFT_MAX_TOKEN_BYTES' => [16384, 1024, 65536],
        ];
        $numbers = [];
        foreach ($defaults as $name => [$default, $min, $max]) {
            $numbers[$name] = self::integer($env, $name, $default, $min, $max);
        }
        if ($numbers['MICROSOFT_JWKS_CACHE_TTL'] < $numbers['MICROSOFT_JWKS_REFRESH_INTERVAL']) {
            throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_TTL.');
        }
        if ($appEnvironment === 'production' && !array_key_exists('MICROSOFT_JWKS_CACHE_DIR', $env)) {
            throw new InvalidArgumentException('Missing required configuration: MICROSOFT_JWKS_CACHE_DIR.');
        }
        $cache = array_key_exists('MICROSOFT_JWKS_CACHE_DIR', $env)
            ? self::cachePath($env['MICROSOFT_JWKS_CACHE_DIR'], true, true)
            : self::cachePath(null, false);
        return new self([
            'tenantId' => $tenant,
            'clientId' => $client,
            'cacheDirectory' => $cache,
            'cacheTtl' => $numbers['MICROSOFT_JWKS_CACHE_TTL'],
            'refreshInterval' => $numbers['MICROSOFT_JWKS_REFRESH_INTERVAL'],
            'timeout' => $numbers['MICROSOFT_JWKS_TIMEOUT'],
            'maxResponseBytes' => $numbers['MICROSOFT_JWKS_MAX_RESPONSE_BYTES'],
            'clockSkew' => $numbers['MICROSOFT_CLOCK_SKEW'],
            'maxTokenBytes' => $numbers['MICROSOFT_MAX_TOKEN_BYTES'],
        ]);
    }

    private static function cachePath($value, bool $provided, bool $requireAbsolute = false): string
    {
        if (!$provided) {
            $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . 'safeop-microsoft-jwks';
        } elseif (is_string($value)) {
            $path = $value;
        } else {
            throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
        }
        if ($path === '' || trim($path) !== $path || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
        }

        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $isWindowsDriveAbsolute = $isWindows && preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;
        if (preg_match('/\A[A-Za-z][A-Za-z0-9+.-]*:/', $path) && !$isWindowsDriveAbsolute) {
            throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
        }
        if ($isWindows) {
            if (PhpCompatibility::startsWith($path, '/') || PhpCompatibility::startsWith($path, '\\') || PhpCompatibility::startsWith($path, '//') || PhpCompatibility::startsWith($path, '\\\\')) {
                throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
            }
            $isAbsolute = $isWindowsDriveAbsolute;
            if (preg_match('/\A[A-Za-z]:/', $path) && !$isAbsolute) {
                throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
            }
            $segments = preg_split('~[\\\\/]~', $isAbsolute ? substr($path, 3) : $path);
            foreach ($segments as $segment) {
                if ($segment !== '' && (PhpCompatibility::endsWith($segment, '.') || PhpCompatibility::endsWith($segment, ' ') || PhpCompatibility::contains($segment, ':'))) {
                    throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
                }
            }
        } else {
            if (PhpCompatibility::contains($path, '\\') || preg_match('/\A[A-Za-z]:/', $path)) {
                throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
            }
            $isAbsolute = PhpCompatibility::startsWith($path, '/');
            if (PhpCompatibility::startsWith($path, '//')) {
                throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
            }
            $segments = explode('/', $path);
        }
        if ($requireAbsolute && !$isAbsolute) {
            throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
        }
        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException('Invalid configuration: MICROSOFT_JWKS_CACHE_DIR.');
            }
        }
        if ($isAbsolute) {
            if (!$isWindows) {
                return $path;
            }
            return substr($path, 0, 2) . DIRECTORY_SEPARATOR
                . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, substr($path, 3));
        }
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    private static function requiredGuid(array $env, string $key): string
    {
        $value = $env[$key] ?? null;
        if (!is_string($value) || preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i', $value) !== 1) {
            throw new InvalidArgumentException('Invalid or missing configuration: ' . $key . '.');
        }
        return strtolower($value);
    }

    private static function integer(array $env, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $env)) {
            return $default;
        }
        $value = $env[$key];
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) !== 1 || strlen($value) > 10) {
            throw new InvalidArgumentException('Invalid configuration: ' . $key . '.');
        }
        $parsed = (int) $value;
        if ($parsed < $min || $parsed > $max) {
            throw new InvalidArgumentException('Invalid configuration: ' . $key . '.');
        }
        return $parsed;
    }

    public function tenantId(): string
    {
        return $this->tenantId;
    }
    public function clientId(): string
    {
        return $this->clientId;
    }
    public function issuer(): string
    {
        return 'https://login.microsoftonline.com/' . $this->tenantId . '/v2.0';
    }
    public function jwksUri(): string
    {
        return 'https://login.microsoftonline.com/' . $this->tenantId . '/discovery/v2.0/keys';
    }
    public function audience(): string
    {
        return $this->clientId;
    }
    public function cacheDirectory(): string
    {
        return $this->cacheDirectory;
    }
    public function cacheTtl(): int
    {
        return $this->cacheTtl;
    }
    public function refreshInterval(): int
    {
        return $this->refreshInterval;
    }
    public function timeout(): int
    {
        return $this->timeout;
    }
    public function maxResponseBytes(): int
    {
        return $this->maxResponseBytes;
    }
    public function clockSkew(): int
    {
        return $this->clockSkew;
    }
    public function maxTokenBytes(): int
    {
        return $this->maxTokenBytes;
    }

    public function createJwksProvider(): MicrosoftJwksProvider
    {
        return new MicrosoftJwksProvider($this->jwksUri(), $this->cacheDirectory, $this->cacheTtl, $this->refreshInterval, $this->timeout, $this->maxResponseBytes);
    }

    public function createTokenValidator(?callable $clock = null): MicrosoftIdTokenValidator
    {
        return new MicrosoftIdTokenValidator($this->issuer(), $this->audience(), $this->tenantId, $this->createJwksProvider(), $this->clockSkew, $this->maxTokenBytes, $clock);
    }
}
