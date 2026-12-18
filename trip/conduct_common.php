<?php

declare(strict_types=1);

// Shared by the trip/conduct_*.php handlers, after requireTripPermission(): the ERP's drivers and the user's factory scope.
require_once __DIR__ . '/../objects/ConductScore.php';
require_once __DIR__ . '/../objects/ConductDirectory.php';

/**
 * The working drivers and the factories this user may act on (Operation = the factories assigned to them).
 *
 * @return array{0: ConductDirectory, 1: list<string>|null}
 */
function conductDirectoryAndScope(array $user): array
{
    try {
        require_once __DIR__ . '/../config/erp_database.php';
        $customerDb = Database::connect('kpattgroup_mk');
        $allowed = OpAccessScope::allowedCompanies(Database::connect('kpattgroup_user'), $customerDb, $user);
        $directory = ConductDirectory::load(Database::connect('kpattgroup_admin'), $customerDb);
    } catch (Throwable $exception) {
        error_log('[Conduct Score] Driver list or factory scope is unavailable.');
        sendResponse(503, 'error', 'Conduct score is unavailable.', ['code' => 'CONDUCT_SERVICE_UNAVAILABLE']);
    }

    return [$directory, $allowed];
}

/**
 * The driver of this employee code when the user may act on them; 404 when not a working driver, 403 outside the scope.
 *
 * @param list<string>|null $allowed
 * @return array{employeeCode: string, name: string, company: string|null}
 */
function conductDriverInScope(ConductDirectory $directory, ?array $allowed, string $employeeCode): array
{
    $driver = $directory->find($employeeCode);
    if ($driver === null) {
        sendResponse(404, 'error', 'Driver not found.', ['code' => 'CONDUCT_DRIVER_NOT_FOUND']);
    }
    if (!ConductDirectory::driverAllowed($driver, $allowed)) {
        sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
    }

    return $driver;
}

/** Today in Bangkok, Y-m-d. */
function conductToday(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d');
}
