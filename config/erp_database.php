<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/database_config.php';
require_once __DIR__ . '/vehicle_write_database_config.php';

class Database
{
    private static array $connections = [];
    private static ?PDO $vehicleWriteConnection = null;
    private static ?PDO $userAccessWriteConnection = null;
    private static ?PDO $accountConnection = null;

    private const ALLOWED_DATABASES = [
        'kpattgroup_admin',
        'kpattgroup_checkin',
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

    /**
     * The Account department's own database, through its own account (ACCOUNT_DB_*), which has no other database.
     * No fallback to DB_USERNAME: that would quietly undo the separation (user decision 2026-12-28).
     */
    public static function connectAccount(): PDO
    {
        if (self::$accountConnection instanceof PDO) {
            return self::$accountConnection;
        }
        $env = $_ENV;
        $configuration = DatabaseConfig::fromEnvironment([
            'DB_HOST' => $env['ACCOUNT_DB_HOST'] ?? $env['DB_HOST'] ?? null,
            'DB_PORT' => $env['ACCOUNT_DB_PORT'] ?? $env['DB_PORT'] ?? '3306',
            'DB_USERNAME' => $env['ACCOUNT_DB_USERNAME'] ?? null,
            'DB_PASSWORD' => $env['ACCOUNT_DB_PASSWORD'] ?? '',
        ] + $env);
        try {
            self::$accountConnection = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=kpattgroup_account;charset=utf8mb4', $configuration->host(), $configuration->port()),
                $configuration->username(),
                $configuration->password(),
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT => 5,
                ]
            );
        } catch (PDOException $exception) {
            // Do not chain the driver exception: it can contain connection details.
            throw new RuntimeException('Unable to connect to the account database.');
        }
        return self::$accountConnection;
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

    /**
     * Least-privilege connection used only to write user_customer_access in kpattgroup_user.
     * Needs INSERT/UPDATE on that one table; never reuse the SELECT-only account.
     */
    public static function connectUserAccessWrite(): PDO
    {
        if (self::$userAccessWriteConnection instanceof PDO) {
            return self::$userAccessWriteConnection;
        }

        // Falls back to the ERP_WRITE_DB_* account when OP_ACCESS_WRITE_DB_* is not set.
        // The database is always kpattgroup_user, whatever ERP_WRITE_DB_NAME says.
        $env = $_ENV;
        $host = $env['OP_ACCESS_WRITE_DB_HOST'] ?? $env['ERP_WRITE_DB_HOST'] ?? null;
        $port = $env['OP_ACCESS_WRITE_DB_PORT'] ?? $env['ERP_WRITE_DB_PORT'] ?? null;
        $username = $env['OP_ACCESS_WRITE_DB_USERNAME'] ?? $env['ERP_WRITE_DB_USERNAME'] ?? null;
        $password = $env['OP_ACCESS_WRITE_DB_PASSWORD'] ?? $env['ERP_WRITE_DB_PASSWORD']
            ?? $env['ERPE_WRITE_DB_PASSWORD'] ?? null;
        if (!is_string($host) || preg_match('/\A[A-Za-z0-9.:-]{1,253}\z/', $host) !== 1
            || !is_string($port) || preg_match('/\A[0-9]{1,5}\z/', $port) !== 1
            || !is_string($username) || $username === '' || !is_string($password)) {
            throw new RuntimeException('OP access write database is not configured.');
        }

        try {
            self::$userAccessWriteConnection = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=kpattgroup_user;charset=utf8mb4', $host, (int) $port),
                $username,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT => 5,
                ]
            );
        } catch (PDOException $exception) {
            // Do not chain the driver exception: it can contain connection details.
            throw new RuntimeException('Unable to connect to the OP access write database.');
        }

        return self::$userAccessWriteConnection;
    }
}
