<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/erp_api.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/microsoft_auth.php';
require_once __DIR__ . '/../config/standalone_auth.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/AuthSession.php';
require_once __DIR__ . '/AuthRequestSecurity.php';
require_once __DIR__ . '/LocalMicrosoftProfileSession.php';
require_once __DIR__ . '/AccountProfileLookup.php';
require_once __DIR__ . '/StandalonePrincipalResolver.php';
require_once __DIR__ . '/UserSignatureRepository.php';
require_once __DIR__ . '/UserSignatureRequest.php';
require_once __DIR__ . '/UserSignatureFileStorage.php';
require_once __DIR__ . '/../config/signature_storage.php';

final class UserSignatureEndpoint
{
    public static function dispatch(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, ['GET', 'PUT', 'DELETE'], true)) {
            header('Allow: GET, PUT, DELETE');
            self::respond(405, 'METHOD_NOT_ALLOWED');
        }

        try {
            $identity = self::resolveIdentity();
            $identity = self::resolveOperationIdentity($method, $identity, static function (string $oid): string {
                return (new AccountProfileLookup(Database::connect('kpattgroup_user')))->findSignaturePersistenceEmailByObjectId($oid);
            });
        } catch (UserSignatureAuthException $exception) {
            self::respond($exception->httpStatus, $exception->errorCode);
        } catch (Throwable $compatException) {
            error_log('[User Signature API] Identity resolution failed.');
            self::respond(503, 'SIGNATURE_SERVICE_UNAVAILABLE');
        }

        if ($method !== 'GET') {
            if (!AuthRequestSecurity::hasTrustedOrigin()) {
                self::respond(403, 'CSRF_REJECTED');
            }
            $token = AuthRequestSecurity::submittedCsrfToken();
            $validCsrf = $identity['environment'] === 'local'
                ? LocalMicrosoftProfileSession::verifyCsrfToken($token)
                : AuthSession::verifyCsrfToken($token);
            if (!$validCsrf) {
                self::respond(403, 'CSRF_REJECTED');
            }
        }

        $payload = null;
        if ($method === 'PUT') {
            if (!AuthRequestSecurity::hasJsonContentType()) {
                self::respond(415, 'UNSUPPORTED_MEDIA_TYPE');
            }
            $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
            if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > UserSignatureRequest::MAX_BODY_BYTES) {
                self::respond(413, 'REQUEST_TOO_LARGE');
            }
            $body = file_get_contents('php://input', false, null, 0, UserSignatureRequest::MAX_BODY_BYTES + 1);
            if (!is_string($body) || $body === '') {
                self::respond(400, 'INVALID_REQUEST');
            }
            try {
                $payload = UserSignatureRequest::parse($body);
            } catch (UserSignatureRequestException $exception) {
                self::respond($exception->httpStatus, $exception->errorCode);
            } catch (Throwable $compatException) {
                error_log('[User Signature API] Image validation service failed.');
                self::respond(500, 'SIGNATURE_SERVICE_UNAVAILABLE');
            }
        }

        try {
            $storageMode = SignatureStorageConfig::mode();
            $fileStorage = null;
            if ($storageMode === 'dual') {
                if (!SignatureStorageConfig::dualWriteEnabled()) throw new RuntimeException('Dual signature storage is not enabled.');
                $fileStorage = new UserSignatureFileStorage(SignatureStorageConfig::path());
            } elseif ($storageMode === 'file_only') {
                if (!SignatureStorageConfig::fileOnlyEnabled()) throw new RuntimeException('File-only signature storage is not enabled.');
                $fileStorage = new UserSignatureFileStorage(SignatureStorageConfig::path());
            }
            $repository = new UserSignatureRepository(Database::connect('kpattgroup_user'));
            if ($method === 'GET') {
                $saved = $repository->findByObjectId($identity['oid']);
                if ($saved !== null && $storageMode === 'blob' && !is_string($saved['signature_image'])) {
                    throw new RuntimeException('BLOB signature is unavailable.');
                }
                if ($saved !== null && $storageMode === 'dual') {
                    $metadata = $repository->findFileMetadataByObjectId($identity['oid']);
                    $filename = $metadata['signature_filename'] ?? null; $size = $metadata['file_size'] ?? null;
                    if (($filename === null) !== ($size === null)) throw new RuntimeException('Signature metadata is incomplete.');
                    if ($filename !== null) {
                        $fileBytes = $fileStorage->read($filename, (int) $size, $saved['mime_type']);
                        if (!hash_equals(hash('sha256', $saved['signature_image']), hash('sha256', $fileBytes))) throw new RuntimeException('Signature file does not match the legacy BLOB.');
                        $saved['signature_image'] = $fileBytes;
                    }
                }
                if ($saved !== null && $storageMode === 'file_only') {
                    $recordMode = $repository->findStorageModeByObjectId($identity['oid']);
                    $metadata = $repository->findFileMetadataByObjectId($identity['oid']);
                    $filename = $metadata['signature_filename'] ?? null; $size = $metadata['file_size'] ?? null;
                    if (($filename === null) !== ($size === null)) throw new RuntimeException('Signature metadata is incomplete.');
                    if ($recordMode === 'file_only') {
                        if ($saved['signature_image'] !== null || !is_string($filename) || !is_numeric($size)) throw new RuntimeException('File-only signature state is invalid.');
                        $saved['signature_image'] = $fileStorage->read($filename, (int) $size, $saved['mime_type']);
                    } elseif (in_array($recordMode, ['blob', 'dual'], true) && is_string($saved['signature_image'])) {
                        $checkedBlob = UserSignatureRequest::parse(json_encode([
                            'signature_name' => $saved['signature_name'],
                            'signature_image' => 'data:' . $saved['mime_type'] . ';base64,' . base64_encode($saved['signature_image']),
                        ], JSON_THROW_ON_ERROR));
                        if ($recordMode === 'dual') {
                            if (!is_string($filename) || !is_numeric($size)) throw new RuntimeException('Dual signature metadata is missing.');
                            $fileBytes = $fileStorage->read($filename, (int) $size, $saved['mime_type']);
                            if (!hash_equals(hash('sha256', $checkedBlob['signature_image']), hash('sha256', $fileBytes))) throw new RuntimeException('Dual signature file does not match its BLOB.');
                        } elseif ($filename !== null) {
                            throw new RuntimeException('BLOB signature has unexpected file metadata.');
                        }
                        $saved['signature_image'] = $checkedBlob['signature_image'];
                    } else {
                        throw new RuntimeException('Signature storage marker or BLOB is invalid.');
                    }
                }
                self::success([
                    'has_signature' => $saved !== null,
                    'signature_name' => $saved['signature_name'] ?? $identity['displayName'],
                    'signature_image' => $saved === null ? null : 'data:' . $saved['mime_type'] . ';base64,' . base64_encode($saved['signature_image']),
                    'mime_type' => $saved['mime_type'] ?? null,
                    'updated_at' => $saved['UDATE'] ?? null,
                ]);
            }
            if ($method === 'PUT') {
                if ($storageMode === 'blob') {
                    $repository->upsert($identity['email'], $identity['oid'], $payload['signature_name'], $payload['signature_image'], $payload['mime_type']);
                } elseif ($storageMode === 'file_only') {
                    $filename = $fileStorage->write($payload['signature_image'], $payload['mime_type']);
                    try {
                        $repository->begin();
                        $repository->upsertFileOnly($identity['email'], $identity['oid'], $payload['signature_name'], $payload['mime_type'], $filename, strlen($payload['signature_image']));
                        $repository->commit();
                    } catch (Throwable $exception) {
                        $repository->rollback();
                        // Keep immutable files when commit outcome may be uncertain.
                        throw $exception;
                    }
                } else {
                    $filename = $fileStorage->write($payload['signature_image'], $payload['mime_type']);
                    try {
                        $repository->begin();
                        $repository->upsertDual($identity['email'], $identity['oid'], $payload['signature_name'], $payload['signature_image'], $payload['mime_type'], $filename);
                        $repository->commit();
                    } catch (Throwable $exception) {
                        $repository->rollback();
                        // Keep immutable files after any persistence error; commit outcome may be uncertain.
                        throw $exception;
                    }
                }
                self::success(['saved' => true]);
            }
            if ($storageMode === 'dual') { $repository->begin(); try { $repository->deleteByObjectId($identity['oid']); $repository->commit(); } catch (Throwable $exception) { $repository->rollback(); throw $exception; } }
            else $repository->deleteByObjectId($identity['oid']);
            self::success(['deleted' => true]);
        } catch (Throwable $compatException) {
            error_log('[User Signature API] Database operation failed.');
            self::respond(500, 'SIGNATURE_OPERATION_FAILED');
        }
    }

    private static function resolveIdentity(): array
    {
        $environment = ErpApiConfig::getAppEnvironment();
        if ($environment === 'local') {
            if (!ErpApiConfig::isLocalMicrosoftProfileEnabled() ||
                !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
                throw new UserSignatureAuthException(401, 'AUTHENTICATION_REQUIRED');
            }
            $identity = LocalMicrosoftProfileSession::identity();
            if ($identity === null) {
                throw new UserSignatureAuthException(401, 'AUTHENTICATION_REQUIRED');
            }
            $tenant = MicrosoftAuthConfig::fromEnvironment()->tenantId();
            if (!hash_equals(strtolower($tenant), strtolower($identity['tenant'])) ||
                preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i', $identity['oid']) !== 1 ||
                mb_strlen($identity['email'], 'UTF-8') > 200) {
                throw new UserSignatureAuthException(401, 'AUTHENTICATION_REQUIRED');
            }
            $profile = (new AccountProfileLookup(Database::connect('kpattgroup_user')))
                ->findForTrustedIdentity($identity['email'], $identity['oid']);
            return [
                'environment' => 'local', 'email' => $identity['email'], 'oid' => strtolower($identity['oid']),
                'displayName' => $profile['fullname'] ?? '',
            ];
        }

        if ($environment !== 'production') {
            throw new UserSignatureAuthException(503, 'SIGNATURE_SERVICE_UNAVAILABLE');
        }
        try {
            StandaloneAuthConfig::assertAvailable();
        } catch (Throwable $compatException) {
            throw new UserSignatureAuthException(503, 'SIGNATURE_SERVICE_UNAVAILABLE');
        }
        if (AuthSession::authenticationType() !== 'standalone') {
            throw new UserSignatureAuthException(401, 'AUTHENTICATION_REQUIRED');
        }
        $microsoft = MicrosoftAuthConfig::fromEnvironment();
        $principal = StandalonePrincipalResolver::forCurrentSession(
            new AccountProfileLookup(Database::connect('kpattgroup_user')),
            $microsoft->tenantId(),
            StandaloneAuthConfig::createEligibilityPolicy()
        )->resolve();
        $email = $principal->verifiedEmail();
        if (!hash_equals(strtolower($microsoft->tenantId()), $principal->tenantId())) {
            throw new UserSignatureAuthException(401, 'AUTHENTICATION_REQUIRED');
        }
        return ['environment' => 'production', 'email' => $email, 'oid' => $principal->objectId(), 'displayName' => $principal->displayName() ?? ''];
    }

    private static function resolveOperationIdentity(string $method, array $identity, callable $erpEmailLookup): array
    {
        if ($method !== 'PUT') {
            return $identity;
        }

        $email = $identity['email'] ?? null;
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email, 'UTF-8') > 200) {
            try {
                $email = $erpEmailLookup($identity['oid']);
            } catch (Throwable $compatException) {
                throw new UserSignatureAuthException(503, 'VERIFIED_EMAIL_UNAVAILABLE');
            }
        }
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email, 'UTF-8') > 200) {
            throw new UserSignatureAuthException(503, 'VERIFIED_EMAIL_UNAVAILABLE');
        }

        $identity['email'] = $email;
        return $identity;
    }
    private static function success(array $data): void
    {
        sendResponse(200, 'success', 'Signature request completed.', $data);
        exit;
    }

    private static function respond(int $status, string $code): void
    {
        $messages = [
            400 => 'Invalid request.', 401 => 'Authentication required.', 403 => 'Request security validation failed.',
            405 => 'Method not allowed.', 413 => 'Request is too large.', 415 => 'Unsupported media type.',
            422 => 'Signature data is invalid.', 500 => 'Signature operation failed.', 503 => 'Signature service is unavailable.',
        ];
        sendResponse($status, 'error', $messages[$status] ?? 'Signature service is unavailable.', ['code' => $code]);
        exit;
    }
}

final class UserSignatureAuthException extends RuntimeException
{
    private int $httpStatus;
    private string $errorCode;

    public function __construct(int $httpStatus, string $errorCode)
    {
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
        parent::__construct($errorCode);
    }

    public function __get(string $name)
    {
        if ($name === 'httpStatus' || $name === 'errorCode') {
            return $this->{$name};
        }

        throw new LogicException('Unknown signature authentication error property.');
    }

    public function __set(string $name, $value): void
    {
        throw new LogicException('Signature authentication error properties are immutable.');
    }
}
