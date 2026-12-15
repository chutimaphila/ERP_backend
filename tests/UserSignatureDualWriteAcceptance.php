<?php

declare(strict_types=1);

/**
 * Opt-in HTTP/MariaDB integration test for dual-write Signature CRUD.
 * This file intentionally does not use the *Test.php suffix and is not part
 * of the default unit suite. It preserves its synthetic users, rows and files.
 */
$testEnvironment = [
    'APP_ENV' => 'local',
    'FRONTEND_URL' => 'http://localhost:3000',
    'ERP_API_BASE_URL' => 'https://erp.example.invalid',
    'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'true',
    'SESSION_NAME' => 'SAFEOP_SIGNATURE_ERP_TEST',
    'AUTH_LOCAL_PROFILE_SESSION_NAME' => 'SAFEOP_SIGNATURE_PROFILE_TEST',
    'AUTH_COOKIE_SECURE' => 'false',
    'MICROSOFT_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
    'MICROSOFT_CLIENT_ID' => '22222222-2222-4222-8222-222222222222',
    'SIGNATURE_STORAGE_MODE' => 'dual',
    'SIGNATURE_STORAGE_DUAL_WRITE_ENABLED' => 'true',
    'SIGNATURE_STORAGE_CLI_DATABASE' => 'safeop_signature_test_18b7ab209d',
    'SIGNATURE_STORAGE_PATH' => 'C:\\Users\\pompu\\AppData\\Local\\Temp\\safeop-signature-storage-1e71bb5331bb438f856db9cf63c9e872',
];
foreach ($testEnvironment as $name => $value) {
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
    putenv($name . '=' . $value);
}

require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../config/signature_storage.php';
require_once __DIR__ . '/../objects/UserSignatureRepository.php';
require_once __DIR__ . '/../objects/UserSignatureFileStorage.php';
require_once __DIR__ . '/../objects/UserSignatureRequest.php';

const SIGNATURE_DUAL_TEST_DATABASE = 'safeop_signature_test_18b7ab209d';
const SIGNATURE_DUAL_TEST_STORAGE = 'C:\\Users\\pompu\\AppData\\Local\\Temp\\safeop-signature-storage-1e71bb5331bb438f856db9cf63c9e872';

function dualTestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function dualTestUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
}

function dualTestImage(string $mime, int $seed): string
{
    if (!function_exists('imagecreatetruecolor')) {
        throw new RuntimeException('GD is required for synthetic Signature images.');
    }
    $image = imagecreatetruecolor(12, 10);
    if ($image === false) {
        throw new RuntimeException('Unable to allocate synthetic image.');
    }
    $color = imagecolorallocate($image, ($seed * 41) % 255, ($seed * 79) % 255, ($seed * 113) % 255);
    imagefill($image, 0, 0, $color);
    ob_start();
    $ok = $mime === 'image/png' ? imagepng($image) : imagejpeg($image, null, 88);
    $bytes = ob_get_clean();
    imagedestroy($image);
    if (!$ok || !is_string($bytes) || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
        throw new RuntimeException('Unable to create a valid synthetic ' . $mime . ' image.');
    }
    $info = getimagesizefromstring($bytes);
    if (!is_array($info) || ($info['mime'] ?? null) !== $mime) {
        throw new RuntimeException('Synthetic image structure validation failed.');
    }
    return $bytes;
}

function dualTestResponse(string $baseUrl, string $path, string $method, array &$cookies, ?string $body = null, ?string $csrf = null, array $extraHeaders = []): array
{
    $headers = ['Accept: application/json'];
    if (in_array($method, ['PUT', 'DELETE'], true)) {
        $headers[] = 'Origin: http://localhost:3000';
        if ($csrf !== null) {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
        }
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    foreach ($extraHeaders as $header) {
        if (is_string($header)) $headers[] = $header;
    }
    if ($cookies !== []) {
        $parts = [];
        foreach ($cookies as $name => $value) {
            $parts[] = $name . '=' . rawurlencode($value);
        }
        $headers[] = 'Cookie: ' . implode('; ', $parts);
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => 4,
        'max_redirects' => 0,
    ]]);
    $responseBody = file_get_contents($baseUrl . $path, false, $context);
    $responseHeaders = $http_response_header ?? [];
    dualTestAssert(is_string($responseBody), 'Loopback Signature HTTP request failed.');
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/\AHTTP\/\S+\s+(\d{3})/', $header, $match) === 1) {
            $status = (int)$match[1];
        }
        if (preg_match('/\ASet-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match) === 1) {
            $cookies[$match[1]] = rawurldecode($match[2]);
        }
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
}

function dualTestJson(array $response, int $status, string $label): array
{
    dualTestAssert($response['status'] === $status, $label . ' returned unexpected HTTP status.');
    try {
        $decoded = json_decode($response['body'], true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException($label . ' returned invalid JSON.');
    }
    dualTestAssert(is_array($decoded), $label . ' returned an invalid response object.');
    return $decoded;
}

function dualTestExpectSuccess(array $response, array $cookies, string $label): array
{
    $decoded = dualTestJson($response, 200, $label);
    dualTestAssert(($decoded['status'] ?? null) === 'success' && ($decoded['message'] ?? null) === 'Signature request completed.' && is_array($decoded['data'] ?? null), $label . ' changed the existing response envelope.');
    return $decoded['data'];
}

function dualTestRow(PDO $db, string $oid): ?array
{
    $statement = $db->prepare('SELECT ID, email, m365_oid, signature_image, signature_filename, file_size, mime_type, signature_name, CDATE, UDATE, signature_storage_mode FROM user_signatures WHERE m365_oid = :oid LIMIT 1');
    $statement->execute([':oid' => $oid]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function dualTestImageState(array $row, string $storage): array
{
    $blob = $row['signature_image'];
    $filename = $row['signature_filename'];
    $path = is_string($filename) ? $storage . DIRECTORY_SEPARATOR . $filename : null;
    return [
        'id' => (int)$row['ID'],
        'email' => $row['email'],
        'oid' => $row['m365_oid'],
        'blob_sha' => hash('sha256', $blob),
        'blob_bytes' => strlen($blob),
        'filename' => $filename,
        'file_size' => $row['file_size'] === null ? null : (int)$row['file_size'],
        'mime_type' => $row['mime_type'],
        'signature_name' => $row['signature_name'],
        'CDATE' => $row['CDATE'],
        'UDATE' => $row['UDATE'],
        'file_exists' => $path !== null && is_file($path) && !is_link($path),
        'file_sha' => $path !== null && is_file($path) && !is_link($path) ? hash_file('sha256', $path) : null,
        'file_bytes' => $path !== null && is_file($path) && !is_link($path) ? filesize($path) : null,
    ];
}

function dualTestRunCli(array $args, array $processEnvironment): array
{
    $command = [PHP_BINARY];
    $command[] = '-d';
    $command[] = 'variables_order=EGPCS';
    $preload = ini_get('auto_prepend_file');
    if (is_string($preload) && $preload !== '') {
        array_push($command, '-d', 'auto_prepend_file=' . $preload);
    }
    $command[] = __DIR__ . '/../database/user-signature-storage.php';
    foreach ($args as $arg) {
        $command[] = (string)$arg;
    }
    $stdout = tempnam(sys_get_temp_dir(), 'sig-dual-cli-out-');
    $stderr = tempnam(sys_get_temp_dir(), 'sig-dual-cli-err-');
    if (!is_string($stdout) || !is_string($stderr)) {
        throw new RuntimeException('Unable to create temporary CLI output files.');
    }
    $environment = array_filter($processEnvironment, static fn($value): bool => is_string($value));
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start final migration verify.');
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 30;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exit = (int)$status['exitcode'];
            break;
        }
        if (microtime(true) >= $deadline) {
            proc_terminate($process);
            $exit = 124;
            break;
        }
        usleep(100000);
    } while (true);
    $close = proc_close($process);
    if (!isset($exit) || $exit < 0) {
        $exit = $close;
    }
    $out = is_file($stdout) ? (string)file_get_contents($stdout) : '';
    @unlink($stdout);
    $err = is_file($stderr) ? (string)file_get_contents($stderr) : '';
    @unlink($stderr);
    return ['exit' => $exit, 'stdout' => trim($out), 'stderr' => trim($err), 'command' => $command];
}

function dualTestStartCliProcess(array $args, array $processEnvironment): array
{
    $command = [PHP_BINARY, '-d', 'variables_order=EGPCS', __DIR__ . '/../database/user-signature-storage.php'];
    foreach ($args as $arg) $command[] = (string)$arg;
    $stdout = tempnam(sys_get_temp_dir(), 'sig-dual-tx05-out-');
    $stderr = tempnam(sys_get_temp_dir(), 'sig-dual-tx05-err-');
    if (!is_string($stdout) || !is_string($stderr)) throw new RuntimeException('Unable to create TX-05 CLI log files.');
    $environment = array_filter($processEnvironment, static fn($value): bool => is_string($value));
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) {
        @unlink($stdout); @unlink($stderr);
        throw new RuntimeException('Unable to launch actual signature migration CLI.');
    }
    fclose($pipes[0]);
    return ['process' => $process, 'stdout_path' => $stdout, 'stderr_path' => $stderr, 'command' => $command, 'finished' => false];
}

function dualTestFinishCliProcess(array &$running, int $timeoutSeconds = 30): array
{
    $deadline = microtime(true) + $timeoutSeconds;
    $exit = null;
    do {
        $status = proc_get_status($running['process']);
        if (!$status['running']) { $exit = (int)$status['exitcode']; break; }
        if (microtime(true) >= $deadline) throw new RuntimeException('TX-05 migration CLI exceeded bounded wait.');
        usleep(50000);
    } while (true);
    $close = proc_close($running['process']);
    $running['finished'] = true;
    if ($exit < 0) $exit = $close;
    $stdout = is_file($running['stdout_path']) ? (string)file_get_contents($running['stdout_path']) : '';
    $stderr = is_file($running['stderr_path']) ? (string)file_get_contents($running['stderr_path']) : '';
    @unlink($running['stdout_path']); @unlink($running['stderr_path']);
    return ['exit' => $exit, 'stdout' => trim($stdout), 'stderr' => trim($stderr), 'command' => $running['command']];
}

function dualTestStopCliProcess(array &$running): void
{
    if (!($running['finished'] ?? true) && is_resource($running['process'])) {
        proc_terminate($running['process']);
        $deadline = microtime(true) + 3;
        do {
            $status = proc_get_status($running['process']);
            if (!$status['running']) break;
            usleep(50000);
        } while (microtime(true) < $deadline);
        if (($status['running'] ?? false) === true) proc_terminate($running['process'], 9);
        @proc_close($running['process']);
        $running['finished'] = true;
    }
    @unlink($running['stdout_path'] ?? '');
    @unlink($running['stderr_path'] ?? '');
}

function dualTestInnoDbWaitingUpdate(PDO $db): bool
{
    $rows = $db->query("SELECT trx_query FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $query) {
        if (is_string($query) && stripos($query, 'UPDATE user_signatures SET signature_filename') !== false) return true;
    }
    return false;
}

