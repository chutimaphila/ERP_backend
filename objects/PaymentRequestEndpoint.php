<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
// Resolves the signed-in ERP user and checks a permission (plus Origin/CSRF on POST); not specific to vehicles.
require_once __DIR__ . '/../middleware/require_vehicle_inspection_permission.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/PaymentRequestStore.php';
require_once __DIR__ . '/PaymentDashboardStore.php';
require_once __DIR__ . '/PaymentRequestFileStorage.php';
require_once __DIR__ . '/VehicleBankAccountStore.php';
require_once __DIR__ . '/PayeeDocumentStore.php';
require_once __DIR__ . '/UserAccountStore.php';

/** Shared request plumbing of the endpoints on kpattgroup_account (payment-request/, payment-dashboard/, op-access/account-*, vehicle/bank-account*). Every office role holds payment_request.use; the store narrows it. */
final class PaymentRequestEndpoint
{
    /** @return array{id:int, role:string, name:string, posit:?string, duties:list<string>} */
    public static function begin(string $method, bool $json = true, string $permission = Permission::PAYMENT_REQUEST_USE): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
            header('Allow: ' . $method);
            sendResponse(405, 'error', 'Method not allowed.');
        }
        $actor = requireVehicleInspectionPermission($permission);
        if ($method === 'POST' && $json && !AuthRequestSecurity::hasJsonContentType()) {
            sendResponse(415, 'error', 'Content-Type must be application/json.');
        }
        try {
            return $actor + ['duties' => (new AccountDutyStore(Database::connectAccount()))->dutiesOf($actor['id'], $actor['role'])];
        } catch (Throwable $exception) {
            self::unavailable($exception);
        }
    }

    /** The spending dashboard: by role, or by the spending duty of an Account user. */
    public static function beginDashboard(): void
    {
        $actor = self::begin('GET');
        $policy = RoleAuthorizationPolicy::fromArray(require __DIR__ . '/../config/authorization.php');
        if (!$policy->allows($actor['role'], Permission::PAYMENT_DASHBOARD_USE) && !in_array('spending', $actor['duties'], true)) {
            sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
        }
    }

    public static function store(): PaymentRequestStore
    {
        return new PaymentRequestStore(
            Database::connectAccount(),
            Database::connect('kpattgroup_user'),
            // a missing APP_ENV means production, as in config/auth.php
            ($_ENV['APP_ENV'] ?? 'production') === 'local'
        );
    }

    /** @return list<string> */
    public static function roles(): array
    {
        return array_keys(require __DIR__ . '/../config/authorization.php');
    }

    public static function accounts(): UserAccountStore
    {
        return new UserAccountStore(Database::connectUserAccessWrite(), Database::connectAccount(), self::roles());
    }

    public static function dashboard(): PaymentDashboardStore
    {
        return new PaymentDashboardStore(Database::connectAccount(), self::roles());
    }

    public static function bankAccounts(): VehicleBankAccountStore
    {
        return new VehicleBankAccountStore(Database::connectAccount(), Database::connect('kpattgroup_admin'), Database::connect('kpattgroup_mk'));
    }

    public static function payeeDocuments(): PayeeDocumentStore
    {
        return new PayeeDocumentStore(Database::connectAccount(), Database::connect('kpattgroup_admin'));
    }

    /** The bytes of the multipart field "file": a PDF, JPEG or PNG up to 10 MB, checked before anything touches the disk. */
    public static function uploadedBytes(): string
    {
        $upload = $_FILES['file'] ?? null;
        // Over post_max_size PHP drops the whole body, so "no file" also means "too large".
        if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
            throw new InvalidArgumentException('The file must be a PDF, JPEG or PNG up to 10 MB.');
        }
        $bytes = (string) file_get_contents($upload['tmp_name'], false, null, 0, PaymentRequestFileStorage::MAX_BYTES + 1);
        PaymentRequestFileStorage::detect($bytes);
        return $bytes;
    }

    /** @param array{stored_name:string, original_name:string, mime_type:string} $file */
    public static function sendFile(array $file): void
    {
        $bytes = PaymentRequestFileStorage::fromEnv()->read($file['stored_name']);
        http_response_code(200);
        header('Content-Type: ' . $file['mime_type']);
        header('Content-Length: ' . strlen($bytes));
        header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($file['original_name']));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
    }

    /** @return mixed decoded JSON; PaymentRequestInput checks its shape */
    public static function body(int $maxBytes = 262144)
    {
        $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            sendResponse(413, 'error', 'Request body is too large.', ['code' => 'INVALID_REQUEST']);
        }
        return json_decode($raw, true);
    }

    /** Runs $action and maps domain errors to HTTP responses; never leaks SQL details. */
    public static function run(callable $action): void
    {
        try {
            $action();
        } catch (InvalidArgumentException $exception) {
            sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
        } catch (PaymentRequestIncomplete $exception) {
            sendResponse(422, 'error', $exception->getMessage(), ['code' => 'INCOMPLETE']);
        } catch (PaymentRequestForbidden $exception) {
            sendResponse(403, 'error', $exception->getMessage(), ['code' => 'NOT_ALLOWED']);
        } catch (PaymentRequestNotFound $exception) {
            sendResponse(404, 'error', $exception->getMessage(), ['code' => 'NOT_FOUND']);
        } catch (PaymentRequestConflict $exception) {
            sendResponse(409, 'error', $exception->getMessage(), ['code' => 'CONFLICT']);
        } catch (Throwable $exception) {
            self::unavailable($exception);
        }
    }

    /** @return never */
    private static function unavailable(Throwable $exception): void
    {
        error_log('[Payment Request] Request failed: ' . get_class($exception));
        sendResponse(503, 'error', 'Payment requests are unavailable.', ['code' => 'PAYMENT_REQUEST_UNAVAILABLE']);
        exit;
    }
}
