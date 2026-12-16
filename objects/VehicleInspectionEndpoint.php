<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../middleware/require_vehicle_inspection_permission.php';
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/VehicleInspectionInput.php';
require_once __DIR__ . '/VehicleInspectionStore.php';
require_once __DIR__ . '/OpAccessScope.php';
require_once __DIR__ . '/VehicleInspectionImageStorage.php';
require_once __DIR__ . '/VehicleInspectionPlanStore.php';
require_once __DIR__ . '/VehicleInspectionRegistrationStore.php';

/** Shared request plumbing for vehicle-inspection/*.php endpoints. */
final class VehicleInspectionEndpoint
{
    /**
     * Checks the method first (405), then the permission (401/403, plus Origin/CSRF for POST).
     * @return array{id:int, role:string, name:string}
     */
    public static function begin(string $method, string $permission): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
            header('Allow: ' . $method);
            sendResponse(405, 'error', 'Method not allowed.');
        }
        $actor = requireVehicleInspectionPermission($permission);
        if ($method === 'POST' && !AuthRequestSecurity::hasJsonContentType()) {
            sendResponse(415, 'error', 'Content-Type must be application/json.');
        }
        return $actor;
    }

    public static function store(): VehicleInspectionStore
    {
        return new VehicleInspectionStore(
            Database::connect('kpattgroup_vehicles'),
            Database::connect('kpattgroup_admin'),
            Database::connect('kpattgroup_mk')
        );
    }

    public static function planStore(): VehicleInspectionPlanStore
    {
        return new VehicleInspectionPlanStore(
            Database::connect('kpattgroup_vehicles'),
            Database::connect('kpattgroup_admin'),
            Database::connect('kpattgroup_mk'),
            Database::connect('kpattgroup_user')
        );
    }

    public static function registrationStore(): VehicleInspectionRegistrationStore
    {
        return new VehicleInspectionRegistrationStore(Database::connect('kpattgroup_vehicles'));
    }

    /** @return mixed decoded JSON body (validated by VehicleInspectionInput) */
    public static function body(int $maxBytes = 262144)
    {
        $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            sendResponse(413, 'error', 'Request body is too large.', ['code' => 'INVALID_REQUEST']);
        }
        return json_decode($raw, true);
    }

    /** @return list<string>|null customer codes an Operation user may see; null = every factory */
    public static function allowedCodes(VehicleInspectionStore $store, array $actor): ?array
    {
        return $store->customerCodes(self::allowedCustomerIds($actor));
    }

    /** @return list<int>|null customer_data IDs an Operation user may see; null = every factory */
    public static function allowedCustomerIds(array $actor): ?array
    {
        return OpAccessScope::allowedCustomerIds(Database::connect('kpattgroup_user'), ['id' => $actor['id'], 'role' => $actor['role']], null);
    }

    /** Deletes files left by a commit; storage is only needed (and must be configured) when there are files. */
    public static function deleteImageFiles(array $names): void
    {
        if ($names !== []) {
            VehicleInspectionImageStorage::fromEnv()->deleteAll($names);
        }
    }

    /** Runs $action and maps domain errors to HTTP responses; never leaks SQL details. */
    public static function run(callable $action): void
    {
        try {
            $action();
        } catch (InvalidArgumentException $exception) {
            sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
        } catch (VehicleInspectionNotFound $exception) {
            sendResponse(404, 'error', $exception->getMessage(), ['code' => 'NOT_FOUND']);
        } catch (VehicleInspectionConflict $exception) {
            sendResponse(409, 'error', $exception->getMessage(), ['code' => 'CONFLICT']);
        } catch (Throwable $exception) {
            error_log('[Vehicle Inspection] Request failed: ' . get_class($exception));
            sendResponse(503, 'error', 'Vehicle inspection is unavailable.', ['code' => 'VEHICLE_INSPECTION_UNAVAILABLE']);
        }
    }
}
