<?php

declare(strict_types=1);

// Shared by the trip/extra_slip_*.php and trip/extra_driver_*.php pages (docs/trip-management-api.md, 2026-12-28 · 2026-12-30).
require_once __DIR__ . '/../middleware/require_trip_permission.php';
require_once __DIR__ . '/../objects/TripExtraSlips.php';

/**
 * The JSON body, after the same browser checks as the other cookie-session APIs.
 *
 * @return mixed
 */
function extraSlipBody()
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
    $raw = file_get_contents('php://input', false, null, 0, TripExtraSlips::MAX_BODY_BYTES + 1);

    return is_string($raw) && strlen($raw) <= TripExtraSlips::MAX_BODY_BYTES ? json_decode($raw, true) : null;
}

/** @return never */
function extraSlipInvalid(InvalidArgumentException $exception): void
{
    sendResponse(400, 'error', $exception->getMessage(), ['code' => 'INVALID_REQUEST']);
    exit;
}

/** @return never */
function extraSlipUnavailable(): void
{
    error_log('[Trip Management] Extra payment slip is unavailable.');
    sendResponse(503, 'error', 'Trip management is unavailable.', ['code' => 'TRIP_SERVICE_UNAVAILABLE']);
    exit;
}

/**
 * Operation users may act only on the factories assigned to them.
 *
 * @param array<string, mixed> $user
 */
function extraSlipRequireFactory(array $user, string $company): void
{
    try {
        require_once __DIR__ . '/../config/erp_database.php';
        require_once __DIR__ . '/../objects/OpAccessScope.php';
        $allowed = OpAccessScope::allowedCompanies(Database::connect('kpattgroup_user'), Database::connect('kpattgroup_mk'), $user);
    } catch (Throwable $exception) {
        extraSlipUnavailable();
    }
    if (!OpAccessScope::companyAllowed($allowed, $company)) {
        sendResponse(403, 'error', 'Permission denied.', ['code' => 'PERMISSION_DENIED']);
    }
}

/**
 * Asks KPN DRIVER and answers the page: the slip, or why there is none.
 *
 * @param array<string, mixed> $query
 * @param array<string, mixed>|null $payload
 */
function extraSlipAnswer(KpnDriverClient $client, string $method, array $query, ?array $payload): void
{
    try {
        [$status, $code, $slip, $driver] = TripExtraSlips::result($client->request($method, '/extra-vehicles/slip', $query, $payload));
    } catch (Throwable $exception) {
        extraSlipUnavailable();
    }
    if ($slip !== null) {
        sendResponse(200, 'success', 'Extra payment slip.', ['slip' => $slip, 'driver' => $driver]);
    }
    sendResponse($status, 'error', 'Extra payment slip is not available.', ['code' => $code]);
}

/**
 * The cookie-session checks for a multipart upload (no JSON body): trusted Origin + CSRF token.
 */
function extraSlipRequireBrowser(): void
{
    require_once __DIR__ . '/../objects/AuthRequestSecurity.php';
    if (!AuthRequestSecurity::hasTrustedOrigin()) {
        sendResponse(403, 'error', 'Origin not allowed.');
    }
    if (!AuthSession::verifyCsrfToken(AuthRequestSecurity::submittedCsrfToken())) {
        sendResponse(403, 'error', 'Invalid request security token.');
    }
}

/**
 * Forwards one call about attachments or saved drivers; answers the page with $build(KPN DRIVER's data), or the error.
 *
 * @param array<string, mixed> $query
 * @param array<string, mixed>|null $payload
 * @param callable(array): (array<string, mixed>|null) $build
 */
function extraDriverForward(KpnDriverClient $client, string $method, string $path, array $query, ?array $payload, string $message, callable $build): void
{
    try {
        $answer = $client->request($method, $path, $query, $payload);
        $ok = $answer['status'] >= 200 && $answer['status'] < 300;
        $data = $ok ? $build($answer['data']) : null;
    } catch (Throwable $exception) {
        extraSlipUnavailable();
    }
    if ($ok && $data === null) { // an answer this page can't read: an older or broken KPN DRIVER
        extraSlipUnavailable();
    }
    if ($data !== null) {
        sendResponse($answer['status'] === 201 ? 201 : 200, 'success', $message, $data);
    }
    [$status, $code] = TripExtraDrivers::error($answer);
    sendResponse($status, 'error', 'Extra vehicle request failed.', ['code' => $code]);
}

/** The JSON body of a small request, or a 400 answer. @return array<string, mixed> */
function extraDriverJsonBody(): array
{
    $body = extraSlipBody();
    if (!is_array($body)) {
        sendResponse(400, 'error', 'Invalid request body.', ['code' => 'INVALID_REQUEST']);
    }

    return $body;
}
