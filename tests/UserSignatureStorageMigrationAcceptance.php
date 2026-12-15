<?php

declare(strict_types=1);

/**
 * Opt-in MariaDB acceptance/regression test for signature storage migration.
 * This file intentionally does not use the *Test.php suffix and is not part
 * of the default unit suite. Run only with the named disposable local schema.
 */
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/signature_storage.php';
require_once __DIR__ . '/../objects/UserSignatureFileStorage.php';

const SIGNATURE_MIGRATION_TEST_DATABASE = 'safeop_signature_test_18b7ab209d';
const SIGNATURE_MIGRATION_TEST_HOST = '127.0.0.1';
const SIGNATURE_MIGRATION_TEST_PORT = 3307;
const SIGNATURE_MIGRATION_TEST_STORAGE = 'C:\\Users\\pompu\\AppData\\Local\\Temp\\safeop-signature-storage-1e71bb5331bb438f856db9cf63c9e872';
const SIGNATURE_MIGRATION_TEST_TIMEOUT_SECONDS = 60;

function migrationTestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function migrationTestUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
}

function migrationTestCli(PDO $db, array $arguments): array
{
    $command = [PHP_BINARY, '-d', 'variables_order=EGPCS'];
    $preload = ini_get('auto_prepend_file');
    if (is_string($preload) && $preload !== '') {
        $command[] = '-d';
        $command[] = 'auto_prepend_file=' . $preload;
    }
    $command[] = __DIR__ . '/../database/user-signature-storage.php';
    foreach ($arguments as $argument) {
        $command[] = (string)$argument;
    }

    $stdoutPath = tempnam(sys_get_temp_dir(), 'sig-cli-out-');
    $stderrPath = tempnam(sys_get_temp_dir(), 'sig-cli-err-');
    if (!is_string($stdoutPath) || !is_string($stderrPath)) {
        throw new RuntimeException('Unable to create isolated CLI output files.');
    }

    $configuration = DatabaseConfig::fromEnvironment();
    $environment = array_merge(is_array(getenv()) ? getenv() : [], $_ENV, [
        'APP_ENV' => 'local',
        'SIGNATURE_STORAGE_CLI_DATABASE' => SIGNATURE_MIGRATION_TEST_DATABASE,
        'SIGNATURE_STORAGE_PATH' => SIGNATURE_MIGRATION_TEST_STORAGE,
        'DB_HOST' => SIGNATURE_MIGRATION_TEST_HOST,
        'DB_PORT' => (string)SIGNATURE_MIGRATION_TEST_PORT,
        'DB_USERNAME' => $configuration->username(),
        'DB_PASSWORD' => $configuration->password(),
    ]);
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['file', $stdoutPath, 'w'], 2 => ['file', $stderrPath, 'w']],
        $pipes,
        dirname(__DIR__),
        $environment
    );
    if (!is_resource($process)) {
        @unlink($stdoutPath);
        @unlink($stderrPath);
        throw new RuntimeException('Unable to start migration CLI process.');
    }
    fclose($pipes[0]);

    $deadline = microtime(true) + SIGNATURE_MIGRATION_TEST_TIMEOUT_SECONDS;
    $exitCode = null;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int)$status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process);
            $exitCode = 124;
            break;
        }
        usleep(100000);
    } while (true);

    $closeCode = proc_close($process);
    if ($exitCode === null || $exitCode < 0) {
        $exitCode = $closeCode;
    }
    $stdout = is_file($stdoutPath) ? (string)file_get_contents($stdoutPath) : '';
    $stderr = is_file($stderrPath) ? (string)file_get_contents($stderrPath) : '';
    @unlink($stdoutPath);
    @unlink($stderrPath);

    $counts = [];
    foreach (['total', 'legacy', 'valid', 'missing', 'invalid_metadata', 'partial', 'invalid_blob', 'size_mismatch', 'mime_mismatch', 'hash_mismatch', 'blocked', 'eligible', 'reconciliation', 'repaired'] as $key) {
        if (preg_match('/^' . preg_quote($key, '/') . '=([0-9]+)\r?$/m', $stdout, $match) === 1) {
            $counts[$key] = (int)$match[1];
        }
    }
    return ['exit' => $exitCode, 'counts' => $counts, 'stdout' => trim($stdout), 'stderr' => trim($stderr)];
}