function dualTestProbeStaleMigrationUpdate(PDO $db, array $snapshot): int
{
    $db->beginTransaction();
    try {
        $statement = $db->prepare('UPDATE user_signatures SET signature_filename=:f,file_size=:s,UDATE=:u WHERE ID=:id AND signature_image=:b AND signature_filename <=> :oldfile AND file_size <=> :oldsize');
        $statement->bindValue(':f', '00000000000000000000000000000000.png');
        $statement->bindValue(':s', strlen($snapshot['signature_image']), PDO::PARAM_INT);
        $statement->bindValue(':u', $snapshot['UDATE']);
        $statement->bindValue(':id', (int)$snapshot['ID'], PDO::PARAM_INT);
        $statement->bindValue(':b', $snapshot['signature_image'], PDO::PARAM_LOB);
        $statement->bindValue(':oldfile', $snapshot['signature_filename']);
        $statement->bindValue(':oldsize', $snapshot['file_size']);
        $statement->execute();
        $affected = $statement->rowCount();
        $db->rollBack();
        return $affected;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function dualTestRunTx05(PDO $db, string $storage, array $childEnvironment, string $scenario): void
{
    dualTestAssert(in_array($scenario, ['TX-05A', 'TX-05B'], true), 'Unsupported TX-05 scenario.');
    $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . SIGNATURE_DUAL_TEST_DATABASE . "' AND TABLE_NAME = 'user_signatures'")->fetchColumn();
    dualTestAssert($engine === 'InnoDB', 'TX-05 requires the isolated user_signatures table to use InnoDB.');
    dualTestAssert((int)$db->query('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $db->quote(SIGNATURE_DUAL_TEST_DATABASE))->fetchColumn() === 1, 'TX-05 disposable schema identity check failed.');
    $preflightMigration = dualTestRunCli(['migrate', '--execute', '--maintenance-window=ACK', '--batch-size=1'], $childEnvironment);
    dualTestAssert($preflightMigration['exit'] === 0, $scenario . ' preflight migration did not drain prior synthetic legacy fixtures: ' . $preflightMigration['stderr']);

    $owner = ['email' => strtolower($scenario) . '-' . bin2hex(random_bytes(6)) . '@example.invalid', 'oid' => dualTestUuid(), 'name' => 'Synthetic ' . $scenario . ' Owner'];
    $user = $db->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:fullname, :role, :posit, :email, :oid)');
    $user->execute([':fullname' => $owner['name'], ':role' => 'Signature Test', ':posit' => 'Synthetic', ':email' => $owner['email'], ':oid' => $owner['oid']]);
    $initialBytes = dualTestImage('image/png', random_int(31, 99));
    (new UserSignatureRepository($db))->upsert($owner['email'], $owner['oid'], $owner['name'], $initialBytes, 'image/png');
    $snapshot = dualTestRow($db, $owner['oid']);
    dualTestAssert(is_array($snapshot) && $snapshot['signature_filename'] === null && $snapshot['file_size'] === null, $scenario . ' did not create a legacy BLOB-only source row.');
    $beforeFiles = dualTestStorageManifest($storage);

    $lockConfig = DatabaseConfig::fromEnvironment();
    $locker = new PDO('mysql:host=127.0.0.1;port=3307;dbname=' . SIGNATURE_DUAL_TEST_DATABASE . ';charset=utf8mb4', $lockConfig->username(), $lockConfig->password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $locker->beginTransaction();
    $lock = $locker->prepare('SELECT ID FROM user_signatures WHERE ID = :id FOR UPDATE');
    $lock->execute([':id' => (int)$snapshot['ID']]);
    dualTestAssert((int)$lock->fetchColumn() === (int)$snapshot['ID'], $scenario . ' independent connection failed to lock the synthetic record.');

    $running = null;
    try {
        $running = dualTestStartCliProcess(['migrate', '--execute', '--maintenance-window=ACK', '--batch-size=1'], $childEnvironment);
        $newFilename = null;
        $deadline = microtime(true) + 15;
        do {
            $afterFiles = dualTestStorageManifest($storage);
            $added = array_values(array_diff(array_keys($afterFiles), array_keys($beforeFiles)));
            if (count($added) === 1) { $newFilename = $added[0]; break; }
            $status = proc_get_status($running['process']);
            dualTestAssert($status['running'], $scenario . ' migration CLI exited before creating a replacement file.');
            dualTestAssert(microtime(true) < $deadline, $scenario . ' timed out waiting for CLI snapshot file creation.');
            usleep(50000);
        } while (true);
        dualTestAssert(is_string($newFilename) && preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/', $newFilename) === 1, $scenario . ' created an unexpected immutable filename (' . (is_string($newFilename) ? $newFilename : 'none') . ').');
        dualTestAssert($afterFiles[$newFilename]['sha256'] === hash('sha256', $initialBytes), $scenario . ' replacement file was not created from the initial migration snapshot.');

        $waitDeadline = microtime(true) + 15;
        do {
            if (dualTestInnoDbWaitingUpdate($db)) break;
            $status = proc_get_status($running['process']);
            dualTestAssert($status['running'], $scenario . ' CLI exited before its conditional UPDATE entered lock wait.');
            dualTestAssert(microtime(true) < $waitDeadline, $scenario . ' timed out waiting for the actual migration conditional UPDATE lock wait.');
            usleep(50000);
        } while (true);

        $externalAffected = 0;
        if ($scenario === 'TX-05A') {
            $replacement = dualTestImage('image/jpeg', random_int(100, 199));
            $change = $locker->prepare("UPDATE user_signatures SET signature_image=:blob,mime_type='image/jpeg',UDATE=DATE_ADD(UDATE, INTERVAL 1 SECOND) WHERE ID=:id");
            $change->bindValue(':blob', $replacement, PDO::PARAM_LOB);
            $change->bindValue(':id', (int)$snapshot['ID'], PDO::PARAM_INT);
            $change->execute();
            dualTestAssert($change->rowCount() === 1, 'TX-05A external source update affected an unexpected number of rows.');
            $externalAffected = $change->rowCount();
            $locker->commit();
        } else {
            $delete = $locker->prepare('DELETE FROM user_signatures WHERE ID = :id');
            $delete->execute([':id' => (int)$snapshot['ID']]);
            dualTestAssert($delete->rowCount() === 1, 'TX-05B external delete affected an unexpected number of rows.');
            $externalAffected = $delete->rowCount();
            $locker->commit();
        }

        $cli = dualTestFinishCliProcess($running, 20);
        dualTestAssert($cli['exit'] === 1, $scenario . ' migration CLI did not report the rejected conditional update (exit=' . $cli['exit'] . ').');
        dualTestAssert(str_contains($cli['stderr'], 'Signature storage CLI failed safely.'), $scenario . ' CLI did not fail through its safe error path.');
        $independent = new PDO('mysql:host=127.0.0.1;port=3307;dbname=' . SIGNATURE_DUAL_TEST_DATABASE . ';charset=utf8mb4', $lockConfig->username(), $lockConfig->password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
        $current = dualTestRow($independent, $owner['oid']);
        $probeRows = dualTestProbeStaleMigrationUpdate($independent, $snapshot);
        dualTestAssert($probeRows === 0, $scenario . ' replayed stale conditional predicate unexpectedly matched a row.');
        $finalFiles = dualTestStorageManifest($storage);
        dualTestAssert(isset($finalFiles[$newFilename]) && $finalFiles[$newFilename] === $afterFiles[$newFilename], $scenario . ' migration-created immutable file was not preserved as an unchanged orphan candidate.');

        if ($scenario === 'TX-05A') {
            dualTestAssert(is_array($current) && hash('sha256', $current['signature_image']) !== hash('sha256', $snapshot['signature_image']) && $current['signature_filename'] === null && $current['file_size'] === null && $current['CDATE'] === $snapshot['CDATE'], 'TX-05A stale metadata was committed, the newer source was overwritten, or CDATE changed.');
            $retry = dualTestRunCli(['migrate', '--execute', '--maintenance-window=ACK', '--batch-size=1'], $childEnvironment);
            dualTestAssert($retry['exit'] === 0, 'TX-05A migration retry failed: ' . $retry['stderr']);
            $retried = dualTestRow($independent, $owner['oid']);
            dualTestAssert(is_array($retried) && $retried['signature_filename'] !== $newFilename && hash('sha256', $retried['signature_image']) === hash_file('sha256', $storage . DIRECTORY_SEPARATOR . $retried['signature_filename']), 'TX-05A retry did not create a distinct file with matching current source integrity.');
        } else {
            dualTestAssert($current === null, 'TX-05B deleted synthetic record was recreated.');
        }

        echo $scenario . " conditional migration race passed.\n";
        echo $scenario . ': synchronized by InnoDB row lock; source change/delete committed after actual CLI UPDATE entered LOCK WAIT.' . PHP_EOL;
        echo $scenario . ': independent source operation affected rows=' . $externalAffected . '; snapshot orphan=' . $newFilename . '; snapshot BLOB/file SHA-256=' . $afterFiles[$newFilename]['sha256'] . PHP_EOL;
        echo $scenario . ': actual CLI exit=' . $cli['exit'] . '; independent stale-predicate probe affected rows=' . $probeRows . '; created immutable file retained as an orphan candidate.' . PHP_EOL;
        echo $scenario . ': CLI command=' . implode(' ', $cli['command']) . '; stderr=' . $cli['stderr'] . PHP_EOL;
        if ($scenario === 'TX-05A') echo $scenario . ': retry exit=' . $retry['exit'] . '; current BLOB/file hashes verified equal; current filename=' . $retried['signature_filename'] . PHP_EOL;
    } finally {
        if (is_array($running)) dualTestStopCliProcess($running);
        if ($locker->inTransaction()) $locker->rollBack();
        $locker = null;
    }
    $verify = dualTestRunCli(['verify', '--batch-size=1'], $childEnvironment);
    dualTestAssert($verify['exit'] === 0, $scenario . ' final verify failed: ' . $verify['stdout'] . ' ' . $verify['stderr']);
    echo $scenario . ': final verify exit=' . $verify['exit'] . '; ' . $verify['stdout'] . PHP_EOL;
}

function dualTestStartServer(array $environment, string $sessionDir): array
{
    $port = random_int(19000, 29000);
    $logOut = tempnam(sys_get_temp_dir(), 'sig-dual-http-out-');
    $logErr = tempnam(sys_get_temp_dir(), 'sig-dual-http-err-');
    if (!is_string($logOut) || !is_string($logErr)) {
        throw new RuntimeException('Unable to create isolated HTTP server logs.');
    }
    $command = [
        PHP_BINARY,
        '-d', 'session.save_path=' . $sessionDir,
        '-d', 'session.gc_probability=0',
        '-S', '127.0.0.1:' . $port,
        '-t', __DIR__ . '/fixtures',
        __DIR__ . '/fixtures/user_signature_dual_write_http_router.php',
    ];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $logOut, 'w'], 2 => ['file', $logErr, 'w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start isolated Signature HTTP server.');
    }
    fclose($pipes[0]);
    return [$process, 'http://127.0.0.1:' . $port, $logOut, $logErr];
}

function dualTestStartCurl(string $url, string $method, array $cookies, ?string $csrf, ?string $body, string $gate): array
{
    $script=tempnam(sys_get_temp_dir(),'sig-concurrent-client-');
    $code='<?php $gate=$argv[1];$deadline=microtime(true)+10;while(!is_file($gate)&&microtime(true)<$deadline)usleep(1000);if(!is_file($gate)){fwrite(STDERR,"release timeout");exit(2);} $url=$argv[2];$method=$argv[3];$csrf=$argv[4];$cookie=$argv[5];$body=base64_decode($argv[6],true);$headers=["Accept: application/json"];if($method!=="GET"){$headers[]="Origin: http://localhost:3000";$headers[]="X-CSRF-Token: ".$csrf;}if($body!==false)$headers[]="Content-Type: application/json";if($cookie!=="")$headers[]="Cookie: ".$cookie;$opts=["http"=>["method"=>$method,"header"=>implode("\\r\\n",$headers),"content"=>$body===false?"":$body,"ignore_errors"=>true,"timeout"=>12,"max_redirects"=>0]];$response=file_get_contents($url,false,stream_context_create($opts));$status=0;foreach(($http_response_header??[]) as $h)if(preg_match("/\\AHTTP\\/\\S+\\s+(\\d{3})/",$h,$m))$status=(int)$m[1];echo json_encode(["status"=>$status,"body"=>$response],JSON_THROW_ON_ERROR);';
    if(!is_string($script)||file_put_contents($script,$code)!==strlen($code))throw new RuntimeException('Unable to prepare isolated concurrent HTTP client.');
    $pairs=[];foreach($cookies as $name=>$value)$pairs[]=$name.'='.rawurlencode($value);
    $command=[PHP_BINARY,$script,$gate,$url,$method,$csrf??'',implode('; ',$pairs),base64_encode($body??'')];
    $process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__));
    if(!is_resource($process)){@unlink($script);throw new RuntimeException('Unable to start independent PHP HTTP client process.');}
    fclose($pipes[0]);return ['process'=>$process,'stdout'=>$pipes[1],'stderr'=>$pipes[2],'script'=>$script];
}

function dualTestFinishCurl(array &$client): array
{
    $deadline=microtime(true)+20;do{$status=proc_get_status($client['process']);if(!$status['running'])break;if(microtime(true)>=$deadline){proc_terminate($client['process']);throw new RuntimeException('Concurrent HTTP client exceeded timeout.');}usleep(10000);}while(true);
    $out=(string)stream_get_contents($client['stdout']);$err=(string)stream_get_contents($client['stderr']);fclose($client['stdout']);fclose($client['stderr']);$close=proc_close($client['process']);@unlink($client['script']);
    if($status['exitcode']!==0&&$close!==0)throw new RuntimeException('Concurrent HTTP client failed: '.$err);
    try{$decoded=json_decode($out,true,8,JSON_THROW_ON_ERROR);}catch(Throwable){throw new RuntimeException('Concurrent HTTP client returned malformed result.');}
    if(!is_array($decoded)||!is_int($decoded['status']??null)||!is_string($decoded['body']??null))throw new RuntimeException('Concurrent HTTP client omitted response fields.');
    return $decoded+['stderr'=>$err];
}

function dualTestConcurrentOwner(PDO $db,string $label): array
{
    $owner=['email'=>strtolower($label).'-'.bin2hex(random_bytes(6)).'@example.invalid','oid'=>dualTestUuid(),'name'=>'Synthetic '.$label.' Owner'];
    $insert=$db->prepare('INSERT INTO users(fullname,role,posit,email,m365_oid) VALUES(:n,\'Signature Test\',\'Synthetic\',:e,:o)');$insert->execute([':n'=>$owner['name'],':e'=>$owner['email'],':o'=>$owner['oid']]);return $owner;
}

function dualTestConcurrentServers(array $childEnvironment,array $owner): array
{
    $servers=[];
    try{
        for($i=0;$i<2;$i++){$dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'safeop-signature-concurrent-session-'.bin2hex(random_bytes(8));dualTestAssert(mkdir($dir,0700),'Could not create concurrent session directory.');$env=array_merge($childEnvironment,['SAFEOP_SIGNATURE_DUAL_HTTP_TEST'=>'1','SAFEOP_SIGNATURE_TEST_STORAGE_MODE'=>$childEnvironment['SIGNATURE_STORAGE_MODE']??'dual','SAFEOP_SIGNATURE_TEST_FILE_ONLY_ENABLED'=>($childEnvironment['SIGNATURE_STORAGE_FILE_ONLY_ENABLED']??'false')==='true'?'1':'0','SAFEOP_SIGNATURE_OWNER_A_EMAIL'=>$owner['email'],'SAFEOP_SIGNATURE_OWNER_A_OID'=>$owner['oid'],'SAFEOP_SIGNATURE_OWNER_B_EMAIL'=>'unused@example.invalid','SAFEOP_SIGNATURE_OWNER_B_OID'=>dualTestUuid()]);[$proc,$base,$out,$err]=dualTestStartServer($env,$dir);$ready=false;for($n=0;$n<60;$n++){$probe=@file_get_contents($base.'/not-found',false,stream_context_create(['http'=>['timeout'=>0.25,'ignore_errors'=>true]]));if(is_string($probe)){$ready=true;break;}usleep(50000);}dualTestAssert($ready,'Concurrent HTTP server did not become ready.');$cookies=[];$session=dualTestJson(dualTestResponse($base,'/__test/local-profile?owner=A','GET',$cookies),200,'Concurrent local profile');$servers[]=['proc'=>$proc,'base'=>$base,'out'=>$out,'err'=>$err,'dir'=>$dir,'cookies'=>$cookies,'csrf'=>$session['csrfToken']];}
        return $servers;
    }catch(Throwable $e){foreach($servers as $s){dualTestStopServer($s['proc'],$s['out'],$s['err']);if(is_dir($s['dir']))dualTestRemoveSessionDirectory($s['dir'],'safeop-signature-concurrent-session-');}throw $e;}
}

function dualTestConcurrentRequests(array $servers,array $requests): array
{
    $gate=tempnam(sys_get_temp_dir(),'sig-concurrent-release-');if(!is_string($gate))throw new RuntimeException('Cannot create concurrent release gate.');$clients=[];
    try{$clients=[];foreach($requests as $i=>$request){$server=$servers[$i%count($servers)];$clients[]=dualTestStartCurl($server['base'].'/api/user/signature',$request['method'],$server['cookies'],$server['csrf'],$request['body']??null,$gate);}usleep(100000);if(file_put_contents($gate,'release')!==7)throw new RuntimeException('Cannot release concurrent PHP clients.');$results=[];foreach($clients as &$client)$results[]=dualTestFinishCurl($client);unset($client);return $results;}
    finally{foreach($clients as &$client){if(is_resource($client['process'])){@proc_terminate($client['process']);@proc_close($client['process']);}if(is_resource($client['stdout']))@fclose($client['stdout']);if(is_resource($client['stderr']))@fclose($client['stderr']);@unlink($client['script']);}unset($client);@unlink($gate);}
}

function dualTestAssertConcurrentState(PDO $db,string $storage,string $oid,?array $expectedHashes=null): ?array
{
    $count=$db->prepare('SELECT COUNT(*) FROM user_signatures WHERE m365_oid=:oid');$count->execute([':oid'=>$oid]);dualTestAssert((int)$count->fetchColumn()<=1,'Concurrent requests created duplicate ownership rows.');
    $row=dualTestRow($db,$oid);if($row===null)return null;
    $state=dualTestImageState($row,$storage);dualTestAssert($state['file_exists']&&$state['file_sha']===$state['blob_sha']&&$state['file_bytes']===$state['file_size'],'Concurrent request left inconsistent BLOB/file metadata.');
    if($expectedHashes!==null)dualTestAssert(in_array($state['blob_sha'],$expectedHashes,true),'Concurrent first PUT left an unexpected owner image.');
    return $state;
}

function dualTestRunConcurrency(PDO $db,string $storage,array $childEnvironment): void
{
    $scenarioResults=[];
    foreach(['concurrent-first-put','concurrent-replacement','concurrent-put-delete','concurrent-get-replacement'] as $label){
        $owner=dualTestConcurrentOwner($db,$label);$servers=dualTestConcurrentServers($childEnvironment,$owner);
        try{
            $repository=new UserSignatureRepository($db);$initial=dualTestImage('image/png',random_int(201,220));
            if($label!=='concurrent-first-put')$repository->upsert($owner['email'],$owner['oid'],'Synthetic concurrency baseline',$initial,'image/png');
            $filesBeforeRace=dualTestStorageManifest($storage);
            if($label==='concurrent-first-put'||$label==='concurrent-replacement'){
                $a=dualTestImage('image/png',random_int(221,240));$b=dualTestImage('image/jpeg',random_int(241,250));$bodies=[json_encode(['signature_name'=>$label.' A','signature_image'=>'data:image/png;base64,'.base64_encode($a)],JSON_THROW_ON_ERROR),json_encode(['signature_name'=>$label.' B','signature_image'=>'data:image/jpeg;base64,'.base64_encode($b)],JSON_THROW_ON_ERROR)];
                $responses=dualTestConcurrentRequests($servers,[['method'=>'PUT','body'=>$bodies[0]],['method'=>'PUT','body'=>$bodies[1]]]);foreach($responses as $response){$json=dualTestJson($response,200,$label.' concurrent PUT');dualTestAssert(($json['status']??null)==='success'&&($json['data']['saved']??false)===true,'Concurrent PUT response contract failed.');}
                $state=dualTestAssertConcurrentState($db,$storage,$owner['oid'],[hash('sha256',$a),hash('sha256',$b)]);dualTestAssert(is_array($state),'Concurrent PUTs did not leave a signature.');$scenarioResults[$label]=['statuses'=>array_column($responses,'status'),'state'=>$state];
            }elseif($label==='concurrent-put-delete'){
                $new=dualTestImage('image/jpeg',random_int(251,254));$body=json_encode(['signature_name'=>'Concurrent replacement','signature_image'=>'data:image/jpeg;base64,'.base64_encode($new)],JSON_THROW_ON_ERROR);$responses=dualTestConcurrentRequests($servers,[['method'=>'PUT','body'=>$body],['method'=>'DELETE']]);foreach($responses as $response){$json=dualTestJson($response,200,$label.' request');dualTestAssert(($json['status']??null)==='success','Concurrent PUT/DELETE response envelope failed.');}$state=dualTestAssertConcurrentState($db,$storage,$owner['oid']);$scenarioResults[$label]=['statuses'=>array_column($responses,'status'),'state'=>$state];
            }else{
                $replacement=dualTestImage('image/jpeg',random_int(231,238));$body=json_encode(['signature_name'=>'GET race replacement','signature_image'=>'data:image/jpeg;base64,'.base64_encode($replacement)],JSON_THROW_ON_ERROR);$responses=dualTestConcurrentRequests($servers,[['method'=>'PUT','body'=>$body],['method'=>'GET']]);$put=dualTestJson($responses[0],200,'Concurrent GET replacement PUT');dualTestAssert(($put['data']['saved']??false)===true,'Concurrent GET replacement PUT failed.');$get=dualTestJson($responses[1],200,'GET during replacement');$getData=$get['data']??[];dualTestAssert(($getData['has_signature']??false)===true&&in_array($getData['signature_image']??null,['data:image/png;base64,'.base64_encode($initial),'data:image/jpeg;base64,'.base64_encode($replacement)],true),'GET during replacement returned inconsistent image content.');$state=dualTestAssertConcurrentState($db,$storage,$owner['oid'],[hash('sha256',$replacement)]);$scenarioResults[$label]=['statuses'=>array_column($responses,'status'),'state'=>$state];
            }
            $filesAfterRace=dualTestStorageManifest($storage);foreach($filesBeforeRace as $name=>$manifest)dualTestAssert(($filesAfterRace[$name]??null)===$manifest,'Concurrent request changed or deleted a preexisting immutable file.');
        }finally{foreach($servers as $s){dualTestStopServer($s['proc'],$s['out'],$s['err']);if(is_dir($s['dir']))dualTestRemoveSessionDirectory($s['dir'],'safeop-signature-concurrent-session-');}}
    }
    $verify=dualTestRunCli(['verify','--batch-size=1'],$childEnvironment);dualTestAssert($verify['exit']===0,'Concurrency final verify failed: '.$verify['stdout'].' '.$verify['stderr']);
    foreach($scenarioResults as $name=>$result)echo $name.' PASS: statuses='.implode(',',$result['statuses']).'; final='.($result['state']===null?'no row after concurrent delete':'BLOB/file integrity valid').PHP_EOL;
    echo 'Concurrency final verify exit='.$verify['exit'].'; '.$verify['stdout'].PHP_EOL;
}

function dualTestRunFileOnly(PDO $db,string $storage,array $childEnvironment): void
{
    $owner=dualTestConcurrentOwner($db,'file-only');$env=array_merge($childEnvironment,['SIGNATURE_STORAGE_MODE'=>'file_only','SIGNATURE_STORAGE_DUAL_WRITE_ENABLED'=>'false','SIGNATURE_STORAGE_FILE_ONLY_ENABLED'=>'true']);$servers=dualTestConcurrentServers($env,$owner);$server=$servers[0];$repository=new UserSignatureRepository($db);$filesBefore=dualTestStorageManifest($storage);
    try{
        $empty=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','GET',$server['cookies']),200,'File-only initial GET');dualTestAssert(($empty['data']['has_signature']??null)===false,'File-only initial GET should be empty.');
        $first=dualTestImage('image/png',random_int(10,80));$body=json_encode(['signature_name'=>'File-only signature one','signature_image'=>'data:image/png;base64,'.base64_encode($first)],JSON_THROW_ON_ERROR);$saved=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','PUT',$server['cookies'],$body,$server['csrf']),200,'File-only first PUT');dualTestAssert(($saved['data']['saved']??false)===true,'File-only PUT response changed.');
        $row=dualTestRow($db,$owner['oid']);dualTestAssert(is_array($row)&&$row['signature_image']===null&&$row['signature_storage_mode']==='file_only','File-only PUT stored a BLOB or omitted the explicit storage marker.');$fileOne=$row['signature_filename'];$pathOne=$storage.DIRECTORY_SEPARATOR.$fileOne;$hashOne=hash('sha256',$first);dualTestAssert(is_file($pathOne)&&hash_file('sha256',$pathOne)===$hashOne&&(int)$row['file_size']===strlen($first),'File-only file metadata or bytes are invalid.');$created=$row['CDATE'];$updated=$row['UDATE'];
        $get=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','GET',$server['cookies']),200,'File-only GET');dualTestAssert(($get['data']['signature_image']??null)==='data:image/png;base64,'.base64_encode($first),'File-only GET did not return validated file bytes.');
        $mark=$db->prepare("UPDATE user_signatures SET signature_storage_mode='blob' WHERE m365_oid=:oid");$mark->execute([':oid'=>$owner['oid']]);$failClosed=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','GET',$server['cookies']),500,'Null BLOB without file-only marker');dualTestAssert(($failClosed['data']['code']??null)==='SIGNATURE_OPERATION_FAILED','Null BLOB without explicit file-only marker was accepted.');$mark=$db->prepare("UPDATE user_signatures SET signature_storage_mode='file_only' WHERE m365_oid=:oid");$mark->execute([':oid'=>$owner['oid']]);
        sleep(2);$replacement=dualTestImage('image/jpeg',random_int(81,140));$body=json_encode(['signature_name'=>'File-only signature two','signature_image'=>'data:image/jpeg;base64,'.base64_encode($replacement)],JSON_THROW_ON_ERROR);$saved=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','PUT',$server['cookies'],$body,$server['csrf']),200,'File-only replacement PUT');dualTestAssert(($saved['data']['saved']??false)===true,'File-only replacement failed.');$replacementRow=dualTestRow($db,$owner['oid']);$fileTwo=$storage.DIRECTORY_SEPARATOR.$replacementRow['signature_filename'];$hashTwo=hash('sha256',$replacement);dualTestAssert(is_array($replacementRow)&&$replacementRow['signature_image']===null&&$replacementRow['signature_storage_mode']==='file_only'&&$replacementRow['CDATE']===$created&&$replacementRow['UDATE']!==$updated&&$replacementRow['signature_filename']!==$fileOne&&hash_file('sha256',$fileTwo)===$hashTwo,'File-only replacement state or timestamp behavior is invalid.');dualTestAssert(is_file($pathOne)&&hash_file('sha256',$pathOne)===$hashOne,'File-only replacement changed/deleted the previous immutable file.');
        $get=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','GET',$server['cookies']),200,'File-only replacement GET');dualTestAssert(($get['data']['signature_image']??null)==='data:image/jpeg;base64,'.base64_encode($replacement),'File-only replacement GET did not return the new file.');
        $dry=dualTestRunCli(['restore-blobs','--dry-run'],$childEnvironment);dualTestAssert($dry['exit']===0&&preg_match('/restored_blob=0/',$dry['stdout'])===1,'File-only rollback dry-run should not write BLOBs.');$beforeRecovery=dualTestRow($db,$owner['oid']);$recovery=dualTestRunCli(['restore-blobs','--execute','--maintenance-window=ACK'],$childEnvironment);dualTestAssert($recovery['exit']===0&&preg_match('/restored_blob=1/',$recovery['stdout'])===1,'Verified file-to-BLOB recovery failed: '.$recovery['stderr']);$afterRecovery=dualTestRow($db,$owner['oid']);dualTestAssert(is_array($afterRecovery)&&is_string($afterRecovery['signature_image'])&&hash('sha256',$afterRecovery['signature_image'])===$hashTwo&&$afterRecovery['signature_storage_mode']==='dual'&&$afterRecovery['signature_filename']===$beforeRecovery['signature_filename']&&$afterRecovery['CDATE']===$beforeRecovery['CDATE']&&$afterRecovery['UDATE']===$beforeRecovery['UDATE']&&hash_file('sha256',$fileTwo)===$hashTwo,'File-only rollback did not reconstruct an unchanged, verified BLOB from the private file.');
        $verify=dualTestRunCli(['verify','--batch-size=1'],$childEnvironment);dualTestAssert($verify['exit']===0,'Storage verify after rollback recovery failed.');$blobEnv=array_merge($env,['SIGNATURE_STORAGE_MODE'=>'blob','SIGNATURE_STORAGE_FILE_ONLY_ENABLED'=>'false']);$blobServers=dualTestConcurrentServers($blobEnv,$owner);try{$blobGet=dualTestJson(dualTestResponse($blobServers[0]['base'],'/api/user/signature','GET',$blobServers[0]['cookies']),200,'BLOB-mode GET after recovery');dualTestAssert(($blobGet['data']['signature_image']??null)==='data:image/jpeg;base64,'.base64_encode($replacement),'BLOB rollback mode could not read recovered signature.');}finally{foreach($blobServers as $s){dualTestStopServer($s['proc'],$s['out'],$s['err']);if(is_dir($s['dir']))dualTestRemoveSessionDirectory($s['dir'],'safeop-signature-concurrent-session-');}}
        $delete=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','DELETE',$server['cookies'],null,$server['csrf']),200,'File-only DELETE');dualTestAssert(($delete['data']['deleted']??false)===true,'File-only DELETE response changed.');$repeat=dualTestJson(dualTestResponse($server['base'],'/api/user/signature','DELETE',$server['cookies'],null,$server['csrf']),200,'Repeated file-only DELETE');dualTestAssert(($repeat['data']['deleted']??false)===true&&dualTestRow($db,$owner['oid'])===null,'Repeated file-only DELETE was not idempotent.');dualTestAssert(is_file($pathOne)&&is_file($fileTwo),'File-only DELETE removed immutable files immediately.');
        echo 'File-only CRUD PASS: BLOB NULL on new writes, explicit marker, same API envelope, validated GET, replacement/DELETE preserve immutable files.'.PHP_EOL;
        echo 'File-only rollback PASS: restore-blobs dry-run unchanged; execution restored one BLOB from validated file; timestamps preserved; BLOB-mode GET passed.'.PHP_EOL;
    }finally{foreach($servers as $s){dualTestStopServer($s['proc'],$s['out'],$s['err']);if(is_dir($s['dir']))dualTestRemoveSessionDirectory($s['dir'],'safeop-signature-concurrent-session-');}}
    $finalFiles=dualTestStorageManifest($storage);foreach($filesBefore as $name=>$manifest)dualTestAssert(($finalFiles[$name]??null)===$manifest,'File-only acceptance changed a preexisting immutable file.');$verify=dualTestRunCli(['verify','--batch-size=1'],$childEnvironment);dualTestAssert($verify['exit']===0,'File-only final verify failed.');echo 'File-only final verify exit='.$verify['exit'].'; '.$verify['stdout'].PHP_EOL;
}

function dualTestStopServer($process, string $logOut, string $logErr): void
{
    if (is_resource($process)) {
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
            $deadline = microtime(true) + 3;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
        }
        proc_close($process);
    }
    @unlink($logOut);
    @unlink($logErr);
}

