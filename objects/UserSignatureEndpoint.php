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

final class UserSignatureEndpoint
{
    public static function dispatch(): never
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
        } catch (UserSignatureAuthException $exception) {
            self::respond($exception->httpStatus, $exception->errorCode);
        } catch (Throwable) {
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
            } catch (Throwable) {
                error_log('[User Signature API] Image validation service failed.');
                self::respond(500, 'SIGNATURE_SERVICE_UNAVAILABLE');
            }
        }

        try {
            $repository = new UserSignatureRepository(Database::connect('kpattgroup_user'));
            if ($method === 'GET') {
                $saved = $repository->findByObjectId($identity['oid']);
                self::success([
                    'has_signature' => $saved !== null,
                    'signature_name' => $saved['signature_name'] ?? $identity['displayName'],
                    'signature_image' => $saved === null ? null : 'data:' . $saved['mime_type'] . ';base64,' . base64_encode($saved['signature_image']),
                    'mime_type' => $saved['mime_type'] ?? null,
                    'updated_at' => $saved['UDATE'] ?? null,
                ]);
            }
            if ($method === 'PUT') {
                $repository->upsert($identity['email'], $identity['oid'], $payload['signature_name'], $payload['signature_image'], $payload['mime_type']);
                self::success(['saved' => true]);
            }
            $repository->deleteByObjectId($identity['oid']);
            self::success(['deleted' => true]);
        } catch (Throwable) {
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
        } catch (Throwable) {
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
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email, 'UTF-8') > 200) {
            throw new UserSignatureAuthException(503, 'VERIFIED_EMAIL_UNAVAILABLE');
        }
        if (!hash_equals(strtolower($microsoft->tenantId()), $principal->tenantId())) {
            throw new UserSignatureAuthException(401, 'AUTHENTICATION_REQUIRED');
        }
        return ['environment' => 'production', 'email' => $email, 'oid' => $principal->objectId(), 'displayName' => $principal->displayName() ?? ''];
    }

    private static function success(array $data): never
    {
        sendResponse(200, 'success', 'Signature request completed.', $data);
    }

    private static function respond(int $status, string $code): never
    {
        $messages = [
            400 => 'Invalid request.', 401 => 'Authentication required.', 403 => 'Request security validation failed.',
            405 => 'Method not allowed.', 413 => 'Request is too large.', 415 => 'Unsupported media type.',
            422 => 'Signature data is invalid.', 500 => 'Signature operation failed.', 503 => 'Signature service is unavailable.',
        ];
        sendResponse($status, 'error', $messages[$status] ?? 'Signature service is unavailable.', ['code' => $code]);
    }
}

final class UserSignatureAuthException extends RuntimeException
{
    public function __construct(public readonly int $httpStatus, public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
