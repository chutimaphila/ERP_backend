<?php

declare(strict_types=1);

final class SignatureStorageCliTarget
{
    public const APPLICATION_DATABASE = 'kpattgroup_user';

    public static function resolve(
        bool $applicationAcknowledged,
        string $appEnvironment,
        string $host,
        int $port,
        string $configuredTestDatabase
    ): string {
        if ($applicationAcknowledged) {
            if ($appEnvironment !== 'local' || $host !== '127.0.0.1' || $port !== 3307) {
                throw new RuntimeException('Application migration is restricted to local 127.0.0.1:3307.');
            }

            return self::APPLICATION_DATABASE;
        }

        if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true) || $port !== 3307) {
            throw new RuntimeException('Refusing non-authorized database target.');
        }
        if (preg_match('/\Asafeop_signature_test_[a-z0-9_]{1,32}\z/', $configuredTestDatabase) !== 1) {
            throw new RuntimeException('An isolated test database name is required.');
        }

        return $configuredTestDatabase;
    }

    public static function assertApplicationWriteAuthorized(
        bool $applicationAcknowledged,
        bool $execute,
        bool $maintenanceAcknowledged,
        ?string $backupFile,
        ?string $backupSha256,
        ?string $restoredBackupSchema
    ): void {
        if (!$execute) {
            return;
        }
        if (!$applicationAcknowledged || !$maintenanceAcknowledged) {
            throw new RuntimeException('Application writes require application and maintenance acknowledgements.');
        }
        if (!is_string($backupFile) || $backupFile === '' || !is_string($backupSha256) || preg_match('/\A[a-f0-9]{64}\z/', $backupSha256) !== 1) {
            throw new RuntimeException('A verified backup file and SHA-256 are required.');
        }
        if (!is_string($restoredBackupSchema) || preg_match('/\Asafeop_signature_test_restore_[a-z0-9]{10,32}\z/', $restoredBackupSchema) !== 1) {
            throw new RuntimeException('A restored disposable backup schema is required.');
        }
    }
}