function dualTestRemoveSessionDirectory(string $directory, string $expectedPrefix = 'safeop-signature-dual-session-'): void
{
    $temporaryRoot = realpath(sys_get_temp_dir());
    $resolved = realpath($directory);
    dualTestAssert(
        is_string($temporaryRoot) && is_string($resolved) &&
        str_starts_with(strtolower($resolved), strtolower($temporaryRoot . DIRECTORY_SEPARATOR)) &&
        strpos(basename($resolved), $expectedPrefix) === 0 &&
        !is_link($resolved),
        'Refusing to remove a session directory outside this test run.'
    );
    foreach (new DirectoryIterator($resolved) as $entry) {
        if ($entry->isDot()) continue;
        $path = $entry->getPathname();
        dualTestAssert(!$entry->isDir() && !$entry->isLink(), 'Unexpected nested content in the isolated session directory.');
        dualTestAssert(unlink($path), 'Unable to remove a test-owned session file.');
    }
    dualTestAssert(rmdir($resolved), 'Unable to remove the test-owned session directory.');
}

function dualTestStorageManifest(string $storage): array
{
    $manifest = [];
    foreach (new DirectoryIterator($storage) as $entry) {
        if ($entry->isDot()) continue;
        dualTestAssert($entry->isFile() && !$entry->isLink(), 'Unexpected non-file entry in the isolated signature storage.');
        $manifest[$entry->getFilename()] = ['size' => $entry->getSize(), 'sha256' => hash_file('sha256', $entry->getPathname())];
    }
    ksort($manifest);
    return $manifest;
}

