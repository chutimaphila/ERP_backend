<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/signature_storage.php';
require_once __DIR__ . '/../objects/UserSignatureFileStorage.php';
require_once __DIR__ . '/../objects/UserSignatureRequest.php';
require_once __DIR__ . '/SignatureStorageCliTarget.php';

function signatureCliUsage(): void
{
    fwrite(STDERR, "Usage: php database/user-signature-storage.php <migrate|verify|reconcile|restore-blobs> [--dry-run|--execute] [--batch-size=1..500] [--maintenance-window=ACK] [--application-database=ACK]\n");
    fwrite(STDERR, "Application writes additionally require --backup-file=PATH --backup-sha256=HEX --verified-backup-schema=safeop_signature_test_restore_<id>.\n");
}

function signatureCliArgs(array $argv): array
{
    $operation = $argv[1] ?? '';
    if (!in_array($operation, ['migrate', 'verify', 'reconcile', 'restore-blobs'], true)) throw new InvalidArgumentException('Unsupported operation.');
    $execute = false; $batchSize = 50; $ack = false; $applicationAcknowledged = false;
    $backupFile = null; $backupSha256 = null; $restoredBackupSchema = null;
    foreach (array_slice($argv, 2) as $argument) {
        if ($argument === '--execute') $execute = true;
        elseif ($argument === '--dry-run') $execute = false;
        elseif ($argument === '--maintenance-window=ACK') $ack = true;
        elseif ($argument === '--application-database=ACK') $applicationAcknowledged = true;
        elseif (strncmp($argument, '--backup-file=', strlen('--backup-file=')) === 0) $backupFile = substr($argument, strlen('--backup-file='));
        elseif (preg_match('/\A--backup-sha256=([a-f0-9]{64})\z/', $argument, $match)) $backupSha256 = $match[1];
        elseif (preg_match('/\A--verified-backup-schema=(safeop_signature_test_restore_[a-z0-9]{10,32})\z/', $argument, $match)) $restoredBackupSchema = $match[1];
        elseif (preg_match('/\A--batch-size=([0-9]{1,3})\z/', $argument, $match)) { $batchSize = (int)$match[1]; if ($batchSize < 1 || $batchSize > 500) throw new InvalidArgumentException('Invalid batch size.'); }
        else throw new InvalidArgumentException('Unsupported argument.');
    }
    if ($operation === 'verify' && $execute) throw new InvalidArgumentException('verify is always read-only.');
    if ($execute && !$ack) throw new InvalidArgumentException('Execution requires --maintenance-window=ACK.');
    return [$operation, $execute, $batchSize, $ack, $applicationAcknowledged, $backupFile, $backupSha256, $restoredBackupSchema];
}

function signatureCliBackupSnapshot(PDO $db, string $database): array
{
    if (preg_match('/\Asafeop_signature_test_restore_[a-z0-9]{10,32}\z/', $database) !== 1) {
        throw new RuntimeException('Restored backup schema is not an authorized disposable target.');
    }
    $exists = $db->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :schema');
    $exists->execute([':schema' => $database]);
    if ((int)$exists->fetchColumn() !== 1) throw new RuntimeException('Restored backup schema is unavailable.');
    $table = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = 'user_signatures'");
    $table->execute([':schema' => $database]);
    if ((int)$table->fetchColumn() !== 1) throw new RuntimeException('Restored backup table is unavailable.');
    $query = 'SELECT ID, email, m365_oid, SHA2(signature_image, 256) AS blob_sha, signature_name, mime_type, CDATE, UDATE FROM `' . $database . '`.user_signatures ORDER BY ID';
    $rows = $db->query($query)->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn (array $row): array => [
        (string)$row['ID'],
        (string)$row['email'],
        (string)$row['m365_oid'],
        $row['blob_sha'] === null ? null : strtolower((string)$row['blob_sha']),
        (string)$row['signature_name'],
        (string)$row['mime_type'],
        (string)$row['CDATE'],
        (string)$row['UDATE'],
    ], $rows);
}

