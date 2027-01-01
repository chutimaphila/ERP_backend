<?php

declare(strict_types=1);

// Shared start of "ตารางเทียบจำนวนเที่ยว": who may read, and which factories.
require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../config/core.php';
// Resolves the signed-in ERP user, on the local site too; not specific to vehicles.
require_once __DIR__ . '/../middleware/require_vehicle_inspection_permission.php';
require_once __DIR__ . '/../middleware/require_trip_permission.php'; // requireKpnDriverService()
require_once __DIR__ . '/../objects/OpAccessScope.php';
require_once __DIR__ . '/../objects/TripBilling.php';
require_once __DIR__ . '/../objects/TripCompare.php';
require_once __DIR__ . '/../objects/TripSummary.php';

/**
 * Operation sees its own factories, its head and every other permitted role all of them.
 * @return array{actor: array{id:int, role:string, name:string, posit:?string}, allowed: list<string>|null} allowed null = every factory
 */
function tripCompareScope(string $method = 'GET', string $permission = Permission::TRIP_COMPARE_READ): array
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        sendResponse(405, 'error', 'Method not allowed.');
    }
    $actor = requireVehicleInspectionPermission($permission);
    try {
        return ['actor' => $actor, 'allowed' => OpAccessScope::companiesWithHead(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $actor)];
    } catch (Throwable $exception) {
        tripCompareUnavailable($exception);
    }
}

/** Account sees only what Operation sent (user decision 2027-01-01); ?sent=1 asks for the same view. @param array<string, mixed> $actor */
function tripCompareSentOnly(array $actor): bool
{
    return $actor['role'] === 'Account' || ($_GET['sent'] ?? null) === '1';
}

/** @return array<string, mixed> TripCompare::table() read from KPN DRIVER now */
function tripCompareTable(KpnDriverClient $client, string $company, string $by, string $from, string $to): array
{
    $answer = $client->request('GET', '/trips', ['company' => $company, 'from' => $from, 'to' => $to, 'by' => $by]);
    if ($answer['status'] !== 200) {
        throw new UnexpectedValueException('KPN DRIVER refused the request.');
    }
    return TripCompare::table($answer['data']['trips'] ?? null, $by, $from, $to);
}

/** @return array<string, mixed>|null TripBilling::page(), its cycle = the one "ตารางเที่ยววิ่ง" opens with; null = KPN DRIVER refused */
function tripCompareBilling(KpnDriverClient $client, string $company): ?array
{
    $answer = $client->request('GET', '/billing', ['company' => $company]);
    return $answer['status'] === 200 ? TripBilling::page($answer['data']) : null;
}

/**
 * Only names for the vehicles: when a list can't be read, the numbers still show.
 * @param list<array<string, mixed>> $rounds
 * @return list<array<string, mixed>>
 */
function tripCompareVehicles(KpnDriverClient $client, string $company, array $rounds): array
{
    $vehicles = [];
    try {
        $answer = $client->request('GET', '/drivers', ['company' => $company]);
        if ($answer['status'] === 200) {
            $vehicles = TripSummary::vehicles($answer['data']['drivers'] ?? null);
        }
    } catch (Throwable $exception) {
        error_log('[Trip Compare] Vehicle list is unavailable.');
    }
    try {
        return TripCompare::withBorrowedVehicles($rounds, $vehicles, Database::connect('kpattgroup_admin'));
    } catch (Throwable $exception) {
        error_log('[Trip Compare] ERP vehicles are unavailable.');
        return $vehicles;
    }
}

/** @return never */
function tripCompareUnavailable(Throwable $exception): void
{
    error_log('[Trip Compare] Request failed: ' . get_class($exception));
    sendResponse(503, 'error', 'Trip comparison is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
    exit;
}