function dualTestRunTx01(PDO $db, string $storage, array $childEnvironment): void
{
    $owner = ['email' => 'signature-tx01-' . bin2hex(random_bytes(6)) . '@example.invalid', 'oid' => dualTestUuid(), 'name' => 'Synthetic TX-01 Owner'];
    $insertUser = $db->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:fullname, :role, :posit, :email, :oid)');
    $insertUser->execute([':fullname' => $owner['name'], ':role' => 'Signature Test', ':posit' => 'Synthetic', ':email' => $owner['email'], ':oid' => $owner['oid']]);

    $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-signature-tx01-session-' . bin2hex(random_bytes(8));
    $sentinelPath = tempnam(sys_get_temp_dir(), 'safeop-signature-tx01-not-a-directory-');
    dualTestAssert(is_string($sentinelPath), 'Unable to create the test-only filesystem failure sentinel.');
    dualTestAssert(file_put_contents($sentinelPath, 'synthetic-file-write-failure-sentinel') === strlen('synthetic-file-write-failure-sentinel'), 'Unable to initialize test-only sentinel file.');
    dualTestAssert(mkdir($sessionDir, 0700), 'Unable to create isolated TX-01 session directory.');

    $server = null;
    $serverOut = '';
    $serverErr = '';
    try {
        $serverEnvironment = array_merge($childEnvironment, [
            'SAFEOP_SIGNATURE_DUAL_HTTP_TEST' => '1',
            'SAFEOP_SIGNATURE_OWNER_A_EMAIL' => $owner['email'],
            'SAFEOP_SIGNATURE_OWNER_A_OID' => $owner['oid'],
            'SAFEOP_SIGNATURE_OWNER_B_EMAIL' => 'unused@example.invalid',
            'SAFEOP_SIGNATURE_OWNER_B_OID' => dualTestUuid(),
            'SAFEOP_SIGNATURE_WRITE_FAILURE_PATH' => $sentinelPath,
        ]);
        [$server, $baseUrl, $serverOut, $serverErr] = dualTestStartServer($serverEnvironment, $sessionDir);
        $ready = false;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $probe = @file_get_contents($baseUrl . '/not-found', false, stream_context_create(['http' => ['timeout' => 0.25, 'ignore_errors' => true]]));
            if (is_string($probe)) { $ready = true; break; }
            usleep(100000);
        }
        dualTestAssert($ready, 'Isolated TX-01 HTTP server failed to become ready.');

        $cookies = [];
        $sessionResponse = dualTestResponse($baseUrl, '/__test/local-profile?owner=A', 'GET', $cookies);
        $session = dualTestJson($sessionResponse, 200, 'TX-01 local profile fixture');
        dualTestAssert(($session['session_type'] ?? null) === 'local-profile-test-fixture' && is_string($session['csrfToken'] ?? null), 'TX-01 local profile fixture was not established.');
        $csrf = $session['csrfToken'];

        $originalBytes = dualTestImage('image/png', 71);
        $originalBody = json_encode(['signature_name' => 'TX-01 original signature', 'signature_image' => 'data:image/png;base64,' . base64_encode($originalBytes)], JSON_THROW_ON_ERROR);
        $initialResponse = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookies, $originalBody, $csrf);
        $initialData = dualTestExpectSuccess($initialResponse, $cookies, 'TX-01 initial dual PUT');
        dualTestAssert(($initialData['saved'] ?? false) === true, 'TX-01 initial signature was not saved.');
        $beforeRow = dualTestRow($db, $owner['oid']);
        dualTestAssert(is_array($beforeRow), 'TX-01 initial database row is missing.');
        $before = dualTestImageState($beforeRow, $storage);
        dualTestAssert($before['blob_sha'] === hash('sha256', $originalBytes) && $before['file_sha'] === $before['blob_sha'] && $before['file_size'] === strlen($originalBytes) && $before['file_bytes'] === strlen($originalBytes) && $before['mime_type'] === 'image/png', 'TX-01 initial BLOB/file state is invalid.');
        $filesBefore = dualTestStorageManifest($storage);
        $sentinelHash = hash_file('sha256', $sentinelPath);

        $replacementBytes = dualTestImage('image/jpeg', 72);
        dualTestAssert(hash('sha256', $replacementBytes) !== $before['blob_sha'], 'TX-01 replacement image must differ from the original.');
        $replacementBody = json_encode(['signature_name' => 'TX-01 replacement must fail', 'signature_image' => 'data:image/jpeg;base64,' . base64_encode($replacementBytes)], JSON_THROW_ON_ERROR);
        $failedPut = dualTestResponse(
            $baseUrl,
            '/api/user/signature',
            'PUT',
            $cookies,
            $replacementBody,
            $csrf,
            ['X-Safeop-Signature-Test-Write-Failure: 1']
        );
        $error = dualTestJson($failedPut, 500, 'TX-01 injected storage failure PUT');
        dualTestAssert(($error['status'] ?? null) === 'error' && ($error['data']['code'] ?? null) === 'SIGNATURE_OPERATION_FAILED', 'TX-01 did not return the existing generic server error contract.');

        $afterRow = dualTestRow($db, $owner['oid']);
        dualTestAssert(is_array($afterRow), 'TX-01 failure removed the existing database row.');
        $after = dualTestImageState($afterRow, $storage);
        dualTestAssert($after === $before, 'TX-01 failed PUT changed BLOB, metadata, timestamps, or the existing signature file.');
        dualTestAssert(dualTestStorageManifest($storage) === $filesBefore, 'TX-01 failed PUT changed the storage directory contents.');
        dualTestAssert(is_file($sentinelPath) && hash_file('sha256', $sentinelPath) === $sentinelHash, 'TX-01 sentinel file changed.');

        $getResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookies);
        $getData = dualTestExpectSuccess($getResponse, $cookies, 'TX-01 GET after restoring normal storage configuration');
        dualTestAssert(($getData['has_signature'] ?? false) === true && $getData['signature_image'] === 'data:image/png;base64,' . base64_encode($originalBytes) && $getData['updated_at'] === $before['UDATE'], 'TX-01 original signature was not available after the failed PUT.');
    } finally {
        if (is_resource($server)) dualTestStopServer($server, $serverOut, $serverErr);
        if (is_dir($sessionDir)) dualTestRemoveSessionDirectory($sessionDir, 'safeop-signature-tx01-session-');
        if (is_file($sentinelPath) && !is_link($sentinelPath)) @unlink($sentinelPath);
    }

    $verify = dualTestRunCli(['verify', '--batch-size=1'], $childEnvironment);
    dualTestAssert($verify['exit'] === 0, 'TX-01 final storage verify failed: ' . $verify['stdout'] . ' ' . $verify['stderr']);
    echo "TX-01 file-write failure acceptance passed.\n";
    echo "HTTP: initial PUT 200; injected failure PUT 500 SIGNATURE_OPERATION_FAILED; GET original signature 200.\n";
    echo "Injection: loopback test router redirected only the marked request's storage path to a test-owned regular sentinel file; storage rejected it before DB persistence.\n";
    echo 'Database row, BLOB hash, filename, file hash/size, MIME, CDATE, UDATE, and storage manifest unchanged after failure.' . PHP_EOL;
    echo "Final CLI verify passed.\n" . $verify['stdout'] . PHP_EOL;
}


