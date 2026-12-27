<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
// Resolves the signed-in ERP user and checks a permission (plus Origin/CSRF on POST); not specific to vehicles.
require_once __DIR__ . '/../middleware/require_vehicle_inspection_permission.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/PaymentRequestStore.php';
require_once __DIR__ . '/PaymentDashboardStore.php';

/** Shared request plumbing for payment-request/*.php and payment-dashboard/*.php endpoints. Every office role holds payment_request.use; the store narrows it. */
final class PaymentRequestEndpoint
{
    /** @return array{id:int, role:string, name:string, posit:?string} */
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
        return $actor;
    }

    public static function store(): PaymentRequestStore
    {
        return new PaymentRequestStore(Database::connect('kpattgroup_payment'));
    }

    public static function dashboard(): PaymentDashboardStore
    {
        return new PaymentDashboardStore(Database::connect('kpattgroup_payment'), array_keys(require __DIR__ . '/../config/authorization.php'));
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
            error_log('[Payment Request] Request failed: ' . get_class($exception));
            sendResponse(503, 'error', 'Payment requests are unavailable.', ['code' => 'PAYMENT_REQUEST_UNAVAILABLE']);
        }
    }
}
