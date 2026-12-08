<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/DriverApiErrorLogger.php';

function driverApiLoggerAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$logPath = tempnam(sys_get_temp_dir(), 'safeop-driver-log-');
if ($logPath === false) throw new RuntimeException('Could not create a temporary log fixture.');
$previousErrorLog = ini_get('error_log');
try {
    ini_set('error_log', $logPath);
    $sensitiveFixture = 'SYNTHETIC-SQL-SECRET-DO-NOT-LOG';
    DriverApiErrorLogger::logFailure('search', new RuntimeException($sensitiveFixture));
    DriverApiErrorLogger::logFailure('untrusted-operation', new RuntimeException($sensitiveFixture));
    $log = file_get_contents($logPath);
    driverApiLoggerAssert(is_string($log), 'Could not read the temporary log fixture.');
    driverApiLoggerAssert(str_contains($log, 'operation=search exception=RuntimeException'), 'Expected sanitized search operation/class fields were not logged.');
    driverApiLoggerAssert(str_contains($log, 'operation=unknown exception=RuntimeException'), 'Unknown operation was not reduced to an allowlisted label.');
    driverApiLoggerAssert(!str_contains($log, $sensitiveFixture), 'Raw exception message was written to logs.');
} finally {
    ini_set('error_log', is_string($previousErrorLog) ? $previousErrorLog : '');
    unlink($logPath);
}

echo "Driver API error logger tests passed.\n";
