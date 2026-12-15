<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** Validated environment-specific values for the existing PDO connection. */
final class DatabaseConfig
{
    private string $host;
    private int $port;
    private string $username;
    private string $password;

    private function __construct(
        string $host,
        int $port,
        string $username,
        string $password
    ) {
        $this->host = $host;
        $this->port = $port;
        $this->username = $username;
        $this->password = $password;
    }

    public static function fromEnvironment(?array $environment = null): self
    {
        $env = $environment ?? $_ENV;
        $appEnvironment = $env['APP_ENV'] ?? 'production';
        if (!is_string($appEnvironment) || !in_array($appEnvironment, ['local', 'production'], true)) {
            throw new InvalidArgumentException('Invalid configuration: APP_ENV.');
        }

        $host = $env['DB_HOST'] ?? null;
        $username = $env['DB_USERNAME'] ?? null;
        $password = $env['DB_PASSWORD'] ?? '';
        $portValue = $env['DB_PORT'] ?? '3306';

        if (!is_string($host) || trim($host) !== $host || !self::isValidHost($host)) {
            throw new InvalidArgumentException('Invalid or missing configuration: DB_HOST.');
        }
        if (!is_string($username) || trim($username) === '' || preg_match('/[\x00-\x1f\x7f]/', $username)) {
            throw new InvalidArgumentException('Invalid or missing configuration: DB_USERNAME.');
        }
        if (!is_string($password)) {
            throw new InvalidArgumentException('Invalid configuration: DB_PASSWORD.');
        }
        if ($appEnvironment === 'production' && $password === '') {
            throw new InvalidArgumentException('Missing required configuration: DB_PASSWORD.');
        }
        if (!is_string($portValue) || preg_match('/\A[0-9]{1,5}\z/', $portValue) !== 1) {
            throw new InvalidArgumentException('Invalid configuration: DB_PORT.');
        }

        $port = (int) $portValue;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid configuration: DB_PORT.');
        }

        return new self($host, $port, $username, $password);
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function username(): string
    {
        return $this->username;
    }

    public function password(): string
    {
        return $this->password;
    }

    private static function isValidHost(string $host): bool
    {
        if ($host === '' || preg_match('/[\x00-\x20\x7f;]/', $host) || strpos($host, '\\') !== false) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return preg_match(
            '/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\.?\z/i',
            $host
        ) === 1;
    }
}