function signatureCliAssertVerifiedBackup(PDO $applicationDb, string $backupFile, string $backupSha256, string $restoredBackupSchema, string $repositoryRoot): void
{
    $absoluteBackupPath = DIRECTORY_SEPARATOR === '\\'
        ? preg_match('/\A[A-Za-z]:[\\\\\/]/', $backupFile) === 1
        : strncmp($backupFile, '/', 1) === 0;
    if (!$absoluteBackupPath) {
        throw new RuntimeException('Backup path must be absolute.');
    }
    if (preg_match('/\.sql\z/i', $backupFile) !== 1 || is_link($backupFile) || !is_file($backupFile)) {
        throw new RuntimeException('A regular SQL backup file is required.');
    }
    $realBackup = realpath($backupFile);
    $realRepository = realpath($repositoryRoot);
    if (!is_string($realBackup) || !is_string($realRepository)) throw new RuntimeException('Backup path could not be canonicalized.');
    $normalizedBackup = strtolower(str_replace('\\', '/', $realBackup));
    $normalizedRepository = strtolower(rtrim(str_replace('\\', '/', $realRepository), '/') . '/');
    if (strncmp($normalizedBackup, $normalizedRepository, strlen($normalizedRepository)) === 0 || preg_match('~/public_html(?:/|$)~i', $normalizedBackup) === 1) {
        throw new RuntimeException('Backup must be outside the repository and public web roots.');
    }
    $actualHash = hash_file('sha256', $realBackup);
    if (!is_string($actualHash) || !hash_equals($backupSha256, strtolower($actualHash))) {
        throw new RuntimeException('Backup SHA-256 does not match the supplied verification value.');
    }
    if ($restoredBackupSchema === SignatureStorageCliTarget::APPLICATION_DATABASE) {
        throw new RuntimeException('Backup restore schema must be separate from the application database.');
    }
    $applicationRows = signatureCliBackupSnapshot($applicationDb, SignatureStorageCliTarget::APPLICATION_DATABASE);
    $restoredRows = signatureCliBackupSnapshot($applicationDb, $restoredBackupSchema);
    if ($applicationRows !== $restoredRows) throw new RuntimeException('Restored backup does not match the current application signature table.');
}

function signatureCliMime(string $bytes): ?string
{
    if ($bytes === '' || strlen($bytes) > UserSignatureRequest::MAX_IMAGE_BYTES) return null;
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if (!in_array($mime, ['image/png', 'image/jpeg'], true)) return null;
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || ($info['mime'] ?? null) !== $mime || ($info[0] * $info[1]) > UserSignatureRequest::MAX_IMAGE_PIXELS) return null;
    try {
        UserSignatureRequest::parse(json_encode(['signature_name'=>'Stored signature','signature_image'=>'data:'.$mime.';base64,'.base64_encode($bytes)], JSON_THROW_ON_ERROR));
    } catch (Throwable $exception) { return null; }
    return $mime;
}

function signatureCliCountInspection(array &$counts, string $status): void
{
    if ($status === 'missing') $key = 'missing';
    elseif ($status === 'corrupted_image') $key = 'corrupted_image';
    elseif ($status === 'size_mismatch') $key = 'size_mismatch';
    elseif ($status === 'mime_mismatch') $key = 'mime_mismatch';
    elseif ($status === 'invalid_metadata') $key = 'invalid_metadata';
    elseif ($status === 'unsafe_file') $key = 'unsafe_file';
    else $key = 'invalid_metadata';
    $counts[$key]++;
}