function dualTestRunTx02(PDO $db, string $storage, array $childEnvironment): void
{
    $owner = ['email' => 'signature-tx02-' . bin2hex(random_bytes(6)) . '@example.invalid', 'oid' => dualTestUuid(), 'name' => 'Synthetic TX-02 Owner'];
    $insertUser = $db->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:fullname, :role, :posit, :email, :oid)');
    $insertUser->execute([':fullname' => $owner['name'], ':role' => 'Signature Test', ':posit' => 'Synthetic', ':email' => $owner['email'], ':oid' => $owner['oid']]);

    $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-signature-tx02-session-' . bin2hex(random_bytes(8));
    dualTestAssert(mkdir($sessionDir, 0700), 'Unable to create isolated TX-02 session directory.');
    $server = null;
    $serverOut = '';
    $serverErr = '';
    $triggerCreated = false;
    $probeTableCreated = false;
    $triggerName = 'sig_tx02_' . bin2hex(random_bytes(6));
    $probeTable = 'sig_tx02_hits_' . bin2hex(random_bytes(6));
    try {
        $serverEnvironment = array_merge($childEnvironment, [
            'SAFEOP_SIGNATURE_DUAL_HTTP_TEST' => '1',
            'SAFEOP_SIGNATURE_OWNER_A_EMAIL' => $owner['email'],
            'SAFEOP_SIGNATURE_OWNER_A_OID' => $owner['oid'],
            'SAFEOP_SIGNATURE_OWNER_B_EMAIL' => 'unused@example.invalid',
            'SAFEOP_SIGNATURE_OWNER_B_OID' => dualTestUuid(),
        ]);
        [$server, $baseUrl, $serverOut, $serverErr] = dualTestStartServer($serverEnvironment, $sessionDir);
        $ready = false;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $probe = @file_get_contents($baseUrl . '/not-found', false, stream_context_create(['http' => ['timeout' => 0.25, 'ignore_errors' => true]]));
            if (is_string($probe)) { $ready = true; break; }
            usleep(100000);
        }
        dualTestAssert($ready, 'Isolated TX-02 HTTP server failed to become ready.');

        $cookies = [];
        $sessionResponse = dualTestResponse($baseUrl, '/__test/local-profile?owner=A', 'GET', $cookies);
        $session = dualTestJson($sessionResponse, 200, 'TX-02 local profile fixture');
        dualTestAssert(($session['session_type'] ?? null) === 'local-profile-test-fixture' && is_string($session['csrfToken'] ?? null), 'TX-02 local profile fixture was not established.');
        $csrf = $session['csrfToken'];

        $originalBytes = dualTestImage('image/png', 91);
        $originalBody = json_encode(['signature_name' => 'TX-02 original signature', 'signature_image' => 'data:image/png;base64,' . base64_encode($originalBytes)], JSON_THROW_ON_ERROR);
        $initialResponse = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookies, $originalBody, $csrf);
        $initialData = dualTestExpectSuccess($initialResponse, $cookies, 'TX-02 initial dual PUT');
        dualTestAssert(($initialData['saved'] ?? false) === true, 'TX-02 initial signature was not saved.');
        $beforeRow = dualTestRow($db, $owner['oid']);
        dualTestAssert(is_array($beforeRow), 'TX-02 initial database row is missing.');
        $before = dualTestImageState($beforeRow, $storage);
        dualTestAssert($before['blob_sha'] === hash('sha256', $originalBytes) && $before['file_sha'] === $before['blob_sha'] && $before['file_size'] === strlen($originalBytes) && $before['file_bytes'] === strlen($originalBytes) && $before['mime_type'] === 'image/png', 'TX-02 initial BLOB/file state is invalid.');
        $filesBefore = dualTestStorageManifest($storage);

        // The endpoint uses INSERT ... ON DUPLICATE KEY UPDATE for this owner;
        // a BEFORE UPDATE trigger therefore rejects only the duplicate-key update path.
        $db->exec('CREATE TABLE `' . $probeTable . '` (ID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, owner_oid VARCHAR(36) NOT NULL) ENGINE=MyISAM');
        $probeTableCreated = true;
        $triggerSql = 'CREATE TRIGGER `' . $triggerName . '` BEFORE UPDATE ON `user_signatures` FOR EACH ROW BEGIN ' .
            'IF OLD.m365_oid = ' . $db->quote($owner['oid']) . ' THEN ' .
            'INSERT INTO `' . $probeTable . '` (owner_oid) VALUES (OLD.m365_oid); ' .
            "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic TX-02 database write failure'; " .
            'END IF; END';
        try {
            $db->exec($triggerSql);
        } catch (PDOException $exception) {
            throw new RuntimeException('CREATE TRIGGER failed: ' . $exception->getMessage(), 0, $exception);
        }
        $triggerCreated = true;

        $replacementBytes = dualTestImage('image/jpeg', 92);
        dualTestAssert(hash('sha256', $replacementBytes) !== $before['blob_sha'], 'TX-02 replacement image must differ from the original.');
        $replacementBody = json_encode(['signature_name' => 'TX-02 replacement must fail', 'signature_image' => 'data:image/jpeg;base64,' . base64_encode($replacementBytes)], JSON_THROW_ON_ERROR);
        $failedPut = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookies, $replacementBody, $csrf);
        $error = dualTestJson($failedPut, 500, 'TX-02 database-rejected replacement PUT');
        dualTestAssert(($error['status'] ?? null) === 'error' && ($error['data']['code'] ?? null) === 'SIGNATURE_OPERATION_FAILED', 'TX-02 did not return the existing generic server error contract.');

        $hits = $db->prepare('SELECT COUNT(*) FROM `' . $probeTable . '` WHERE owner_oid = :oid');
        $hits->execute([':oid' => $owner['oid']]);
        dualTestAssert((int)$hits->fetchColumn() === 1, 'TX-02 owner-scoped BEFORE UPDATE trigger was not reached exactly once.');

        $afterRow = dualTestRow($db, $owner['oid']);
        dualTestAssert(is_array($afterRow), 'TX-02 failure removed the existing database row.');
        $after = dualTestImageState($afterRow, $storage);
        dualTestAssert($after === $before, 'TX-02 failed SQL changed BLOB, metadata, timestamps, or the existing immutable file.');

        $filesAfter = dualTestStorageManifest($storage);
        $addedNames = array_values(array_diff(array_keys($filesAfter), array_keys($filesBefore)));
        $removedNames = array_diff(array_keys($filesBefore), array_keys($filesAfter));
        $changedExisting = [];
        foreach (array_intersect(array_keys($filesBefore), array_keys($filesAfter)) as $name) {
            if ($filesBefore[$name] !== $filesAfter[$name]) $changedExisting[] = $name;
        }
        dualTestAssert(count($addedNames) === 1 && $removedNames === [] && $changedExisting === [], 'TX-02 file creation did not add exactly one immutable file while preserving existing files.');
        $orphanName = $addedNames[0];
        $orphan = $filesAfter[$orphanName];
        dualTestAssert(preg_match('/\A[a-f0-9]{32}\.jpg\z/', $orphanName) === 1 && $orphan['sha256'] === hash('sha256', $replacementBytes) && $orphan['size'] === strlen($replacementBytes), 'TX-02 newly created file does not contain the replacement image or has an unexpected filename.');
        dualTestAssert(!dualTestRowByFilename($db, $orphanName), 'TX-02 failed SQL left an invalid database reference to the new file.');

        $db->exec('DROP TRIGGER IF EXISTS `' . $triggerName . '`');
        $triggerCreated = false;
        $remainingTriggers = (int)$db->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ' . $db->quote(SIGNATURE_DUAL_TEST_DATABASE) . ' AND TRIGGER_NAME = ' . $db->quote($triggerName))->fetchColumn();
        dualTestAssert($remainingTriggers === 0, 'TX-02 test trigger was not removed.');

        $getResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookies);
        $getData = dualTestExpectSuccess($getResponse, $cookies, 'TX-02 GET after trigger removal');
        dualTestAssert(($getData['has_signature'] ?? false) === true && $getData['signature_image'] === 'data:image/png;base64,' . base64_encode($originalBytes) && $getData['updated_at'] === $before['UDATE'], 'TX-02 original signature was unavailable after rollback.');
    } finally {
        try {
            if ($triggerCreated) $db->exec('DROP TRIGGER IF EXISTS `' . $triggerName . '`');
        } finally {
            try {
                if ($probeTableCreated) $db->exec('DROP TABLE IF EXISTS `' . $probeTable . '`');
            } finally {
                if (is_resource($server)) dualTestStopServer($server, $serverOut, $serverErr);
                if (is_dir($sessionDir)) dualTestRemoveSessionDirectory($sessionDir, 'safeop-signature-tx02-session-');
            }
        }
    }

    $triggerCount = (int)$db->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ' . $db->quote(SIGNATURE_DUAL_TEST_DATABASE) . ' AND TRIGGER_NAME = ' . $db->quote($triggerName))->fetchColumn();
    $probeCount = (int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $db->quote(SIGNATURE_DUAL_TEST_DATABASE) . ' AND TABLE_NAME = ' . $db->quote($probeTable))->fetchColumn();
    dualTestAssert($triggerCount === 0 && $probeCount === 0, 'TX-02 test trigger or marker table was not cleaned up.');

    $verify = dualTestRunCli(['verify', '--batch-size=1'], $childEnvironment);
    dualTestAssert($verify['exit'] === 0, 'TX-02 final storage verify failed: ' . $verify['stdout'] . ' ' . $verify['stderr']);
    echo "TX-02 database write failure acceptance passed.\n";
    echo "SQL: owner-scoped BEFORE UPDATE trigger rejected the ON DUPLICATE KEY UPDATE path with SQLSTATE 45000; non-transactional marker confirmed one trigger hit.\n";
    echo "HTTP: initial PUT 200; replacement PUT 500 SIGNATURE_OPERATION_FAILED; GET original 200.\n";
    echo 'Database row and referenced file unchanged; one unreferenced immutable replacement file retained as an orphan candidate. Trigger and marker table removed.' . PHP_EOL;
    echo "Final CLI verify passed.\n" . $verify['stdout'] . PHP_EOL;
}

function dualTestRowByFilename(PDO $db, string $filename): bool
{
    $statement = $db->prepare('SELECT 1 FROM user_signatures WHERE signature_filename = :filename LIMIT 1');
    $statement->execute([':filename' => $filename]);
    return $statement->fetchColumn() !== false;
}