function migrationTestExpectCli(array $result, int $exit, array $counts, string $label): void
{
    $summary = [];
    foreach ($result['counts'] as $key => $value) {
        $summary[] = $key . '=' . $value;
    }
    echo $label . ' exit=' . $result['exit'] . ' ' . implode(' ', $summary) . PHP_EOL;
    migrationTestAssert($result['exit'] === $exit, $label . ' returned unexpected exit code.');
    foreach ($counts as $key => $value) {
        migrationTestAssert(($result['counts'][$key] ?? null) === $value, $label . ' reported incorrect ' . $key . ' count. Output: ' . $result['stdout']);
    }
}

function migrationTestMakeImage(string $mime, int $seed): string
{
    if (!function_exists('imagecreatetruecolor')) {
        throw new RuntimeException('GD is required by this opt-in test to generate synthetic images.');
    }
    $image = imagecreatetruecolor(3, 2);
    if ($image === false) {
        throw new RuntimeException('Unable to allocate synthetic image.');
    }
    $color = imagecolorallocate($image, ($seed * 47) % 255, ($seed * 83) % 255, ($seed * 131) % 255);
    imagefill($image, 0, 0, $color);
    ob_start();
    $written = $mime === 'image/png' ? imagepng($image) : imagejpeg($image, null, 85);
    $bytes = ob_get_clean();
    imagedestroy($image);
    if (!$written || !is_string($bytes) || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
        throw new RuntimeException('Unable to create a valid synthetic ' . $mime . ' fixture.');
    }
    $info = getimagesizefromstring($bytes);
    if (!is_array($info) || ($info['mime'] ?? null) !== $mime) {
        throw new RuntimeException('Synthetic image structure validation failed.');
    }
    return $bytes;
}

function migrationTestSnapshot(PDO $db, string $storage, int $id): array
{
    $statement = $db->prepare('SELECT ID, signature_image, signature_filename, file_size, mime_type, CDATE, UDATE FROM user_signatures WHERE ID = :id');
    $statement->execute([':id' => $id]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        throw new RuntimeException('Synthetic migration fixture was not found.');
    }
    $blob = $row['signature_image'];
    $snapshot = [
        'id' => (int)$row['ID'],
        'blob_sha' => hash('sha256', $blob),
        'blob_bytes' => strlen($blob),
        'filename' => $row['signature_filename'],
        'file_size' => $row['file_size'] === null ? null : (int)$row['file_size'],
        'mime_type' => $row['mime_type'],
        'CDATE' => $row['CDATE'],
        'UDATE' => $row['UDATE'],
        'file_exists' => false,
        'file_sha' => null,
        'file_bytes' => null,
    ];
    if (is_string($snapshot['filename']) && preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/', $snapshot['filename']) === 1) {
        $path = $storage . DIRECTORY_SEPARATOR . $snapshot['filename'];
        $snapshot['file_exists'] = is_file($path) && !is_link($path);
        if ($snapshot['file_exists']) {
            $snapshot['file_sha'] = hash_file('sha256', $path);
            $snapshot['file_bytes'] = filesize($path);
        }
    }
    return $snapshot;
}

function migrationTestAllRows(PDO $db): array
{
    $rows = $db->query('SELECT ID, SHA2(signature_image, 256) AS blob_sha, signature_filename, file_size, mime_type, CDATE, UDATE FROM user_signatures ORDER BY ID')->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static function (array $row): array {
        return [
            'ID' => (int)$row['ID'],
            'blob_sha' => strtolower((string)$row['blob_sha']),
            'signature_filename' => $row['signature_filename'],
            'file_size' => $row['file_size'] === null ? null : (int)$row['file_size'],
            'mime_type' => $row['mime_type'],
            'CDATE' => $row['CDATE'],
            'UDATE' => $row['UDATE'],
        ];
    }, $rows);
}

function migrationTestFileManifest(string $storage): array
{
    $manifest = [];
    foreach (scandir($storage) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $storage . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || is_link($path)) {
            continue;
        }
        $manifest[$name] = ['bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)];
    }
    ksort($manifest);
    return $manifest;
}

