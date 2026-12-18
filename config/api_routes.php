<?php

declare(strict_types=1);

/**
 * Exact public API path allowlist for the development router and deployment docs.
 * The PHP implementation paths are fixed here and never derived from a request URL.
 *
 * @return array<string, array{file: string, method: string}>
 */
return [
    '/api/trip/companies' => ['file' => __DIR__ . '/../trip/companies.php', 'method' => 'GET'],
    '/api/trip/read' => ['file' => __DIR__ . '/../trip/read.php', 'method' => 'GET'],
    '/api/trip/unlock' => ['file' => __DIR__ . '/../trip/unlock.php', 'method' => 'POST'],
    '/api/trip/confirm' => ['file' => __DIR__ . '/../trip/confirm.php', 'method' => 'POST'],
    '/api/trip/cut' => ['file' => __DIR__ . '/../trip/cut.php', 'method' => 'POST'],
    '/api/trip/summary' => ['file' => __DIR__ . '/../trip/summary.php', 'method' => 'GET'],
    '/api/conduct/factories' => ['file' => __DIR__ . '/../trip/conduct_factories.php', 'method' => 'GET'],
    '/api/conduct/drivers' => ['file' => __DIR__ . '/../trip/conduct_drivers.php', 'method' => 'GET'],
    '/api/conduct/history' => ['file' => __DIR__ . '/../trip/conduct_history.php', 'method' => 'GET'],
    '/api/conduct/record' => ['file' => __DIR__ . '/../trip/conduct_record.php', 'method' => 'POST'],
    '/api/conduct/cancel' => ['file' => __DIR__ . '/../trip/conduct_cancel.php', 'method' => 'POST'],
    '/api/account/profile' => ['file' => __DIR__ . '/../account/profile.php', 'method' => 'GET'],
    '/api/user/signature' => ['file' => __DIR__ . '/../user/signature.php', 'method' => 'ANY'],
    '/api/account/logout' => ['file' => __DIR__ . '/../account/logout.php', 'method' => 'POST'],
    '/api/auth/challenge' => ['file' => __DIR__ . '/../auth/challenge.php', 'method' => 'POST'],
    '/api/auth/microsoft-profile-exchange' => ['file' => __DIR__ . '/../auth/microsoft-profile-exchange.php', 'method' => 'POST'],
    '/api/auth/microsoft-login' => ['file' => __DIR__ . '/../auth/microsoft-login.php', 'method' => 'POST'],
    '/api/driver/read' => ['file' => __DIR__ . '/../driver/read.php', 'method' => 'GET'],
    '/api/driver/read.php' => ['file' => __DIR__ . '/../driver/read.php', 'method' => 'GET'],
    '/api/driver/search' => ['file' => __DIR__ . '/../driver/read.php', 'method' => 'GET'],
    '/api/driver/create' => ['file' => __DIR__ . '/../driver/create.php', 'method' => 'POST'],
    '/api/driver/update' => ['file' => __DIR__ . '/../driver/update.php', 'method' => 'PATCH'],
    '/api/driver/get' => ['file' => __DIR__ . '/../driver/get.php', 'method' => 'GET'],
    '/api/driver/export' => ['file' => __DIR__ . '/../driver/export.php', 'method' => 'GET'],
    '/api/driver/profile-image' => ['file' => __DIR__ . '/../driver/profile-image.php', 'method' => 'GET'],
    '/api/driver/health-check-document' => ['file' => __DIR__ . '/../driver/health-check-document.php', 'method' => 'GET'],
    '/api/driver/document' => ['file' => __DIR__ . '/../driver/document.php', 'method' => 'GET'],
    '/api/download/employee_profile' => ['file' => __DIR__ . '/../driver/profile-image.php', 'method' => 'GET'],
    '/api/download/employee_healthcheckup' => ['file' => __DIR__ . '/../driver/health-check-document.php', 'method' => 'GET'],
    '/api/download/employee_drivinglicense' => ['file' => __DIR__ . '/../driver/driving-license-document.php', 'method' => 'GET'],
    '/api/download/employee_criminalrecord' => ['file' => __DIR__ . '/../driver/criminal-record-document.php', 'method' => 'GET'],
    '/api/download/employee_idcard' => ['file' => __DIR__ . '/../driver/id-card-document.php', 'method' => 'GET'],
    '/api/driver-support/driver' => ['file' => __DIR__ . '/../driver-support/driver.php', 'method' => 'GET'],
    '/api/driver-support/vehicle' => ['file' => __DIR__ . '/../driver-support/vehicle.php', 'method' => 'GET'],
    '/api/driver-support/vehicles' => ['file' => __DIR__ . '/../driver-support/vehicles.php', 'method' => 'GET'],
    '/api/vehicle/read' => ['file' => __DIR__ . '/../vehicle/read.php', 'method' => 'GET'],
    '/api/vehicle/search' => ['file' => __DIR__ . '/../vehicle/read.php', 'method' => 'GET'],
    '/api/vehicle/filters' => ['file' => __DIR__ . '/../vehicle/filters.php', 'method' => 'GET'],
    '/api/vehicle/get' => ['file' => __DIR__ . '/../vehicle/get.php', 'method' => 'GET'],
    '/api/vehicle/customers' => ['file' => __DIR__ . '/../vehicle/customers.php', 'method' => 'GET'],
    '/api/vehicle/document' => ['file' => __DIR__ . '/../vehicle/document.php', 'method' => 'GET'],
    '/api/vehicle/update' => ['file' => __DIR__ . '/../vehicle/update.php', 'method' => 'ANY'],
    '/api/vehicle/create' => ['file' => __DIR__ . '/../vehicle/create.php', 'method' => 'POST'],
    '/api/vehicle/delete' => ['file' => __DIR__ . '/../vehicle/delete.php', 'method' => 'DELETE'],
    '/api/vehicle/export' => ['file' => __DIR__ . '/../vehicle/export.php', 'method' => 'POST'],
    '/api/booking/customers' => ['file' => __DIR__ . '/../booking/customers.php', 'method' => 'GET'],
    '/api/op-access/users' => ['file' => __DIR__ . '/../op-access/users.php', 'method' => 'GET'],
    '/api/op-access/user' => ['file' => __DIR__ . '/../op-access/user.php', 'method' => 'PUT'],

    // Existing paths remain available for callers during migration.
    '/account/profile.php' => ['file' => __DIR__ . '/../account/profile.php', 'method' => 'GET'],
    '/account/logout.php' => ['file' => __DIR__ . '/../account/logout.php', 'method' => 'POST'],
    '/auth/challenge.php' => ['file' => __DIR__ . '/../auth/challenge.php', 'method' => 'POST'],
    '/auth/microsoft-profile-exchange.php' => ['file' => __DIR__ . '/../auth/microsoft-profile-exchange.php', 'method' => 'POST'],
    '/auth/microsoft-login.php' => ['file' => __DIR__ . '/../auth/microsoft-login.php', 'method' => 'POST'],
    '/driver/read.php' => ['file' => __DIR__ . '/../driver/read.php', 'method' => 'GET'],
    '/driver/search.php' => ['file' => __DIR__ . '/../driver/read.php', 'method' => 'GET'],
    '/driver/get.php' => ['file' => __DIR__ . '/../driver/get.php', 'method' => 'GET'],
    '/driver/export.php' => ['file' => __DIR__ . '/../driver/export.php', 'method' => 'GET'],
    '/driver/profile-image.php' => ['file' => __DIR__ . '/../driver/profile-image.php', 'method' => 'GET'],
    '/driver/health-check-document.php' => ['file' => __DIR__ . '/../driver/health-check-document.php', 'method' => 'GET'],
    '/driver-support/driver.php' => ['file' => __DIR__ . '/../driver-support/driver.php', 'method' => 'GET'],
    '/driver-support/vehicle.php' => ['file' => __DIR__ . '/../driver-support/vehicle.php', 'method' => 'GET'],
    '/driver-support/vehicles.php' => ['file' => __DIR__ . '/../driver-support/vehicles.php', 'method' => 'GET'],
    '/vehicle/read.php' => ['file' => __DIR__ . '/../vehicle/read.php', 'method' => 'GET'],
    '/vehicle/search.php' => ['file' => __DIR__ . '/../vehicle/read.php', 'method' => 'GET'],
    '/vehicle/filters.php' => ['file' => __DIR__ . '/../vehicle/filters.php', 'method' => 'GET'],

    // Empty out-of-scope legacy placeholder; retain its current path while its consumers are unconfirmed.
    '/download/incident_report.php' => ['file' => __DIR__ . '/../download/incident_report.php', 'method' => 'ANY'],
];