function dualTestRunTx03(PDO $db, string $storage, array $childEnvironment): void
{
    $engineQuery = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table');
    $engineQuery->execute([':schema' => SIGNATURE_DUAL_TEST_DATABASE, ':table' => 'user_signatures']);
    dualTestAssert(strtoupper((string)$engineQuery->fetchColumn()) === 'INNODB', 'TX-03 requires InnoDB transaction support.');

    $owner = ['email' => 'signature-tx03-' . bin2hex(random_bytes(6)) . '@example.invalid', 'oid' => dualTestUuid(), 'name' => 'Synthetic TX-03 Owner'];
    $insertUser = $db->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:fullname, :role, :posit, :email, :oid)');
    $insertUser->execute([':fullname' => $owner['name'], ':role' => 'Signature Test', ':posit' => 'Synthetic', ':email' => $owner['email'], ':oid' => $owner['oid']]);

    $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-signature-tx03-session-' . bin2hex(random_bytes(8));
    dualTestAssert(mkdir($sessionDir, 0700), 'Unable to create isolated TX-03 session directory.');
    $server = null;
    $serverOut = '';
    $serverErr = '';
    try {
        $serverEnvironment = array_merge($childEnvironment, [
            'SAFEOP_SIGNATURE_DUAL_HTTP_TEST' => '1',
            'SAFEOP_SIGNATURE_OWNER_A_EMAIL' => $owner['email'],
            'SAFEOP_SIGNATURE_OWNER_A_OID' => $owner['oid'],
            'SAFEOP_SIGNATURE_OWNER_B_EMAIL' => 'unused@example.invalid',
            'SAFEOP_SIGNATURE_OWNER_B_OID' => dualTestUuid(),
        ]);
        [$server, $baseUrl, $serverOut, $serverErr] = dualTestStartServer($serverEnvironment, $sessionDir);
        $ready = false;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $probe = @file_get_contents($baseUrl . '/not-found', false, stream_context_create(['http' => ['timeout' => 0.25, 'ignore_errors' => true]]));
            if (is_string($probe)) { $ready = true; break; }
            usleep(100000);
        }
        dualTestAssert($ready, 'Isolated TX-03 HTTP server failed to become ready.');

        $cookies = [];
        $sessionResponse = dualTestResponse($baseUrl, '/__test/local-profile?owner=A', 'GET', $cookies);
        $session = dualTestJson($sessionResponse, 200, 'TX-03 local profile fixture');
        dualTestAssert(($session['session_type'] ?? null) === 'local-profile-test-fixture' && is_string($session['csrfToken'] ?? null), 'TX-03 local profile fixture was not established.');
        $csrf = $session['csrfToken'];

        $originalBytes = dualTestImage('image/png', 101);
        $originalBody = json_encode(['signature_name' => 'TX-03 original signature', 'signature_image' => 'data:image/png;base64,' . base64_encode($originalBytes)], JSON_THROW_ON_ERROR);
        $initialResponse = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookies, $originalBody, $csrf);
        $initialData = dualTestExpectSuccess($initialResponse, $cookies, 'TX-03 initial dual PUT');
        dualTestAssert(($initialData['saved'] ?? false) === true, 'TX-03 initial signature was not saved.');

        $beforeRow = dualTestRow($db, $owner['oid']);
        dualTestAssert(is_array($beforeRow), 'TX-03 initial database row is missing.');
        $before = dualTestImageState($beforeRow, $storage);
        dualTestAssert($before['blob_sha'] === hash('sha256', $originalBytes) && $before['file_sha'] === $before['blob_sha'] && $before['file_size'] === strlen($originalBytes) && $before['file_bytes'] === strlen($originalBytes) && $before['mime_type'] === 'image/png', 'TX-03 initial BLOB/file state is invalid.');
        $filesBefore = dualTestStorageManifest($storage);

        $config = DatabaseConfig::fromEnvironment();
        $independent = new PDO(
            'mysql:host=' . $config->host() . ';port=' . $config->port() . ';dbname=' . SIGNATURE_DUAL_TEST_DATABASE . ';charset=utf8mb4',
            $config->username(),
            $config->password(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        dualTestAssert(dualTestImageState((array)dualTestRow($independent, $owner['oid']), $storage) === $before, 'TX-03 independent baseline does not match the committed original row.');

        sleep(2);
        $replacementBytes = dualTestImage('image/jpeg', 102);
        dualTestAssert(hash('sha256', $replacementBytes) !== $before['blob_sha'], 'TX-03 replacement image must differ from the original.');
        $replacementFilename = (new UserSignatureFileStorage($storage))->write($replacementBytes, 'image/jpeg');
        $replacementPath = $storage . DIRECTORY_SEPARATOR . $replacementFilename;
        dualTestAssert(is_file($replacementPath) && hash_file('sha256', $replacementPath) === hash('sha256', $replacementBytes), 'TX-03 replacement file was not created successfully before SQL.');

        $repository = new UserSignatureRepository($db);
        $sqlSucceeded = false;
        $rollbackCalled = false;
        try {
            $repository->begin();
            dualTestAssert($db->inTransaction(), 'TX-03 MariaDB transaction did not start.');
            $repository->upsertDual($owner['email'], $owner['oid'], 'TX-03 replacement', $replacementBytes, 'image/jpeg', $replacementFilename);
            $sqlSucceeded = true;

            dualTestAssert($db->inTransaction(), 'TX-03 transaction ended before the injected pre-COMMIT fault.');
            $uncommittedRow = dualTestRow($db, $owner['oid']);
            dualTestAssert(is_array($uncommittedRow), 'TX-03 updated row is not visible inside the transaction.');
            $uncommitted = dualTestImageState($uncommittedRow, $storage);
            dualTestAssert($uncommitted['blob_sha'] === hash('sha256', $replacementBytes) && $uncommitted['filename'] === $replacementFilename && $uncommitted['mime_type'] === 'image/jpeg' && $uncommitted['signature_name'] === 'TX-03 replacement' && $uncommitted['CDATE'] === $before['CDATE'] && $uncommitted['UDATE'] !== $before['UDATE'], 'TX-03 successful SQL did not produce the expected uncommitted replacement row.');

            $independentDuring = dualTestRow($independent, $owner['oid']);
            dualTestAssert(is_array($independentDuring) && dualTestImageState($independentDuring, $storage) === $before, 'TX-03 independent connection observed uncommitted data.');
            throw new DualTestPreCommitFault('Synthetic failure after SQL success and before COMMIT.');
        } catch (DualTestPreCommitFault) {
            $repository->rollback();
            $rollbackCalled = true;
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $repository->rollback();
                $rollbackCalled = true;
            }
            throw $exception;
        }

        dualTestAssert($sqlSucceeded && $rollbackCalled && !$db->inTransaction(), 'TX-03 SQL/rollback state was not confirmed.');
        $afterRow = dualTestRow($db, $owner['oid']);
        $independentAfter = dualTestRow($independent, $owner['oid']);
        dualTestAssert(is_array($afterRow) && is_array($independentAfter), 'TX-03 committed owner row disappeared after rollback.');
        $after = dualTestImageState($afterRow, $storage);
        $independentState = dualTestImageState($independentAfter, $storage);
        dualTestAssert($after === $before && $independentState === $before, 'TX-03 rollback did not restore the original committed database state.');
        dualTestAssert(!dualTestRowByFilename($db, $replacementFilename) && !dualTestRowByFilename($independent, $replacementFilename), 'TX-03 rolled-back filename remains referenced in the database.');

        $filesAfter = dualTestStorageManifest($storage);
        $addedNames = array_values(array_diff(array_keys($filesAfter), array_keys($filesBefore)));
        $removedNames = array_diff(array_keys($filesBefore), array_keys($filesAfter));
        $changedExisting = [];
        foreach (array_intersect(array_keys($filesBefore), array_keys($filesAfter)) as $name) {
            if ($filesBefore[$name] !== $filesAfter[$name]) $changedExisting[] = $name;
        }
        dualTestAssert($addedNames === [$replacementFilename] && $removedNames === [] && $changedExisting === [], 'TX-03 filesystem state changed beyond the one preserved immutable orphan candidate.');
        dualTestAssert($filesAfter[$replacementFilename]['sha256'] === hash('sha256', $replacementBytes) && $filesAfter[$replacementFilename]['size'] === strlen($replacementBytes), 'TX-03 orphan candidate content is invalid.');

        $getResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookies);
        $getData = dualTestExpectSuccess($getResponse, $cookies, 'TX-03 GET after rollback');
        dualTestAssert(($getData['has_signature'] ?? false) === true && $getData['signature_image'] === 'data:image/png;base64,' . base64_encode($originalBytes) && $getData['updated_at'] === $before['UDATE'], 'TX-03 GET did not return the original committed signature.');
    } finally {
        if (is_resource($server)) dualTestStopServer($server, $serverOut, $serverErr);
        if (is_dir($sessionDir)) dualTestRemoveSessionDirectory($sessionDir, 'safeop-signature-tx03-session-');
    }

    $verify = dualTestRunCli(['verify', '--batch-size=1'], $childEnvironment);
    dualTestAssert($verify['exit'] === 0, 'TX-03 final storage verify failed: ' . $verify['stdout'] . ' ' . $verify['stderr']);
    echo "TX-03 confirmed transaction rollback acceptance passed.\n";
    echo "SQL: upsertDual completed and replacement values were visible inside an open InnoDB transaction; independent PDO observed only the prior committed row.\n";
    echo "Fault: test harness threw after SQL success and before any COMMIT call; UserSignatureRepository::rollback() ran and ended the transaction.\n";
    echo 'Rollback retained the original DB row/file; the new immutable file remains unreferenced as the existing safe policy requires.' . PHP_EOL;
    echo "HTTP: initial PUT 200; GET after rollback 200 with original signature.\n";
    echo "Final CLI verify passed.\n" . $verify['stdout'] . PHP_EOL;
}

final class DualTestPreCommitFault extends RuntimeException {}

