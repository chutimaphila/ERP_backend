<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/database_config.php';
require_once __DIR__ . '/vehicle_write_database_config.php';

class Database
{
    private static array $connections = [];
    private static ?PDO $vehicleWriteConnection = null;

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

    public static function connectDriverWrite(): PDO
    {
        return self::connectVehicleWrite();
    }

    /** Open the isolated least-privilege connection used only for vehicle writes. */
    public static function connectVehicleWrite(): PDO
    {
        if (self::$vehicleWriteConnection instanceof PDO) {
            return self::$vehicleWriteConnection;
        }

        $configuration = VehicleWriteDatabaseConfig::fromEnvironment();
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $configuration->host(),
            $configuration->port(),
            $configuration->database()
        );
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ];

        try {
            self::$vehicleWriteConnection = new PDO(
                $dsn,
                $configuration->username(),
                $configuration->password(),
                $options
            );
        } catch (PDOException $exception) {
            // Do not log connection details or chain a driver exception containing them.
            throw new RuntimeException('Unable to connect to the vehicle write database.');
        }

        return self::$vehicleWriteConnection;
    }
}
