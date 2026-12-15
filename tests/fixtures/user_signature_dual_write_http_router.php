<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || getenv('SAFEOP_SIGNATURE_DUAL_HTTP_TEST') !== '1') {
    http_response_code(403);
    exit;
}

foreach (getenv() as $name => $value) {
    if (is_string($name) && is_string($value)) {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

$requestedStorageMode = getenv('SAFEOP_SIGNATURE_TEST_STORAGE_MODE');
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
    'SIGNATURE_STORAGE_MODE' => in_array($requestedStorageMode, ['dual', 'file_only'], true) ? $requestedStorageMode : 'dual',
    'SIGNATURE_STORAGE_DUAL_WRITE_ENABLED' => $requestedStorageMode === 'file_only' ? 'false' : 'true',
    'SIGNATURE_STORAGE_FILE_ONLY_ENABLED' => getenv('SAFEOP_SIGNATURE_TEST_FILE_ONLY_ENABLED') === '1' ? 'true' : 'false',
    'SIGNATURE_STORAGE_CLI_DATABASE' => 'safeop_signature_test_18b7ab209d',
    'SIGNATURE_STORAGE_PATH' => 'C:\\Users\\pompu\\AppData\\Local\\Temp\\safeop-signature-storage-1e71bb5331bb438f856db9cf63c9e872',
];
foreach ($testEnvironment as $name => $value) {
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
    putenv($name . '=' . $value);
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (!class_exists('SignatureCommitFaultTestPdo', false)) {
    /** Test-router-only PDO fault wrapper; never loaded by production entrypoints. */
    final class SignatureCommitFaultTestPdo extends PDO
    {
        private array $testEvents = [];

        public function __construct(
            string $dsn,
            string $username,
            string $password,
            array $options,
            private string $faultMode,
            private string $markerPath
        ) {
            parent::__construct($dsn, $username, $password, $options);
        }

        public function commit(): bool
        {
            if ($this->faultMode === 'after-commit-ack-loss') {
                $result = parent::commit();
                $this->testEvents[] = ['operation' => 'commit', 'result' => $result, 'in_transaction_after' => $this->inTransaction()];
                $this->writeTestMarker();
                if ($result) throw new RuntimeException('Synthetic lost acknowledgement after successful COMMIT.');
                return $result;
            }
            if ($this->faultMode === 'precommit-rollback-ack-loss') {
                $this->testEvents[] = ['operation' => 'commit', 'result' => false, 'in_transaction_after' => $this->inTransaction()];
                $this->writeTestMarker();
                throw new RuntimeException('Synthetic COMMIT acknowledgement failure before COMMIT.');
            }
            return parent::commit();
        }

        public function rollBack(): bool
        {
            if ($this->faultMode === 'precommit-rollback-ack-loss') {
                $result = parent::rollBack();
                $this->testEvents[] = ['operation' => 'rollback', 'result' => $result, 'in_transaction_after' => $this->inTransaction()];
                $this->writeTestMarker();
                if ($result) throw new RuntimeException('Synthetic lost acknowledgement after successful ROLLBACK.');
                return $result;
            }
            return parent::rollBack();
        }

        private function writeTestMarker(): void
        {
            $written = file_put_contents($this->markerPath, json_encode(['mode' => $this->faultMode, 'events' => $this->testEvents], JSON_THROW_ON_ERROR));
            if (!is_int($written)) throw new RuntimeException('Unable to record isolated transaction test events.');
        }
    }
}

if ($path === '/__test/local-profile') {
    require_once __DIR__ . '/../../config/use_local_profile_session.php';
    require_once __DIR__ . '/../../config/core.php';
    require_once __DIR__ . '/../../objects/AuthSession.php';
    require_once __DIR__ . '/../../objects/LocalMicrosoftProfileSession.php';
    require_once __DIR__ . '/../../objects/VerifiedMicrosoftIdentity.php';

    $owner = $_GET['owner'] ?? '';
    if (!in_array($owner, ['A', 'B'], true)) {
        http_response_code(400);
        exit;
    }
    $email = $owner === 'A' ? getenv('SAFEOP_SIGNATURE_OWNER_A_EMAIL') : getenv('SAFEOP_SIGNATURE_OWNER_B_EMAIL');
    $oid = $owner === 'A' ? getenv('SAFEOP_SIGNATURE_OWNER_A_OID') : getenv('SAFEOP_SIGNATURE_OWNER_B_OID');
    if (!is_string($email) || !is_string($oid)) {
        http_response_code(500);
        exit;
    }

    $nonce = AuthSession::createPreAuthNonce();
    if (!AuthSession::consumePreAuthNonce($nonce)) {
        http_response_code(500);
        exit;
    }
    LocalMicrosoftProfileSession::establish(new VerifiedMicrosoftIdentity([
        'iss' => 'https://issuer.example.test/tenant/v2.0',
        'aud' => 'synthetic-client',
        'tid' => $testEnvironment['MICROSOFT_TENANT_ID'],
        'oid' => $oid,
        'nonce' => $nonce,
        'preferred_username' => $email,
        'email' => $email,
    ]));

    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok' => true,
        'session_type' => 'local-profile-test-fixture',
        'csrfToken' => LocalMicrosoftProfileSession::csrfToken(),
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($path === '/api/user/signature') {
    if (($_SERVER['HTTP_X_SAFEOP_SIGNATURE_TEST_WRITE_FAILURE'] ?? '') === '1') {
        $failurePath = getenv('SAFEOP_SIGNATURE_WRITE_FAILURE_PATH');
        if (!is_string($failurePath) || !is_file($failurePath) || is_link($failurePath)) {
            http_response_code(403);
            exit;
        }
        // Only the explicitly marked loopback request sees this regular
        // sentinel file as its storage root; the normal test storage is intact.
        $_ENV['SIGNATURE_STORAGE_PATH'] = $failurePath;
        $_SERVER['SIGNATURE_STORAGE_PATH'] = $failurePath;
    }
    require_once __DIR__ . '/../../config/erp_database.php';
    $config = DatabaseConfig::fromEnvironment();
    if ($config->host() !== '127.0.0.1' || $config->port() !== 3307 || ($_ENV['SIGNATURE_STORAGE_CLI_DATABASE'] ?? '') !== 'safeop_signature_test_18b7ab209d') {
        http_response_code(403);
        exit;
    }
    $pdoOptions = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    $faultMode = $_SERVER['HTTP_X_SAFEOP_SIGNATURE_TEST_COMMIT_FAULT'] ?? '';
    if ($faultMode !== '') {
        $markerPath = getenv('SAFEOP_SIGNATURE_COMMIT_MARKER');
        if (!in_array($faultMode, ['after-commit-ack-loss', 'precommit-rollback-ack-loss'], true) || !is_string($markerPath) || !is_file($markerPath) || is_link($markerPath)) {
            http_response_code(403);
            exit;
        }
        $pdo = new SignatureCommitFaultTestPdo(
            'mysql:host=127.0.0.1;port=3307;dbname=safeop_signature_test_18b7ab209d;charset=utf8mb4',
            $config->username(),
            $config->password(),
            $pdoOptions,
            $faultMode,
            $markerPath
        );
    } else {
        $pdo = new PDO(
            'mysql:host=127.0.0.1;port=3307;dbname=safeop_signature_test_18b7ab209d;charset=utf8mb4',
            $config->username(),
            $config->password(),
            $pdoOptions
        );
    }
    $connectionCache = new ReflectionProperty(Database::class, 'connections');
    $connectionCache->setAccessible(true);
    $connectionCache->setValue(null, ['kpattgroup_user' => $pdo]);

    // Exercise the real public route, endpoint, auth checks and repository while
    // keeping Database::connect mapped only to this disposable schema.
    require __DIR__ . '/../../user/signature.php';
}

http_response_code(404);
header('Cache-Control: no-store');
