<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || getenv('SAFEOP_SIGNATURE_PRODUCTION_TEST') !== '1') {
        http_response_code(403);
        exit;
    }

    foreach (getenv() as $name => $value) {
        if (is_string($name) && is_string($value)) {
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }    require_once __DIR__ . '/../config/bootstrap.php';
    $testEnvironment = [
        'APP_ENV' => 'production',
        'FRONTEND_URL' => 'https://frontend.example.test',
        'ERP_API_BASE_URL' => 'https://erp.example.invalid',
        'ACCOUNT_PROFILE_LOCAL_M365_ENABLED' => 'false',
        'SESSION_NAME' => 'SAFEOP_SIG_IDENTITY_TEST',
        'AUTH_COOKIE_SECURE' => 'true',
        'AUTH_COOKIE_SAMESITE' => 'Lax',
        'MICROSOFT_TENANT_ID' => '11111111-1111-4111-8111-111111111111',
        'MICROSOFT_CLIENT_ID' => '22222222-2222-4222-8222-222222222222',
        'STANDALONE_ERP_AUTH_ENABLED' => 'true',
        'ERP_ACCOUNT_ELIGIBILITY_POLICY' => 'mapped_user',
        'SIGNATURE_STORAGE_MODE' => 'blob',
        'SIGNATURE_STORAGE_DUAL_WRITE_ENABLED' => 'false',
        'SIGNATURE_STORAGE_FILE_ONLY_ENABLED' => 'false',
        'SIGNATURE_IDENTITY_TEST_DATABASE' => 'safeop_signature_test_18b7ab209d',
    ];
    foreach ($testEnvironment as $name => $value) {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }

    require_once __DIR__ . '/../config/core.php';
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/AuthSession.php';
    require_once __DIR__ . '/../objects/ErpUserPrincipal.php';

    $_ENV['APP_ENV'] = 'local';
    $_SERVER['APP_ENV'] = 'local';
    putenv('APP_ENV=local');
    $config = DatabaseConfig::fromEnvironment();
    if ($config->host() !== '127.0.0.1' || $config->port() !== 3307) {
        http_response_code(403);
        exit;
    }
    $database = $_ENV['SIGNATURE_IDENTITY_TEST_DATABASE'] ?? '';
    if ($database !== 'safeop_signature_test_18b7ab209d') {
        http_response_code(403);
        exit;
    }
    $pdo = new PDO(
        'mysql:host=127.0.0.1;port=3307;dbname=' . $database . ';charset=utf8mb4',
        $config->username(),
        $config->password(),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    $connectionCache = new ReflectionProperty(Database::class, 'connections');
    $connectionCache->setAccessible(true);
    $connectionCache->setValue(null, ['kpattgroup_user' => $pdo]);
    $_ENV['APP_ENV'] = 'production';
    $_SERVER['APP_ENV'] = 'production';
    putenv('APP_ENV=production');

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($path === '/__test/session') {
        $owner = $_GET['owner'] ?? '';
        if (!in_array($owner, ['A', 'B'], true)) {
            http_response_code(400);
            exit;
        }
        $oid = $_ENV['SAFEOP_SIGNATURE_TEST_OID_' . $owner] ?? '';
        $statement = $pdo->prepare('SELECT ID FROM users WHERE LOWER(TRIM(m365_oid)) = :oid ORDER BY ID LIMIT 2');
        $statement->bindValue(':oid', strtolower($oid), PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_COLUMN);
        if (count($rows) < 1) {
            http_response_code(500);
            exit;
        }
        $tenant = ($_GET['tenant_mismatch'] ?? '') === '1'
            ? '99999999-9999-4999-8999-999999999999'
            : $testEnvironment['MICROSOFT_TENANT_ID'];
        $email = ($_GET['microsoft_email'] ?? '') === '1' ? 'microsoft-' . strtolower($owner) . '@example.test' : null;
        $nonce = AuthSession::createPreAuthNonce();
        if (!AuthSession::consumePreAuthNonce($nonce)) {
            http_response_code(500);
            exit;
        }
        $principal = new ErpUserPrincipal((string) $rows[0], 'Safety', $tenant, $oid, 'Synthetic Signature User', 'Test', $email);
        AuthSession::createStandaloneAuthenticatedSession($principal);
        $csrfToken = AuthSession::csrfToken();
        if (($_GET['invalid_oid'] ?? '') === '1') {
            $_SESSION['auth']['identity']['object_id'] = 'invalid-object-id';
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['csrfToken' => $csrfToken], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($path === '/api/user/signature') {
        require __DIR__ . '/../user/signature.php';
    }

    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/erp_database.php';

function signatureProductionTestAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function signatureProductionTestUuid(): string
{
    $hex = bin2hex(random_bytes(16));
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
}

function signatureProductionTestRequest(string $base, string $path, string $method = 'GET', ?array $session = null, ?string $body = null, bool $validCsrf = true): array
{
    $headers = ['Accept: application/json'];
    if ($session !== null) $headers[] = 'Cookie: ' . $session['cookie'];
    if (in_array($method, ['PUT', 'DELETE'], true)) {
        $headers[] = 'Origin: https://frontend.example.test';
        $headers[] = 'X-CSRF-Token: ' . ($validCsrf ? ($session['csrf'] ?? '') : 'invalid-test-csrf');
    }
    if ($method === 'PUT') $headers[] = 'Content-Type: application/json';
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
    ]);
    $response = curl_exec($curl);
    if (!is_string($response)) throw new RuntimeException('Loopback signature test request failed.');
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);
    $responseHeaders = substr($response, 0, $headerSize);
    $responseBody = substr($response, $headerSize);
    $cookies = [];
    if (preg_match_all('/^Set-Cookie:\s*([^=;]+)=([^;]*)/mi', $responseHeaders, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) $cookies[$match[1]] = $match[2];
    }
    $decoded = json_decode($responseBody, true);
    return ['status' => $status, 'data' => is_array($decoded) ? ($decoded['data'] ?? null) : null, 'body' => $decoded, 'cookies' => $cookies];
}

function signatureProductionTestLogin(string $base, string $owner, bool $microsoftEmail = false, bool $tenantMismatch = false, bool $invalidOid = false): array
{
    $query = http_build_query([
        'owner' => $owner,
        'microsoft_email' => $microsoftEmail ? '1' : '0',
        'tenant_mismatch' => $tenantMismatch ? '1' : '0',
        'invalid_oid' => $invalidOid ? '1' : '0',
    ]);
    $response = signatureProductionTestRequest($base, '/__test/session?' . $query);
    signatureProductionTestAssert($response['status'] === 200 && is_array($response['body']), 'Synthetic authenticated session could not be created.');
    $cookieName = 'SAFEOP_SIG_IDENTITY_TEST';
    signatureProductionTestAssert(isset($response['cookies'][$cookieName]), 'Authenticated test session cookie was not issued.');
    $csrf = $response['body']['csrfToken'] ?? null;
    signatureProductionTestAssert(is_string($csrf) && preg_match('/\A[a-f0-9]{64}\z/', $csrf) === 1, 'Test session did not return the expected CSRF token.');
    return ['cookie' => $cookieName . '=' . $response['cookies'][$cookieName], 'csrf' => $csrf];
}

function signatureProductionTestPng(): string
{
    $image = imagecreatetruecolor(16, 12);
    $color = imagecolorallocate($image, 30, 80, 120);
    imagefill($image, 0, 0, $color);
    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);
    if ((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'image/png') throw new RuntimeException('Synthetic PNG fixture is invalid.');
    return $bytes;
}

function signatureProductionTestPut(string $base, array $session, string $bytes): array
{
    $body = json_encode([
        'signature_name' => 'Synthetic Signature',
        'signature_image' => 'data:image/png;base64,' . base64_encode($bytes),
    ], JSON_THROW_ON_ERROR);
    return signatureProductionTestRequest($base, '/api/user/signature', 'PUT', $session, $body);
}

$config = DatabaseConfig::fromEnvironment();
signatureProductionTestAssert($config->host() === '127.0.0.1' && $config->port() === 3307, 'Refusing non-local database target.');
$database = 'safeop_signature_test_18b7ab209d';
$pdo = new PDO(
    'mysql:host=127.0.0.1;port=3307;dbname=' . $database . ';charset=utf8mb4',
    $config->username(),
    $config->password(),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);
$schemaCheck = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME IN ('users','user_signatures')");
$schemaCheck->execute([':schema' => $database]);
signatureProductionTestAssert((int) $schemaCheck->fetchColumn() === 2, 'Required disposable test tables are unavailable.');
$columnsCheck = $pdo->prepare("SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = :schema AND ((TABLE_NAME='users' AND COLUMN_NAME IN ('ID','fullname','role','posit','email','m365_oid')) OR (TABLE_NAME='user_signatures' AND COLUMN_NAME IN ('ID','email','m365_oid','signature_name','signature_image','mime_type','CDATE','UDATE')))");
$columnsCheck->execute([':schema' => $database]);
$columnKeys = [];
foreach ($columnsCheck->fetchAll(PDO::FETCH_ASSOC) as $row) $columnKeys[] = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'];
signatureProductionTestAssert(count($columnKeys) === 14, 'Disposable test schema does not match the existing blob-mode table contract.');

$tenant = '11111111-1111-4111-8111-111111111111';
$oidA = signatureProductionTestUuid();
$oidB = signatureProductionTestUuid();
$emailA = 'erp-a-' . bin2hex(random_bytes(4)) . '@example.test';
$emailB = 'erp-b-' . bin2hex(random_bytes(4)) . '@example.test';
$server = null;
$sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'safeop-signature-production-http-' . bin2hex(random_bytes(8));
$serverOut = $sessionDir . DIRECTORY_SEPARATOR . 'server.out.log';
$serverErr = $sessionDir . DIRECTORY_SEPARATOR . 'server.err.log';
$ownerIds = [];
try {
    if (!mkdir($sessionDir, 0700)) throw new RuntimeException('Could not create isolated signature HTTP test directory.');
    $insertUser = $pdo->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:name, :role, :posit, :email, :oid)');
    foreach ([['A', $oidA, $emailA], ['B', $oidB, $emailB]] as [$owner, $oid, $email]) {
        $insertUser->execute([':name' => 'Synthetic Owner ' . $owner, ':role' => 'Safety', ':posit' => 'Test', ':email' => $email, ':oid' => $oid]);
        $ownerIds[] = (int) $pdo->lastInsertId();
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errorMessage);
    if (!is_resource($socket)) throw new RuntimeException('Could not reserve a loopback test port.');
    $socketName = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr(strrchr($socketName, ':'), 1);
    $env = array_merge(is_array(getenv()) ? getenv() : [], $_ENV, [
        'SAFEOP_SIGNATURE_PRODUCTION_TEST' => '1',
        'SIGNATURE_IDENTITY_TEST_DATABASE' => $database,
        'SAFEOP_SIGNATURE_TEST_OID_A' => $oidA,
        'SAFEOP_SIGNATURE_TEST_OID_B' => $oidB,
        'APP_ENV' => 'production',
        'FRONTEND_URL' => 'https://frontend.example.test',
        'SESSION_NAME' => 'SAFEOP_SIG_IDENTITY_TEST',
        'AUTH_COOKIE_SECURE' => 'true',
        'MICROSOFT_TENANT_ID' => $tenant,
        'MICROSOFT_CLIENT_ID' => '22222222-2222-4222-8222-222222222222',
        'MICROSOFT_JWKS_CACHE_DIR' => $sessionDir . DIRECTORY_SEPARATOR . 'jwks',
        'STANDALONE_ERP_AUTH_ENABLED' => 'true',
        'ERP_ACCOUNT_ELIGIBILITY_POLICY' => 'mapped_user',
        'SIGNATURE_STORAGE_MODE' => 'blob',
        'DB_HOST' => $config->host(),
        'DB_PORT' => (string) $config->port(),
        'DB_USERNAME' => $config->username(),
        'DB_PASSWORD' => $config->password(),
    ]);
    $extensions = PHP_VERSION_ID < 80000
        ? ['-d', 'extension=' . ini_get('extension_dir') . DIRECTORY_SEPARATOR . 'php_gd2.dll', '-d', 'extension=' . ini_get('extension_dir') . DIRECTORY_SEPARATOR . 'php_fileinfo.dll']
        : [];
    $command = array_merge([PHP_BINARY], $extensions, ['-d', 'variables_order=EGPCS', '-d', 'session.save_path=' . $sessionDir, '-S', '127.0.0.1:' . $port, __FILE__]);
    $server = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $serverOut, 'a'], 2 => ['file', $serverErr, 'a']], $pipes, dirname(__DIR__), $env);
    if (!is_resource($server)) throw new RuntimeException('Could not start loopback signature API test server.');
    fclose($pipes[0]);
    $base = 'http://127.0.0.1:' . $port;
    $ready = false;
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $probe = @file_get_contents($base . '/missing');
        if (is_string($probe) || isset($http_response_header)) { $ready = true; break; }
        usleep(50000);
    }
    signatureProductionTestAssert($ready, 'Loopback signature API test server did not start.');

    $unauthorized = signatureProductionTestRequest($base, '/api/user/signature', 'GET', ['cookie' => 'SAFEOP_SIG_IDENTITY_TEST=' . bin2hex(random_bytes(16)), 'csrf' => '']);
    signatureProductionTestAssert($unauthorized['status'] === 401, 'Unauthenticated request was not rejected; status=' . $unauthorized['status'] . ', wrapper=' . (($unauthorized['body']['status'] ?? 'none')));

    $sessionA = signatureProductionTestLogin($base, 'A');
    $empty = signatureProductionTestRequest($base, '/api/user/signature', 'GET', $sessionA);
    signatureProductionTestAssert($empty['status'] === 200 && ($empty['data']['has_signature'] ?? null) === false && array_key_exists('signature_image', $empty['data']) && $empty['data']['signature_image'] === null, 'GET without Microsoft email failed; status=' . $empty['status'] . ', code=' . (is_array($empty['data']) ? ($empty['data']['code'] ?? 'none') : 'none'));

    $bytesA = signatureProductionTestPng();
    $microsoftSession = signatureProductionTestLogin($base, 'A', true);
    $putMicrosoft = signatureProductionTestPut($base, $microsoftSession, $bytesA);
    signatureProductionTestAssert($putMicrosoft['status'] === 200 && ($putMicrosoft['data']['saved'] ?? false) === true, 'PUT with Microsoft verified email failed.');
    $storedA = $pdo->prepare('SELECT email FROM user_signatures WHERE m365_oid = :oid LIMIT 1');
    $storedA->execute([':oid' => $oidA]);
    signatureProductionTestAssert($storedA->fetchColumn() === 'microsoft-a@example.test', 'PUT did not prefer the Microsoft verified email.');

    $bytesB = signatureProductionTestPng();
    $sessionB = signatureProductionTestLogin($base, 'B');
    $putFallback = signatureProductionTestPut($base, $sessionB, $bytesB);
    signatureProductionTestAssert($putFallback['status'] === 200 && ($putFallback['data']['saved'] ?? false) === true, 'PUT with approved ERP email fallback failed.');
    $storedB = $pdo->prepare('SELECT email FROM user_signatures WHERE m365_oid = :oid LIMIT 1');
    $storedB->execute([':oid' => $oidB]);
    signatureProductionTestAssert($storedB->fetchColumn() === $emailB, 'ERP email fallback was not used only for the signature row.');

    $getA = signatureProductionTestRequest($base, '/api/user/signature', 'GET', $sessionA);
    $getB = signatureProductionTestRequest($base, '/api/user/signature', 'GET', $sessionB);
    signatureProductionTestAssert($getA['status'] === 200 && ($getA['data']['signature_image'] ?? null) === 'data:image/png;base64,' . base64_encode($bytesA), 'GET did not return only the authenticated user A signature.');
    signatureProductionTestAssert($getB['status'] === 200 && ($getB['data']['signature_image'] ?? null) === 'data:image/png;base64,' . base64_encode($bytesB), 'GET did not return only the authenticated user B signature.');

    $updateEmail = $pdo->prepare('UPDATE users SET email = :email WHERE m365_oid = :oid');
    foreach (['', 'invalid'] as $unusableEmail) {
        $updateEmail->execute([':email' => $unusableEmail, ':oid' => $oidB]);
        $invalidFallbackSession = signatureProductionTestLogin($base, 'B');
        $invalidFallback = signatureProductionTestPut($base, $invalidFallbackSession, $bytesB);
        signatureProductionTestAssert($invalidFallback['status'] === 503 && ($invalidFallback['data']['code'] ?? null) === 'VERIFIED_EMAIL_UNAVAILABLE', 'PUT with missing or invalid ERP email was not rejected safely.');
    }
    $updateEmail->execute([':email' => $emailB, ':oid' => $oidB]);

    $badCsrf = signatureProductionTestRequest($base, '/api/user/signature', 'DELETE', $sessionB, null, false);
    signatureProductionTestAssert($badCsrf['status'] === 403, 'DELETE with invalid CSRF token was not rejected.');

    $deleteA = signatureProductionTestRequest($base, '/api/user/signature', 'DELETE', $sessionA, null, true);
    signatureProductionTestAssert($deleteA['status'] === 200 && ($deleteA['data']['deleted'] ?? false) === true, 'DELETE without Microsoft email failed with valid CSRF.');
    $emptyAfterDelete = signatureProductionTestRequest($base, '/api/user/signature', 'GET', $sessionA);
    signatureProductionTestAssert($emptyAfterDelete['status'] === 200 && ($emptyAfterDelete['data']['has_signature'] ?? null) === false, 'DELETE did not remove only the current user signature.');

    $duplicate = $pdo->prepare('INSERT INTO users (fullname, role, posit, email, m365_oid) VALUES (:name, :role, :posit, :email, :oid)');
    $duplicate->execute([':name' => 'Synthetic Duplicate', ':role' => 'Safety', ':posit' => 'Test', ':email' => 'duplicate@example.test', ':oid' => $oidB]);
    $duplicateSession = signatureProductionTestLogin($base, 'B');
    $duplicateMapping = signatureProductionTestRequest($base, '/api/user/signature', 'GET', $duplicateSession);
    signatureProductionTestAssert($duplicateMapping['status'] !== 200, 'Duplicate OID mapping was accepted by the protected endpoint.');

    $wrongTenantSession = signatureProductionTestLogin($base, 'A', false, true);
    $wrongTenant = signatureProductionTestRequest($base, '/api/user/signature', 'GET', $wrongTenantSession);
    signatureProductionTestAssert($wrongTenant['status'] !== 200, 'Mismatched tenant was accepted.');
    $badOidSession = signatureProductionTestLogin($base, 'A', false, false, true);
    $badOid = signatureProductionTestRequest($base, '/api/user/signature', 'GET', $badOidSession);
    signatureProductionTestAssert($badOid['status'] !== 200, 'Invalid object ID was accepted.');

    echo "Production-style signature endpoint tests passed: GET email-less/empty/owner-scoped, PUT Microsoft/fallback/rejection, DELETE email-less/CSRF, duplicate OID, unauthenticated, tenant and OID validation.\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach ([$oidA, $oidB] as $oid) {
        $deleteSignatures = $pdo->prepare('DELETE FROM user_signatures WHERE m365_oid = :oid');
        $deleteSignatures->execute([':oid' => $oid]);
        $deleteUsers = $pdo->prepare('DELETE FROM users WHERE m365_oid = :oid');
        $deleteUsers->execute([':oid' => $oid]);
    }
    if (is_dir($sessionDir) && !is_link($sessionDir)) {
        foreach (new DirectoryIterator($sessionDir) as $entry) {
            if ($entry->isDot()) continue;
            $path = $entry->getPathname();
            if ($entry->isFile() && !$entry->isLink()) @unlink($path);
        }
        @rmdir($sessionDir);
    }
}