function migrationTestInsertLegacy(PDO $db, string $email, string $objectId, string $name, string $image, string $mime, string $created, string $updated): int
{
    $statement = $db->prepare(
        'INSERT INTO user_signatures (email, m365_oid, signature_name, signature_image, signature_filename, file_size, mime_type, CDATE, UDATE) ' .
        'VALUES (:email, :oid, :name, :image, NULL, NULL, :mime, :cdate, :udate)'
    );
    $statement->bindValue(':email', $email, PDO::PARAM_STR);
    $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
    $statement->bindValue(':name', $name, PDO::PARAM_STR);
    $statement->bindValue(':image', $image, PDO::PARAM_LOB);
    $statement->bindValue(':mime', $mime, PDO::PARAM_STR);
    $statement->bindValue(':cdate', $created, PDO::PARAM_STR);
    $statement->bindValue(':udate', $updated, PDO::PARAM_STR);
    $statement->execute();
    return (int)$db->lastInsertId();
}

try {
    $config = DatabaseConfig::fromEnvironment();
    $database = $_ENV['SIGNATURE_STORAGE_CLI_DATABASE'] ?? '';
    $storage = SignatureStorageConfig::path($_ENV);
    migrationTestAssert(($_ENV['APP_ENV'] ?? '') === 'local', 'APP_ENV must be local.');
    migrationTestAssert($config->host() === SIGNATURE_MIGRATION_TEST_HOST && $config->port() === SIGNATURE_MIGRATION_TEST_PORT, 'Refusing non-local database target.');
    migrationTestAssert($database === SIGNATURE_MIGRATION_TEST_DATABASE, 'Refusing a database other than the named disposable schema.');
    $normalizedStorage = strtolower(str_replace('/', '\\', rtrim($storage, '\\/')));
    $normalizedExpectedStorage = strtolower(str_replace('/', '\\', rtrim(SIGNATURE_MIGRATION_TEST_STORAGE, '\\/')));
    migrationTestAssert($normalizedStorage === $normalizedExpectedStorage, 'Refusing an unexpected signature storage directory.');
    migrationTestAssert(SignatureStorageConfig::mode($_ENV) === 'blob' && !SignatureStorageConfig::dualWriteEnabled($_ENV), 'The test requires BLOB mode with dual-write disabled.');
    migrationTestAssert(is_dir($storage) && !is_link($storage), 'Disposable storage directory is unavailable.');

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config->host(), $config->port(), $database);
    $db = new PDO($dsn, $config->username(), $config->password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    migrationTestAssert((int)$db->query('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $db->quote($database))->fetchColumn() === 1, 'Disposable schema identity check failed.');
    $tableColumns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = " . $db->quote($database) . " AND TABLE_NAME = 'user_signatures'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['signature_image', 'signature_filename', 'file_size', 'mime_type', 'CDATE', 'UDATE'] as $column) {
        migrationTestAssert(in_array($column, $tableColumns, true), 'Required test schema column missing: ' . $column);
    }

    $baseline = migrationTestCli($db, ['verify', '--batch-size=1']);
    migrationTestExpectCli($baseline, 0, ['blocked' => 0, 'invalid_blob' => 0], 'Baseline verify');
    $baseCount = (int)$db->query('SELECT COUNT(*) FROM user_signatures')->fetchColumn();
    $pendingLegacy = (int)$db->query('SELECT COUNT(*) FROM user_signatures WHERE signature_filename IS NULL AND file_size IS NULL')->fetchColumn();
    migrationTestAssert($pendingLegacy === 0, 'Existing legacy rows must be migrated before this acceptance run.');
    $baseRows = migrationTestAllRows($db);
    $baseFiles = migrationTestFileManifest($storage);

    $fixtures = [];
    $images = [
        ['image/png', migrationTestMakeImage('image/png', 1)],
        ['image/png', migrationTestMakeImage('image/png', 2)],
        ['image/jpeg', migrationTestMakeImage('image/jpeg', 3)],
        ['image/jpeg', migrationTestMakeImage('image/jpeg', 4)],
    ];
    foreach ($images as $index => [$mime, $bytes]) {
        $id = migrationTestInsertLegacy(
            $db,
            'signature-migration-' . bin2hex(random_bytes(8)) . '@example.invalid',
            migrationTestUuid(),
            'Synthetic migration fixture ' . ($index + 1),
            $bytes,
            $mime,
            sprintf('2026-01-01 00:00:%02d', $index + 1),
            sprintf('2026-01-01 00:01:%02d', $index + 1)
        );
        $fixtures[] = ['id' => $id, 'mime' => $mime, 'blob_sha' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];
    }

    $afterInsertCount = (int)$db->query('SELECT COUNT(*) FROM user_signatures')->fetchColumn();
    migrationTestAssert($afterInsertCount === $baseCount + 4, 'Synthetic legacy record insert count mismatch.');
    $migration = migrationTestCli($db, ['migrate', '--execute', '--maintenance-window=ACK', '--batch-size=1']);
    migrationTestExpectCli($migration, 0, [
        'total' => $baseCount + 4,
        'legacy' => 4,
        'eligible' => 4,
        'repaired' => 4,
        'blocked' => 0,
        'invalid_blob' => 0,
        'missing' => 0,
    ], 'Legacy batch migration');

    $fixtureSnapshots = [];
    $fixtureNames = [];
    foreach ($fixtures as $fixture) {
        $snapshot = migrationTestSnapshot($db, $storage, $fixture['id']);
        migrationTestAssert($snapshot['blob_sha'] === $fixture['blob_sha'], 'Migration changed a fixture BLOB.');
        migrationTestAssert($snapshot['file_exists'] && $snapshot['file_sha'] === $fixture['blob_sha'], 'Migrated file does not match its BLOB.');
        migrationTestAssert($snapshot['file_size'] === $fixture['bytes'] && $snapshot['file_bytes'] === $fixture['bytes'], 'Migrated file size mismatch.');
        migrationTestAssert($snapshot['CDATE'] === sprintf('2026-01-01 00:00:%02d', array_search($fixture, $fixtures, true) + 1), 'Migration changed CDATE.');
        migrationTestAssert($snapshot['UDATE'] === sprintf('2026-01-01 00:01:%02d', array_search($fixture, $fixtures, true) + 1), 'Migration changed UDATE.');
        migrationTestAssert(!in_array($snapshot['filename'], $fixtureNames, true), 'Duplicate immutable filename generated.');
        $fixtureNames[] = $snapshot['filename'];
        $fixtureSnapshots[$fixture['id']] = $snapshot;
    }
    migrationTestAssert(count($fixtureNames) === 4, 'Not every legacy row was migrated exactly once.');

    $filesAfterMigration = migrationTestFileManifest($storage);
    migrationTestAssert(count($filesAfterMigration) === count($baseFiles) + 4, 'Migration created an unexpected number of files.');
    $idempotent = migrationTestCli($db, ['migrate', '--execute', '--maintenance-window=ACK', '--batch-size=1']);
    migrationTestExpectCli($idempotent, 0, [
        'total' => $baseCount + 4,
        'legacy' => 0,
        'eligible' => 0,
        'repaired' => 0,
        'valid' => $baseCount + 4,
    ], 'Idempotent migration rerun');
    migrationTestAssert(migrationTestFileManifest($storage) === $filesAfterMigration, 'Idempotent rerun changed storage files.');
    foreach ($fixtures as $fixture) {
        migrationTestAssert(migrationTestSnapshot($db, $storage, $fixture['id']) === $fixtureSnapshots[$fixture['id']], 'Idempotent rerun changed fixture metadata or timestamps.');
    }

    $recoverId = $fixtures[0]['id'];
    $blockedId = $fixtures[1]['id'];
    $recoverBefore = migrationTestSnapshot($db, $storage, $recoverId);
    $blockedBefore = migrationTestSnapshot($db, $storage, $blockedId);
    $quarantine = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-t25-missing-' . bin2hex(random_bytes(8));
    if (!mkdir($quarantine, 0700)) {
        throw new RuntimeException('Unable to create isolated reconciliation quarantine.');
    }
    $oldFile = $storage . DIRECTORY_SEPARATOR . $recoverBefore['filename'];
    $quarantinedFile = $quarantine . DIRECTORY_SEPARATOR . $recoverBefore['filename'];
    migrationTestAssert(rename($oldFile, $quarantinedFile), 'Unable to move synthetic file into quarantine.');
    migrationTestAssert(hash_file('sha256', $quarantinedFile) === $recoverBefore['blob_sha'], 'Quarantined synthetic file hash mismatch.');

    $mimeUpdate = $db->prepare('UPDATE user_signatures SET mime_type = :mime WHERE ID = :id');
    $mimeUpdate->execute([':mime' => 'image/jpeg', ':id' => $blockedId]);
    $blockedCondition = migrationTestSnapshot($db, $storage, $blockedId);
    migrationTestAssert($blockedCondition['mime_type'] === 'image/jpeg' && $blockedCondition['blob_sha'] === $blockedBefore['blob_sha'], 'Blocked fixture setup failed.');
    $recoverCondition = migrationTestSnapshot($db, $storage, $recoverId);
    migrationTestAssert(!$recoverCondition['file_exists'], 'Missing-file fixture setup failed.');
    $conditionRows = migrationTestAllRows($db);
    $conditionFiles = migrationTestFileManifest($storage);

    $mixedDryRun = migrationTestCli($db, ['reconcile', '--dry-run', '--batch-size=1']);
    migrationTestExpectCli($mixedDryRun, 2, ['missing' => 1, 'mime_mismatch' => 1, 'blocked' => 1, 'repaired' => 0], 'Mixed reconciliation dry-run');
    migrationTestAssert(migrationTestAllRows($db) === $conditionRows, 'Mixed reconciliation dry-run mutated database state.');
    migrationTestAssert(migrationTestFileManifest($storage) === $conditionFiles, 'Mixed reconciliation dry-run mutated storage.');

    $mixed = migrationTestCli($db, ['reconcile', '--execute', '--maintenance-window=ACK', '--batch-size=1']);
    migrationTestExpectCli($mixed, 2, ['total' => $baseCount + 4, 'missing' => 1, 'mime_mismatch' => 1, 'blocked' => 1, 'repaired' => 1], 'Mixed reconciliation execution');
    $recoverAfter = migrationTestSnapshot($db, $storage, $recoverId);
    $blockedAfter = migrationTestSnapshot($db, $storage, $blockedId);
    migrationTestAssert($recoverAfter['filename'] !== $recoverCondition['filename'], 'Recoverable record did not receive an immutable replacement filename.');
    migrationTestAssert($recoverAfter['file_exists'] && $recoverAfter['file_sha'] === $recoverAfter['blob_sha'], 'Recoverable record file/BLOB integrity mismatch.');
    migrationTestAssert($recoverAfter['blob_sha'] === $recoverCondition['blob_sha'] && $recoverAfter['CDATE'] === $recoverCondition['CDATE'] && $recoverAfter['UDATE'] === $recoverCondition['UDATE'], 'Recovery changed BLOB or business timestamps.');
    migrationTestAssert(is_file($quarantinedFile) && hash_file('sha256', $quarantinedFile) === $recoverBefore['blob_sha'], 'Quarantined obsolete file changed.');
    migrationTestAssert($blockedAfter === $blockedCondition, 'Blocked MIME-mismatch record was modified during mixed reconciliation.');

    $restoreBlocked = $db->prepare('UPDATE user_signatures SET mime_type = :mime, UDATE = :udate WHERE ID = :id');
    $restoreBlocked->execute([':mime' => $blockedBefore['mime_type'], ':udate' => $blockedBefore['UDATE'], ':id' => $blockedId]);
    $finalVerify = migrationTestCli($db, ['verify', '--batch-size=1']);
    migrationTestExpectCli($finalVerify, 0, ['total' => $baseCount + 4, 'valid' => $baseCount + 4, 'blocked' => 0, 'invalid_blob' => 0], 'Final verify after restoring blocked fixture');

    echo "Signature migration acceptance passed.\n";
    echo 'Synthetic legacy records migrated: 4; CLI batch size: 1; idempotent rerun: repaired=0; mixed reconciliation: repaired=1, blocked=1, exit=2.' . PHP_EOL;
    echo 'Quarantined obsolete file preserved at: ' . $quarantinedFile . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Signature migration acceptance failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
