<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** Dedicated connection settings for the narrowly privileged Vehicle Write account. */
final class VehicleWriteDatabaseConfig
{
    private string $host;
    private int $port;
    private string $database;
    private string $username;
    private string $password;

    private function __construct(string $host, int $port, string $database, string $username, string $password)
    {
        $this->host = $host;
        $this->port = $port;
        $this->database = $database;
        $this->username = $username;
        $this->password = $password;
    }

    public static function fromEnvironment(?array $environment = null): self
    {
        $env = $environment ?? $_ENV;
        $host = $env['ERP_WRITE_DB_HOST'] ?? $env['VEHICLE_WRITE_DB_HOST'] ?? null;
        $portValue = $env['ERP_WRITE_DB_PORT'] ?? $env['VEHICLE_WRITE_DB_PORT'] ?? null;
        $database = $env['ERP_WRITE_DB_NAME'] ?? $env['VEHICLE_WRITE_DB_NAME'] ?? null;
        $username = $env['ERP_WRITE_DB_USERNAME'] ?? $env['VEHICLE_WRITE_DB_USERNAME'] ?? null;
        $password = $env['ERP_WRITE_DB_PASSWORD'] ?? $env['ERPE_WRITE_DB_PASSWORD'] ?? $env['VEHICLE_WRITE_DB_PASSWORD'] ?? null;

        if (!is_string($host) || trim($host) !== $host || !self::isValidHost($host)) {
            throw new InvalidArgumentException('Invalid or missing configuration: ERP_WRITE_DB_HOST.');
        }
        if (!is_string($portValue) || preg_match('/\A[0-9]{1,5}\z/', $portValue) !== 1) {
            throw new InvalidArgumentException('Invalid or missing configuration: ERP_WRITE_DB_PORT.');
        }
        $port = (int) $portValue;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid configuration: ERP_WRITE_DB_PORT.');
        }
        if (!is_string($database) || $database !== 'kpattgroup_admin') {
            throw new InvalidArgumentException('Invalid or missing configuration: ERP_WRITE_DB_NAME.');
        }
        if (!is_string($username) || $username !== 'kpattgroup_vehicle' || preg_match('/[\x00-\x1f\x7f]/', $username)) {
            throw new InvalidArgumentException('Invalid or missing configuration: ERP_WRITE_DB_USERNAME.');
        }
        if (!is_string($password) || $password === '') {
            throw new InvalidArgumentException('Missing required configuration: ERP_WRITE_DB_PASSWORD.');
        }

        return new self($host, $port, $database, $username, $password);
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function database(): string
    {
        return $this->database;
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
