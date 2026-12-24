<?php

declare(strict_types=1);

// Shared by the trip/fuel_*.php handlers ("จัดการน้ำมัน", docs/fuel-api.md). They live in trip/ like conduct_*.php, so
// the deploy tooling needs no new directory.
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/FuelManagement.php';
require_once __DIR__ . '/../objects/TripManagement.php';

/**
 * The JSON body of a state-changing request, after the same browser checks as the other cookie-session APIs.
 *
 * @return mixed
 */
function fuelPostBody()
{
    require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
    if (!AuthRequestSecurity::hasTrustedOrigin()) {
        sendResponse(403, 'error', 'Origin not allowed.');
    }
    if (!AuthRequestSecurity::hasJsonContentType()) {
        sendResponse(415, 'error', 'Content-Type must be application/json.');
    }
    if (!AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())) {
        sendResponse(403, 'error', 'Invalid request security token.');
    }
    $raw = file_get_contents('php://input', false, null, 0, FuelManagement::MAX_BODY_BYTES + 1);

    return is_string($raw) && strlen($raw) <= FuelManagement::MAX_BODY_BYTES ? json_decode($raw, true) : null;
}

/** @return never */
function fuelInvalid(InvalidArgumentException $exception): void
{
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
    exit;
}

/** @return never */
function fuelUnavailable(): void
{
    error_log('[Fuel] KPN DRIVER could not answer.');
    sendResponse(503, 'error', 'Fuel management is unavailable.', ['code' => 'FUEL_SERVICE_UNAVAILABLE']);
    exit;
}

/**
 * Puts a bill in ($replace false: only a fill still waiting) or changes one already in. "by" comes from the session.
 *
 * @param array<string, mixed> $user
 */
function fuelSaveBill(array $user, bool $replace): void
{
    try {
        $request = FuelManagement::billRequest(fuelPostBody());
    } catch (InvalidArgumentException $exception) {
        fuelInvalid($exception);
    }
    $client = requireKpnDriverService();
    try {
        $answer = $client->request('POST', '/fuel/bill', [], $request + ['by' => TripManagement::unlockedBy($user), 'replace' => $replace]);
        $refusal = $answer['status'] === 200 ? null : FuelManagement::refusal($answer);
        $record = $refusal === null ? FuelManagement::record($answer['data']['record'] ?? null) : null;
    } catch (Throwable $exception) {
        fuelUnavailable();
    }
    if ($refusal !== null) {
        sendResponse($refusal[0], 'error', 'The bill cannot be saved.', ['code' => $refusal[1]]);
    }
    sendResponse(200, 'success', 'Bill saved.', ['record' => $record]);
}
