<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
// Resolves the signed-in ERP user and checks a permission (plus Origin/CSRF on POST); not specific to vehicles.
require_once __DIR__ . '/../middleware/require_vehicle_inspection_permission.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/CheckinInput.php';
require_once __DIR__ . '/CheckinStore.php';

/** Shared request plumbing for checkin/*.php endpoints. Every endpoint needs checkin.use (Admin, AdminHR, AdminIT). */
final class CheckinEndpoint
{
    /** @return array{id:int, role:string, name:string} */
    public static function begin(string $method): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
            header('Allow: ' . $method);
            sendResponse(405, 'error', 'Method not allowed.');
        }
        $actor = requireVehicleInspectionPermission(Permission::CHECKIN_USE);
        if ($method === 'POST' && !AuthRequestSecurity::hasJsonContentType()) {
            sendResponse(415, 'error', 'Content-Type must be application/json.');
        }
        return $actor;
    }

    public static function store(): CheckinStore
    {
        return new CheckinStore(Database::connect('kpattgroup_checkin'));
    }

    /** @return list<string> the roles that hold checkin.use, i.e. whom a round can be shared with */
    public static function checkinRoles(): array
    {
        $roles = [];
        foreach (require __DIR__ . '/../config/authorization.php' as $role => $permissions) {
            if (in_array(Permission::CHECKIN_USE, $permissions, true)) {
                $roles[] = (string) $role;
            }
        }
        return $roles;
    }

    /** @return array<string, mixed> decoded JSON object body */
    public static function body(int $maxBytes = 65536): array
    {
        $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            sendResponse(413, 'error', 'Request body is too large.', ['code' => 'INVALID_REQUEST']);
        }
        return CheckinInput::object(json_decode($raw, true));
    }

    /** Runs $action and maps domain errors to HTTP responses; never leaks SQL details. */
    public static function run(callable $action): void
    {
        try {
            $action();
        } catch (InvalidArgumentException $exception) {
            sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
        } catch (CheckinForbidden $exception) {
            sendResponse(403, 'error', $exception->getMessage(), ['code' => 'NOT_CREATOR']);
        } catch (CheckinNotFound $exception) {
            sendResponse(404, 'error', $exception->getMessage(), ['code' => 'NOT_FOUND']);
        } catch (CheckinConflict $exception) {
            sendResponse(409, 'error', $exception->getMessage(), ['code' => 'CONFLICT']);
        } catch (Throwable $exception) {
            error_log('[Checkin] Request failed: ' . get_class($exception));
            sendResponse(503, 'error', 'Check-in is unavailable.', ['code' => 'CHECKIN_UNAVAILABLE']);
        }
    }
}
