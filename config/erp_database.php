<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

class Database
{
    private static array $connections = [];

    private const ALLOWED_DATABASES = [
        'kpattgroup_admin',
        'kpattgroup_mk',
        'kpattgroup_op',
        'kpattgroup_user',
        'kpattgroup_vehicles',
        'kpattgroup_safety',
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

        $host = $_ENV['DB_HOST'] ?? '';
        $port = $_ENV['DB_PORT'] ?? '3306';
        $username = $_ENV['DB_USERNAME'] ?? '';
        $password = $_ENV['DB_PASSWORD'] ?? '';

        if ($host === '' || $username === '') {
            throw new RuntimeException(
                'Database environment variables are missing.'
            );
        }

        if (
            !ctype_digit((string) $port) ||
            (int) $port < 1 ||
            (int) $port > 65535
        ) {
            throw new RuntimeException('Invalid database port.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $host,
            $port,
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
                $username,
                $password,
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
