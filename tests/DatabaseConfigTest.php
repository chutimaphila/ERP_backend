<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database_config.php';

function databaseConfigAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function databaseConfigReject(array $environment, string $key, ?string $sensitiveValue = null): void
{
    try {
        DatabaseConfig::fromEnvironment($environment);
    } catch (InvalidArgumentException $exception) {
        databaseConfigAssert(str_contains($exception->getMessage(), $key), 'Wrong database configuration error.');
        if ($sensitiveValue !== null) {
            databaseConfigAssert(!str_contains($exception->getMessage(), $sensitiveValue), 'Configuration error exposed a value.');
        }
        return;
    }
    throw new RuntimeException('Invalid database configuration was accepted.');
}

$local = DatabaseConfig::fromEnvironment([
    'APP_ENV' => 'local',
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3307',
    'DB_USERNAME' => 'synthetic-user',
    'DB_PASSWORD' => '',
]);
databaseConfigAssert($local->host() === '127.0.0.1', 'Database host mismatch.');
databaseConfigAssert($local->port() === 3307, 'Database port mismatch.');
databaseConfigAssert($local->username() === 'synthetic-user', 'Database username mismatch.');
databaseConfigAssert($local->password() === '', 'Local empty database password was not preserved.');

$production = DatabaseConfig::fromEnvironment([
    'APP_ENV' => 'production',
    'DB_HOST' => 'db.example.test',
    'DB_USERNAME' => 'synthetic-user',
    'DB_PASSWORD' => 'synthetic-secret',
]);
databaseConfigAssert($production->port() === 3306, 'Default database port mismatch.');
databaseConfigAssert($production->password() === 'synthetic-secret', 'Database password was not preserved internally.');

databaseConfigReject([
    'APP_ENV' => 'production', 'DB_HOST' => 'db.example.test', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '',
], 'DB_PASSWORD');
databaseConfigReject([
    'APP_ENV' => 'local', 'DB_HOST' => 'db.example.test;dbname=other', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '',
], 'DB_HOST');
databaseConfigReject([
    'APP_ENV' => 'local', 'DB_HOST' => 'db.example.test', 'DB_USERNAME' => 'u', 'DB_PORT' => '65536',
], 'DB_PORT');
databaseConfigReject([
    'APP_ENV' => 'local', 'DB_HOST' => 'db.example.test', 'DB_USERNAME' => 'u', 'DB_PORT' => '1e3',
], 'DB_PORT');
databaseConfigReject([
    'APP_ENV' => 'unknown', 'DB_HOST' => 'db.example.test', 'DB_USERNAME' => 'u',
], 'APP_ENV');

echo "DatabaseConfig tests passed.\n";