function dualTestRunTx04(PDO $db, string $storage, array $childEnvironment, string $faultMode): void
{
    dualTestAssert(in_array($faultMode, ['after-commit-ack-loss', 'precommit-rollback-ack-loss'], true), 'Unsupported TX-04 fault mode.');
    $scenario = $faultMode === 'after-commit-ack-loss' ? 'TX-04A' : 'TX-04B';
    $owner = ['email' => strtolower($scenario) . '-' . bin2hex(random_bytes(6)) . '@example.invalid', 'oid' => dualTestUuid(), 'name' => 'Synthetic ' . $scenario . ' Owner'];
    $insertUser = $db->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:fullname, :role, :posit, :email, :oid)');
    $insertUser->execute([':fullname' => $owner['name'], ':role' => 'Signature Test', ':posit' => 'Synthetic', ':email' => $owner['email'], ':oid' => $owner['oid']]);

    $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-signature-' . strtolower($scenario) . '-session-' . bin2hex(random_bytes(8));
    dualTestAssert(mkdir($sessionDir, 0700), 'Unable to create isolated ' . $scenario . ' session directory.');
    $markerPath = tempnam(sys_get_temp_dir(), 'safeop-signature-' . strtolower($scenario) . '-marker-');
    dualTestAssert(is_string($markerPath), 'Unable to create isolated ' . $scenario . ' marker.');
    $server = null;
    $serverOut = '';
    $serverErr = '';
    try {
        $serverEnvironment = array_merge($childEnvironment, [
            'SAFEOP_SIGNATURE_DUAL_HTTP_TEST' => '1',
            'SAFEOP_SIGNATURE_OWNER_A_EMAIL' => $owner['email'],
            'SAFEOP_SIGNATURE_OWNER_A_OID' => $owner['oid'],
            'SAFEOP_SIGNATURE_OWNER_B_EMAIL' => 'unused@example.invalid',
            'SAFEOP_SIGNATURE_OWNER_B_OID' => dualTestUuid(),
            'SAFEOP_SIGNATURE_COMMIT_MARKER' => $markerPath,
        ]);
        [$server, $baseUrl, $serverOut, $serverErr] = dualTestStartServer($serverEnvironment, $sessionDir);
        $ready = false;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $probe = @file_get_contents($baseUrl . '/not-found', false, stream_context_create(['http' => ['timeout' => 0.25, 'ignore_errors' => true]]));
            if (is_string($probe)) { $ready = true; break; }
            usleep(100000);
        }
        dualTestAssert($ready, 'Isolated ' . $scenario . ' HTTP server failed to become ready.');

        $cookies = [];
        $sessionResponse = dualTestResponse($baseUrl, '/__test/local-profile?owner=A', 'GET', $cookies);
        $session = dualTestJson($sessionResponse, 200, $scenario . ' local profile fixture');
        dualTestAssert(($session['session_type'] ?? null) === 'local-profile-test-fixture' && is_string($session['csrfToken'] ?? null), $scenario . ' local profile fixture was not established.');
        $csrf = $session['csrfToken'];

        $originalBytes = dualTestImage('image/png', $faultMode === 'after-commit-ack-loss' ? 111 : 121);
        $originalBody = json_encode(['signature_name' => $scenario . ' original signature', 'signature_image' => 'data:image/png;base64,' . base64_encode($originalBytes)], JSON_THROW_ON_ERROR);
        $initialResponse = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookies, $originalBody, $csrf);
        $initialData = dualTestExpectSuccess($initialResponse, $cookies, $scenario . ' initial HTTP PUT');
        dualTestAssert(($initialData['saved'] ?? false) === true, $scenario . ' initial signature was not saved.');

        $beforeRow = dualTestRow($db, $owner['oid']);
        dualTestAssert(is_array($beforeRow), $scenario . ' initial database row is missing.');
        $before = dualTestImageState($beforeRow, $storage);
        dualTestAssert($before['blob_sha'] === hash('sha256', $originalBytes) && $before['file_sha'] === $before['blob_sha'] && $before['file_size'] === strlen($originalBytes) && $before['file_bytes'] === strlen($originalBytes) && $before['mime_type'] === 'image/png', $scenario . ' initial BLOB/file state is invalid.');
        $filesBefore = dualTestStorageManifest($storage);

        $config = DatabaseConfig::fromEnvironment();
        $independent = new PDO(
            'mysql:host=' . $config->host() . ';port=' . $config->port() . ';dbname=' . SIGNATURE_DUAL_TEST_DATABASE . ';charset=utf8mb4',
            $config->username(),
            $config->password(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        dualTestAssert(dualTestImageState((array)dualTestRow($independent, $owner['oid']), $storage) === $before, $scenario . ' independent baseline mismatch.');

        sleep(2);
        $replacementBytes = dualTestImage('image/jpeg', $faultMode === 'after-commit-ack-loss' ? 112 : 122);
        dualTestAssert(hash('sha256', $replacementBytes) !== $before['blob_sha'], $scenario . ' replacement image must differ from the original.');
        $replacementBody = json_encode(['signature_name' => $scenario . ' replacement', 'signature_image' => 'data:image/jpeg;base64,' . base64_encode($replacementBytes)], JSON_THROW_ON_ERROR);
        $failedPut = dualTestResponse(
            $baseUrl,
            '/api/user/signature',
            'PUT',
            $cookies,
            $replacementBody,
            $csrf,
            ['X-Safeop-Signature-Test-Commit-Fault: ' . $faultMode]
        );
        $error = dualTestJson($failedPut, 500, $scenario . ' simulated acknowledgement failure PUT');
        dualTestAssert(($error['status'] ?? null) === 'error' && ($error['data']['code'] ?? null) === 'SIGNATURE_OPERATION_FAILED', $scenario . ' changed the generic API error contract.');

        $markerRaw = file_get_contents($markerPath);
        $marker = is_string($markerRaw) ? json_decode($markerRaw, true) : null;
        dualTestAssert(is_array($marker) && ($marker['mode'] ?? null) === $faultMode && is_array($marker['events'] ?? null), $scenario . ' fault wrapper did not record its operations.');

        $independentAfterRow = dualTestRow($independent, $owner['oid']);
        dualTestAssert(is_array($independentAfterRow), $scenario . ' independent connection cannot read the owner row.');
        $independentAfter = dualTestImageState($independentAfterRow, $storage);
        $filesAfter = dualTestStorageManifest($storage);
        $addedNames = array_values(array_diff(array_keys($filesAfter), array_keys($filesBefore)));
        $removedNames = array_diff(array_keys($filesBefore), array_keys($filesAfter));
        $changedExisting = [];
        foreach (array_intersect(array_keys($filesBefore), array_keys($filesAfter)) as $name) {
            if ($filesBefore[$name] !== $filesAfter[$name]) $changedExisting[] = $name;
        }
        dualTestAssert(count($addedNames) === 1 && $removedNames === [] && $changedExisting === [], $scenario . ' unexpectedly removed or changed pre-existing files.');
        $newFilename = $addedNames[0];
        dualTestAssert(preg_match('/\A[a-f0-9]{32}\.jpg\z/', $newFilename) === 1 && $filesAfter[$newFilename]['sha256'] === hash('sha256', $replacementBytes) && $filesAfter[$newFilename]['size'] === strlen($replacementBytes), $scenario . ' replacement file is missing or invalid.');

        if ($faultMode === 'after-commit-ack-loss') {
            dualTestAssert(count($marker['events']) === 1 && ($marker['events'][0]['operation'] ?? null) === 'commit' && ($marker['events'][0]['result'] ?? null) === true && ($marker['events'][0]['in_transaction_after'] ?? true) === false, 'TX-04A did not confirm a successful MariaDB COMMIT before the simulated lost acknowledgement.');
            dualTestAssert($independentAfter['blob_sha'] === hash('sha256', $replacementBytes) && $independentAfter['filename'] === $newFilename && $independentAfter['file_sha'] === $independentAfter['blob_sha'] && $independentAfter['file_size'] === strlen($replacementBytes) && $independentAfter['mime_type'] === 'image/jpeg' && $independentAfter['CDATE'] === $before['CDATE'] && $independentAfter['UDATE'] !== $before['UDATE'], 'TX-04A independent connection did not confirm the committed replacement.');
            dualTestAssert(dualTestRowByFilename($independent, $newFilename), 'TX-04A committed database row does not reference the replacement file.');
            $expectedImage = $replacementBytes;
        } else {
            dualTestAssert(count($marker['events']) === 2 && ($marker['events'][0]['operation'] ?? null) === 'commit' && ($marker['events'][0]['result'] ?? true) === false && ($marker['events'][0]['in_transaction_after'] ?? false) === true && ($marker['events'][1]['operation'] ?? null) === 'rollback' && ($marker['events'][1]['result'] ?? false) === true && ($marker['events'][1]['in_transaction_after'] ?? true) === false, 'TX-04B did not confirm the failed COMMIT followed by an actual ROLLBACK with simulated lost acknowledgement.');
            dualTestAssert($independentAfter === $before && !dualTestRowByFilename($independent, $newFilename), 'TX-04B independent connection did not confirm the original committed row after rollback.');
            $expectedImage = $originalBytes;
        }

        $getResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookies);
        $getData = dualTestExpectSuccess($getResponse, $cookies, $scenario . ' GET after acknowledgement failure');
        dualTestAssert(($getData['has_signature'] ?? false) === true && $getData['signature_image'] === 'data:' . ($expectedImage === $originalBytes ? 'image/png' : 'image/jpeg') . ';base64,' . base64_encode($expectedImage), $scenario . ' GET did not return the database-confirmed signature.');
    } finally {
        if (is_resource($server)) dualTestStopServer($server, $serverOut, $serverErr);
        if (is_dir($sessionDir)) dualTestRemoveSessionDirectory($sessionDir, 'safeop-signature-' . strtolower($scenario) . '-session-');
        if (is_file($markerPath) && !is_link($markerPath)) @unlink($markerPath);
    }

    $verify = dualTestRunCli(['verify', '--batch-size=1'], $childEnvironment);
    dualTestAssert($verify['exit'] === 0, $scenario . ' final storage verify failed: ' . $verify['stdout'] . ' ' . $verify['stderr']);
    echo $scenario . " uncertain commit acceptance passed.\n";
    echo $scenario . ': simulated fault mode=' . $faultMode . '; independent PDO confirmed ' . ($faultMode === 'after-commit-ack-loss' ? 'the replacement committed and referenced' : 'the original committed row after rollback') . ".\n";
    echo $scenario . ': replacement immutable file remains present; application response was HTTP 500 SIGNATURE_OPERATION_FAILED; GET matched independently confirmed state.' . PHP_EOL;
    echo "Final CLI verify passed.\n" . $verify['stdout'] . PHP_EOL;
}