try {
    [$operation, $execute, $batchSize, $maintenanceAcknowledged, $applicationAcknowledged, $backupFile, $backupSha256, $restoredBackupSchema] = signatureCliArgs($argv);
    $dbConfig = DatabaseConfig::fromEnvironment();
    if (($_ENV['APP_ENV'] ?? '') !== 'local') throw new RuntimeException('Refusing non-local application environment.');
    $storage = new UserSignatureFileStorage(SignatureStorageConfig::path());
    $testDatabase = $_ENV['SIGNATURE_STORAGE_CLI_DATABASE'] ?? '';
    if (!is_string($testDatabase)) $testDatabase = '';
    $targetDatabase = SignatureStorageCliTarget::resolve($applicationAcknowledged, (string)($_ENV['APP_ENV'] ?? ''), $dbConfig->host(), (int)$dbConfig->port(), $testDatabase);
    if ($targetDatabase === SignatureStorageCliTarget::APPLICATION_DATABASE && $execute) {
        SignatureStorageCliTarget::assertApplicationWriteAuthorized($applicationAcknowledged, $execute, $maintenanceAcknowledged, $backupFile, $backupSha256, $restoredBackupSchema);
        if ($operation === 'migrate' && (SignatureStorageConfig::mode() !== 'blob' || SignatureStorageConfig::dualWriteEnabled() || SignatureStorageConfig::fileOnlyEnabled())) {
            throw new RuntimeException('Application BLOB migration requires BLOB mode with dual-write and file-only disabled.');
        }
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $dbConfig->host(), $dbConfig->port(), $targetDatabase);
    $db = new PDO($dsn, $dbConfig->username(), $dbConfig->password(), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $identity = $db->query('SELECT DATABASE() AS database_name, @@port AS port')->fetch(PDO::FETCH_ASSOC);
    if (!is_array($identity) || $identity['database_name'] !== $targetDatabase || (int)$identity['port'] !== 3307) throw new RuntimeException('Connected database identity check failed.');
    if ($targetDatabase === SignatureStorageCliTarget::APPLICATION_DATABASE && $execute) {
        signatureCliAssertVerifiedBackup($db, (string)$backupFile, (string)$backupSha256, (string)$restoredBackupSchema, dirname(__DIR__));
    }
    $columns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=" . $db->quote($targetDatabase) . " AND TABLE_NAME='user_signatures'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['signature_image','signature_filename','file_size','mime_type','signature_storage_mode','CDATE','UDATE'] as $required) if (!in_array($required, $columns, true)) throw new RuntimeException('Required signature storage schema is missing.');

    $counts = ['total'=>0,'legacy'=>0,'file_only'=>0,'valid'=>0,'missing'=>0,'corrupted_image'=>0,'invalid_metadata'=>0,'partial'=>0,'invalid_blob'=>0,'size_mismatch'=>0,'mime_mismatch'=>0,'hash_mismatch'=>0,'unsafe_file'=>0,'blocked'=>0,'eligible'=>0,'reconciliation'=>0,'repaired'=>0,'restored_blob'=>0];
    $lastId = 0;
    do {
        $select = $db->prepare('SELECT ID,signature_image,signature_filename,file_size,mime_type,signature_storage_mode,UDATE FROM user_signatures WHERE ID > :id ORDER BY ID LIMIT :lim');
        $select->bindValue(':id',$lastId,PDO::PARAM_INT); $select->bindValue(':lim',$batchSize,PDO::PARAM_INT); $select->execute(); $rows=$select->fetchAll();
        foreach ($rows as $row) {
            $lastId=(int)$row['ID']; $counts['total']++;
            $blob=$row['signature_image']; $filename=$row['signature_filename']; $size=$row['file_size']; $recordMode=$row['signature_storage_mode'];

            if ($recordMode === 'file_only') {
                $counts['file_only']++;
                if ($blob !== null || !is_string($filename) || !is_numeric($size) || preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/',$filename)!==1 || !in_array($row['mime_type'],['image/png','image/jpeg'],true)) {
                    $counts['invalid_metadata']++; $counts['blocked']++; continue;
                }
                $inspection=$storage->inspect($filename,(int)$size,$row['mime_type']);
                if (($inspection['status']??null)!=='valid') { signatureCliCountInspection($counts,(string)($inspection['status']??'invalid_metadata'));$counts['blocked']++;continue; }
                $counts['valid']++;
                if ($operation==='restore-blobs') $counts['eligible']++;
                continue;
            }

            if (!in_array($recordMode,['blob','dual'],true)) { $counts['invalid_metadata']++;$counts['blocked']++;continue; }
            if (!is_string($blob) || ($actualMime=signatureCliMime($blob))===null) { $counts['invalid_blob']++;$counts['blocked']++;continue; }
            if ($row['mime_type']!==$actualMime) { $counts['mime_mismatch']++;$counts['blocked']++;$counts['reconciliation']++;continue; }

            $needsRepair=false; $legacy=$recordMode==='blob' && $filename===null && $size===null;
            if ($legacy) { $counts['legacy']++; if($operation==='migrate')$counts['eligible']++; }
            if ($recordMode==='blob' && !$legacy) { $counts['invalid_metadata']++;$counts['blocked']++;continue; }
            if ($recordMode==='dual' && ($filename===null || $size===null)) {
                if (($filename===null)!==($size===null)) $counts['partial']++; else $counts['invalid_metadata']++;
                $counts['blocked']++;$counts['reconciliation']++;continue;
            }

            if ($recordMode==='dual') {
                if (!is_string($filename) || !is_numeric($size) || preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/',$filename)!==1) {
                    $counts['invalid_metadata']++;$counts['reconciliation']++;$needsRepair=true;
                } else {
                    $inspection=$storage->inspect($filename,(int)$size,$row['mime_type']);
                    if (($inspection['status']??null)!=='valid') { signatureCliCountInspection($counts,(string)($inspection['status']??'invalid_metadata'));$counts['reconciliation']++;$needsRepair=true; }
                    elseif ((int)$size!==strlen($blob)) { $counts['size_mismatch']++;$counts['reconciliation']++;$needsRepair=true; }
                    elseif (!hash_equals(hash('sha256',$blob),hash('sha256',$inspection['bytes']))) { $counts['hash_mismatch']++;$counts['reconciliation']++;$needsRepair=true; }
                    else $counts['valid']++;
                }
            }

            if ($operation==='restore-blobs') continue;
            if ($legacy && !($execute && $operation==='migrate')) continue;
            if (!($execute && (($operation==='migrate' && $legacy) || ($operation==='reconcile' && $needsRepair)))) continue;

            $newName=$storage->write($blob,$actualMime);
            try {
                $db->beginTransaction();
                $update=$db->prepare("UPDATE user_signatures SET signature_filename=:f,file_size=:s,signature_storage_mode='dual',UDATE=:u WHERE ID=:id AND signature_image=:b AND signature_storage_mode=:mode AND signature_filename <=> :oldfile AND file_size <=> :oldsize");
                $update->bindValue(':f',$newName);$update->bindValue(':s',strlen($blob),PDO::PARAM_INT);$update->bindValue(':u',$row['UDATE']);$update->bindValue(':id',$lastId,PDO::PARAM_INT);$update->bindValue(':b',$blob,PDO::PARAM_LOB);$update->bindValue(':mode',$recordMode);$update->bindValue(':oldfile',$filename);$update->bindValue(':oldsize',$size);$update->execute();
                if($update->rowCount()!==1)throw new RuntimeException('Source record changed during storage migration.');
                $db->commit();$counts['repaired']++;
            } catch (Throwable $exception) { if($db->inTransaction())$db->rollBack();throw new RuntimeException('Database update failed; immutable file retained for reconciliation.'); }
        }
    } while(count($rows)===$batchSize);

    if ($operation==='restore-blobs') {
        $rows=$db->query("SELECT ID,signature_filename,file_size,mime_type FROM user_signatures WHERE signature_storage_mode='file_only' AND signature_image IS NULL ORDER BY ID")->fetchAll();
        foreach($rows as $row){
            $inspection=$storage->inspect((string)$row['signature_filename'],(int)$row['file_size'],(string)$row['mime_type']);
            if(($inspection['status']??null)!=='valid'){signatureCliCountInspection($counts,(string)($inspection['status']??'invalid_metadata'));$counts['blocked']++;continue;}
            if(!$execute)continue;
            try{
                $db->beginTransaction();
                $restore=$db->prepare("UPDATE user_signatures SET signature_image=:blob,signature_storage_mode='dual',UDATE=UDATE WHERE ID=:id AND signature_image IS NULL AND signature_storage_mode='file_only' AND signature_filename=:filename AND file_size=:size AND mime_type=:mime");
                $restore->bindValue(':blob',$inspection['bytes'],PDO::PARAM_LOB);$restore->bindValue(':id',(int)$row['ID'],PDO::PARAM_INT);$restore->bindValue(':filename',$row['signature_filename']);$restore->bindValue(':size',(int)$row['file_size'],PDO::PARAM_INT);$restore->bindValue(':mime',$row['mime_type']);$restore->execute();
                if($restore->rowCount()!==1)throw new RuntimeException('File-only source changed during BLOB recovery.');$db->commit();$counts['restored_blob']++;
            }catch (Throwable $exception){if($db->inTransaction())$db->rollBack();throw new RuntimeException('BLOB recovery failed; file retained.');}
        }
    }

    foreach($counts as $key=>$value)echo $key.'='.$value.PHP_EOL;
    $integrityIssues=$counts['invalid_blob']||$counts['blocked']||$counts['partial']||$counts['invalid_metadata']||$counts['missing']||$counts['corrupted_image']||$counts['size_mismatch']||$counts['mime_mismatch']||$counts['hash_mismatch']||$counts['unsafe_file'];
    // A successful reconciliation can retain counters describing the defects it repaired.
    // Its exit status reflects unresolved/blocked records; verify remains the final integrity check.
    if($operation==='reconcile'&&$execute)$integrityIssues=$counts['blocked']>0;
    if($integrityIssues)exit(2);
    exit(0);
}catch (InvalidArgumentException $exception){signatureCliUsage();fwrite(STDERR,"Invalid CLI arguments.\n");exit(64);}
catch (Throwable $exception){fwrite(STDERR,"Signature storage CLI failed safely. Check local configuration/schema and retry.\n");exit(1);}
