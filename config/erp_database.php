<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/database_config.php';

class Database
{
    private static array $connections = [];

    private const ALLOWED_DATABASES = [
        'kpattgroup_admin',
        'kpattgroup_mk',
        'kpattgroup_op',
        'kpattgroup_user',
        'kpattgroup_vehicles',
    ];

    public static function connect(string $database): PDO
    {
        if (!in_array($database, self::ALLOWED_DATABASES, true)) {
            throw new InvalidArgumentException(
                'Database is not allowed.'
            );
        }

        if (isset(self::$connections[$database])) {
            return self::$connections[$database];
        }

        $configuration = DatabaseConfig::fromEnvironment();

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $configuration->host(),
            $configuration->port(),
            $database
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ];

        try {
            $pdo = new PDO(
                $dsn,
                $configuration->username(),
                $configuration->password(),
                $options
            );

            self::$connections[$database] = $pdo;

            return $pdo;
        } catch (PDOException $e) {
            error_log(
                '[Database Connection Error] ' .
                    $database . ': ' . $e->getMessage()
            );

            throw new RuntimeException(
                'Unable to connect to database: ' . $database,
                0,
                $e
            );
        }
    }
}