try {
    $config = DatabaseConfig::fromEnvironment();
    $databaseName = $_ENV['SIGNATURE_STORAGE_CLI_DATABASE'] ?? '';
    $storage = SignatureStorageConfig::path($_ENV);
    $expectedStorage = strtolower(str_replace('/', '\\', SIGNATURE_DUAL_TEST_STORAGE));
    dualTestAssert(($_ENV['APP_ENV'] ?? '') === 'local' && $config->host() === '127.0.0.1' && $config->port() === 3307, 'Refusing a non-local database target.');
    dualTestAssert($databaseName === SIGNATURE_DUAL_TEST_DATABASE, 'Refusing a database other than the named disposable schema.');
    dualTestAssert(strtolower(str_replace('/', '\\', rtrim($storage, '\\/'))) === strtolower(str_replace('/', '\\', rtrim($expectedStorage, '\\/'))), 'Refusing an unexpected storage directory.');
    dualTestAssert(SignatureStorageConfig::mode($_ENV) === 'dual' && SignatureStorageConfig::dualWriteEnabled($_ENV), 'Dual mode must be enabled only for this isolated process.');
    dualTestAssert(is_dir($storage) && !is_link($storage), 'Disposable signature storage is unavailable.');

    $db = new PDO('mysql:host=127.0.0.1;port=3307;dbname=' . SIGNATURE_DUAL_TEST_DATABASE . ';charset=utf8mb4', $config->username(), $config->password(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    dualTestAssert((int)$db->query('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $db->quote(SIGNATURE_DUAL_TEST_DATABASE))->fetchColumn() === 1, 'Disposable schema identity check failed.');

    $usersTable = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote(SIGNATURE_DUAL_TEST_DATABASE) . " AND TABLE_NAME = 'users'")->fetchColumn();
    if ((int)$usersTable === 0) {
        $db->exec('CREATE TABLE users (ID INT NOT NULL AUTO_INCREMENT, fullname VARCHAR(100) NULL, role VARCHAR(50) NOT NULL, posit VARCHAR(50) NOT NULL, email VARCHAR(200) NOT NULL, m365_oid VARCHAR(36) NULL, PRIMARY KEY (ID), KEY idx_test_email (email), KEY idx_test_oid (m365_oid)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
    $userColumns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = " . $db->quote(SIGNATURE_DUAL_TEST_DATABASE) . " AND TABLE_NAME = 'users'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['ID', 'fullname', 'role', 'posit', 'email', 'm365_oid'] as $column) {
        dualTestAssert(in_array($column, $userColumns, true), 'Disposable users fixture is missing a required profile column.');
    }

    $childEnvironment = array_merge(
        is_array(getenv()) ? getenv() : [],
        $testEnvironment,
        [
            'DB_HOST' => $config->host(),
            'DB_PORT' => (string)$config->port(),
            'DB_USERNAME' => $config->username(),
            'DB_PASSWORD' => $config->password(),
        ]
    );
    $baselineVerify = dualTestRunCli(['verify', '--batch-size=1'], $childEnvironment);
    dualTestAssert($baselineVerify['exit'] === 0, 'Baseline storage verify did not pass (exit=' . $baselineVerify['exit'] . '): ' . $baselineVerify['stdout'] . ' ' . $baselineVerify['stderr'] . ' command=' . json_encode($baselineVerify['command']));

    $scenario = $argv[1] ?? 't3.1';
    dualTestAssert(in_array($scenario, ['t3.1', 'tx-01', 'tx-02', 'tx-03', 'tx-04a', 'tx-04b', 'tx-05a', 'tx-05b', 'concurrency', 'file-only', 'verify-only'], true), 'Use no argument for T3.1 or a named isolated transaction acceptance scenario.');
    if ($scenario === 'verify-only') {
        echo $baselineVerify['stdout'] . PHP_EOL;
        exit(0);
    }
    if ($scenario === 'tx-01') {
        dualTestRunTx01($db, $storage, $childEnvironment);
        exit(0);
    }
    if ($scenario === 'tx-02') {
        dualTestRunTx02($db, $storage, $childEnvironment);
        exit(0);
    }
    if ($scenario === 'tx-03') {
        dualTestRunTx03($db, $storage, $childEnvironment);
        exit(0);
    }
    if ($scenario === 'tx-04a') {
        dualTestRunTx04($db, $storage, $childEnvironment, 'after-commit-ack-loss');
        exit(0);
    }
    if ($scenario === 'tx-04b') {
        dualTestRunTx04($db, $storage, $childEnvironment, 'precommit-rollback-ack-loss');
        exit(0);
    }
    if ($scenario === 'tx-05a' || $scenario === 'tx-05b') {
        dualTestRunTx05($db, $storage, $childEnvironment, strtoupper($scenario));
        exit(0);
    }
    if ($scenario === 'concurrency') {
        dualTestRunConcurrency($db, $storage, $childEnvironment);
        exit(0);
    }
    if ($scenario === 'file-only') {
        dualTestRunFileOnly($db, $storage, $childEnvironment);
        exit(0);
    }

    $ownerA = ['email' => 'signature-t31-a-' . bin2hex(random_bytes(6)) . '@example.invalid', 'oid' => dualTestUuid(), 'name' => 'Synthetic Signature Owner A'];
    $ownerB = ['email' => 'signature-t31-b-' . bin2hex(random_bytes(6)) . '@example.invalid', 'oid' => dualTestUuid(), 'name' => 'Synthetic Signature Owner B'];
    $insertUser = $db->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:fullname, :role, :posit, :email, :oid)');
    foreach ([$ownerA, $ownerB] as $owner) {
        $insertUser->execute([':fullname' => $owner['name'], ':role' => 'Signature Test', ':posit' => 'Synthetic', ':email' => $owner['email'], ':oid' => $owner['oid']]);
    }

    $repo = new UserSignatureRepository($db);
    $legacyBytes = dualTestImage('image/png', 10);
    $repo->upsert($ownerA['email'], $ownerA['oid'], 'Legacy Signature A', $legacyBytes, 'image/png');
    $legacyRow = dualTestRow($db, $ownerA['oid']);
    dualTestAssert(is_array($legacyRow) && $legacyRow['signature_filename'] === null && $legacyRow['file_size'] === null, 'Legacy five-argument repository upsert did not create a BLOB-only signature.');

    $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-signature-dual-session-' . bin2hex(random_bytes(8));
    dualTestAssert(mkdir($sessionDir, 0700), 'Unable to create isolated session directory.');
    $serverEnvironment = array_merge(is_array(getenv()) ? getenv() : [], $_ENV, $testEnvironment, [
        'SAFEOP_SIGNATURE_DUAL_HTTP_TEST' => '1',
        'SAFEOP_SIGNATURE_OWNER_A_EMAIL' => $ownerA['email'],
        'SAFEOP_SIGNATURE_OWNER_A_OID' => $ownerA['oid'],
        'SAFEOP_SIGNATURE_OWNER_B_EMAIL' => $ownerB['email'],
        'SAFEOP_SIGNATURE_OWNER_B_OID' => $ownerB['oid'],
    ]);
    [$server, $baseUrl, $serverOut, $serverErr] = dualTestStartServer($serverEnvironment, $sessionDir);
    try {
        $ready = false;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $probe = @file_get_contents($baseUrl . '/not-found', false, stream_context_create(['http' => ['timeout' => 0.25, 'ignore_errors' => true]]));
            if (is_string($probe)) {
                $ready = true;
                break;
            }
            usleep(100000);
        }
        dualTestAssert($ready, 'Isolated Signature HTTP server failed to become ready.');

        $cookiesA = [];
        $sessionAResponse = dualTestResponse($baseUrl, '/__test/local-profile?owner=A', 'GET', $cookiesA);
        $sessionA = dualTestJson($sessionAResponse, 200, 'Owner A local profile fixture');
        dualTestAssert(($sessionA['ok'] ?? false) === true && ($sessionA['session_type'] ?? null) === 'local-profile-test-fixture' && is_string($sessionA['csrfToken'] ?? null), 'Owner A did not receive a test-only local profile session.');
        $csrfA = $sessionA['csrfToken'];

        $legacyGet = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookiesA);
        $legacyData = dualTestExpectSuccess($legacyGet, $cookiesA, 'GET legacy BLOB');
        dualTestAssert(($legacyData['has_signature'] ?? false) === true && $legacyData['signature_name'] === 'Legacy Signature A' && $legacyData['mime_type'] === 'image/png' && $legacyData['signature_image'] === 'data:image/png;base64,' . base64_encode($legacyBytes), 'GET legacy BLOB response contract or bytes changed.');
        dualTestAssert(!array_key_exists('signature_filename', $legacyData), 'GET exposed internal file metadata.');

        $putOne = dualTestImage('image/png', 11);
        sleep(2);
        $putOneBody = json_encode(['signature_name' => 'Dual signature A1', 'signature_image' => 'data:image/png;base64,' . base64_encode($putOne)], JSON_THROW_ON_ERROR);
        $putOneResponse = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookiesA, $putOneBody, $csrfA);
        $putOneData = dualTestExpectSuccess($putOneResponse, $cookiesA, 'PUT new signature');
        dualTestAssert(($putOneData['saved'] ?? false) === true, 'PUT did not return the established saved response.');
        $stateOne = dualTestImageState((array)dualTestRow($db, $ownerA['oid']), $storage);
        dualTestAssert($stateOne['blob_sha'] === hash('sha256', $putOne) && $stateOne['file_sha'] === $stateOne['blob_sha'] && $stateOne['file_bytes'] === strlen($putOne) && $stateOne['file_size'] === strlen($putOne) && $stateOne['mime_type'] === 'image/png', 'First dual-write did not persist matching BLOB/file metadata.');
        dualTestAssert($stateOne['CDATE'] === $legacyRow['CDATE'] && $stateOne['UDATE'] !== $legacyRow['UDATE'], 'First dual-write did not preserve CDATE/update UDATE.');
        $firstFilename = $stateOne['filename'];
        $firstFileSha = $stateOne['file_sha'];

        $fileGetOne = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookiesA);
        $fileDataOne = dualTestExpectSuccess($fileGetOne, $cookiesA, 'GET file-backed signature');
        dualTestAssert(($fileDataOne['has_signature'] ?? false) === true && $fileDataOne['signature_image'] === 'data:image/png;base64,' . base64_encode($putOne) && $fileDataOne['updated_at'] === $stateOne['UDATE'], 'GET file-backed response contract or content mismatch.');

        $cookiesB = [];
        $sessionBResponse = dualTestResponse($baseUrl, '/__test/local-profile?owner=B', 'GET', $cookiesB);
        $sessionB = dualTestJson($sessionBResponse, 200, 'Owner B local profile fixture');
        dualTestAssert(($sessionB['session_type'] ?? null) === 'local-profile-test-fixture' && is_string($sessionB['csrfToken'] ?? null), 'Owner B did not receive a separate test-only local profile session.');
        $csrfB = $sessionB['csrfToken'];
        $ownerBEmptyResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookiesB);
        $ownerBEmpty = dualTestExpectSuccess($ownerBEmptyResponse, $cookiesB, 'Owner B isolation GET');
        dualTestAssert(($ownerBEmpty['has_signature'] ?? null) === false && $ownerBEmpty['signature_image'] === null, 'Owner B saw Owner A signature.');

        $putB = dualTestImage('image/jpeg', 12);
        $putBBody = json_encode(['signature_name' => 'Dual signature B', 'signature_image' => 'data:image/jpeg;base64,' . base64_encode($putB)], JSON_THROW_ON_ERROR);
        $putBResponse = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookiesB, $putBBody, $csrfB);
        $putBData = dualTestExpectSuccess($putBResponse, $cookiesB, 'Owner B PUT');
        dualTestAssert(($putBData['saved'] ?? false) === true, 'Owner B PUT response invalid.');
        $stateB = dualTestImageState((array)dualTestRow($db, $ownerB['oid']), $storage);
        dualTestAssert($stateB['blob_sha'] === hash('sha256', $putB) && $stateB['file_sha'] === $stateB['blob_sha'] && $stateB['mime_type'] === 'image/jpeg', 'Owner B write was not correctly file-backed.');
        $ownerAStillOwnsResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookiesA);
        $ownerAStillOwns = dualTestExpectSuccess($ownerAStillOwnsResponse, $cookiesA, 'Owner A isolation after Owner B PUT');
        dualTestAssert($ownerAStillOwns['signature_image'] === 'data:image/png;base64,' . base64_encode($putOne), 'Owner A received Owner B data.');

        $putTwo = dualTestImage('image/jpeg', 13);
        sleep(2);
        $putTwoBody = json_encode(['signature_name' => 'Dual signature A2', 'signature_image' => 'data:image/jpeg;base64,' . base64_encode($putTwo)], JSON_THROW_ON_ERROR);
        $putTwoResponse = dualTestResponse($baseUrl, '/api/user/signature', 'PUT', $cookiesA, $putTwoBody, $csrfA);
        $putTwoData = dualTestExpectSuccess($putTwoResponse, $cookiesA, 'PUT replacement signature');
        dualTestAssert(($putTwoData['saved'] ?? false) === true, 'Replacement PUT response invalid.');
        $stateTwo = dualTestImageState((array)dualTestRow($db, $ownerA['oid']), $storage);
        $firstFilePath = $storage . DIRECTORY_SEPARATOR . $firstFilename;
        dualTestAssert($stateTwo['filename'] !== $firstFilename && $stateTwo['blob_sha'] === hash('sha256', $putTwo) && $stateTwo['file_sha'] === $stateTwo['blob_sha'] && $stateTwo['file_bytes'] === strlen($putTwo) && $stateTwo['file_size'] === strlen($putTwo) && $stateTwo['mime_type'] === 'image/jpeg', 'Replacement dual-write metadata or bytes invalid.');
        dualTestAssert($stateTwo['CDATE'] === $stateOne['CDATE'] && $stateTwo['UDATE'] !== $stateOne['UDATE'], 'Replacement did not preserve CDATE/update UDATE.');
        dualTestAssert(is_file($firstFilePath) && hash_file('sha256', $firstFilePath) === $firstFileSha, 'Old immutable file changed or was deleted after replacement.');

        $staleFilename = $stateTwo['filename'];
        $staleSha = $stateTwo['blob_sha'];
        $staleUdate = $stateTwo['UDATE'];
        $staleUpdate = $db->prepare('UPDATE user_signatures SET file_size = :size WHERE m365_oid = :oid');
        $staleUpdate->execute([':size' => $stateTwo['file_size'] + 1, ':oid' => $ownerA['oid']]);
        $staleResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookiesA);
        $staleError = dualTestJson($staleResponse, 500, 'GET stale file metadata');
        dualTestAssert(($staleError['status'] ?? null) === 'error' && ($staleError['data']['code'] ?? null) === 'SIGNATURE_OPERATION_FAILED', 'Stale metadata did not preserve generic API error contract.');
        $staleAfterGet = dualTestImageState((array)dualTestRow($db, $ownerA['oid']), $storage);
        dualTestAssert($staleAfterGet['blob_sha'] === $staleSha && $staleAfterGet['filename'] === $staleFilename && $staleAfterGet['file_size'] === $stateTwo['file_size'] + 1 && $staleAfterGet['UDATE'] === $staleUdate && $staleAfterGet['file_sha'] === $stateTwo['file_sha'], 'Stale-metadata GET mutated the row or file.');
        $restoreSize = $db->prepare('UPDATE user_signatures SET file_size = :size WHERE m365_oid = :oid');
        $restoreSize->execute([':size' => $stateTwo['file_size'], ':oid' => $ownerA['oid']]);
        $restoredGetResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookiesA);
        $restoredGet = dualTestExpectSuccess($restoredGetResponse, $cookiesA, 'GET after restoring metadata');
        dualTestAssert($restoredGet['signature_image'] === 'data:image/jpeg;base64,' . base64_encode($putTwo), 'Restored file-backed GET did not return the current signature.');

        $deleteResponse = dualTestResponse($baseUrl, '/api/user/signature', 'DELETE', $cookiesA, null, $csrfA);
        $deleteData = dualTestExpectSuccess($deleteResponse, $cookiesA, 'DELETE signature');
        dualTestAssert(($deleteData['deleted'] ?? false) === true && dualTestRow($db, $ownerA['oid']) === null, 'DELETE did not remove only Owner A database row.');
        dualTestAssert(is_file($firstFilePath) && hash_file('sha256', $firstFilePath) === $firstFileSha, 'DELETE physically removed an obsolete file.');
        $replacementPath = $storage . DIRECTORY_SEPARATOR . $stateTwo['filename'];
        dualTestAssert(is_file($replacementPath) && hash_file('sha256', $replacementPath) === $stateTwo['file_sha'], 'DELETE physically removed the current signature file.');
        $deleteAgainResponse = dualTestResponse($baseUrl, '/api/user/signature', 'DELETE', $cookiesA, null, $csrfA);
        $deleteAgain = dualTestExpectSuccess($deleteAgainResponse, $cookiesA, 'Repeated DELETE');
        dualTestAssert(($deleteAgain['deleted'] ?? false) === true, 'Repeated DELETE was not idempotent.');
        $afterDeleteResponse = dualTestResponse($baseUrl, '/api/user/signature', 'GET', $cookiesA);
        $afterDelete = dualTestExpectSuccess($afterDeleteResponse, $cookiesA, 'GET after DELETE');
        dualTestAssert(($afterDelete['has_signature'] ?? null) === false && $afterDelete['signature_image'] === null, 'GET after DELETE still returned a signature.');
        dualTestAssert(dualTestRow($db, $ownerB['oid']) !== null, 'Owner A DELETE affected Owner B.');

        echo "Dual-write Signature HTTP acceptance passed.\n";
        echo "HTTP: legacy GET 200; PUT 200; file GET 200; owner B isolation/PUT 200; replacement PUT 200; stale GET 500; DELETE 200; repeated DELETE 200; post-delete GET 200.\n";
        echo 'Synthetic owner OIDs: ' . $ownerA['oid'] . ', ' . $ownerB['oid'] . PHP_EOL;
        echo 'Immutable files preserved for T3.2/T3.3; dual mode was process-scoped only.' . PHP_EOL;
    } finally {
        dualTestStopServer($server, $serverOut, $serverErr);
        dualTestRemoveSessionDirectory($sessionDir);
    }

    $finalVerify = dualTestRunCli(['verify', '--batch-size=1'], $childEnvironment);
    dualTestAssert($finalVerify['exit'] === 0, 'Final storage verify did not pass: ' . $finalVerify['stdout']);
    echo "Final CLI verify passed.\n" . $finalVerify['stdout'] . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Dual-write Signature acceptance failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
