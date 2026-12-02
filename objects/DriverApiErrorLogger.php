<?php

declare(strict_types=1);

/** Log only allowlisted operation labels and exception types for Driver API failures. */
final class DriverApiErrorLogger
{
    private const OPERATIONS = ['search', 'get', 'export', 'vehicle'];

    public static function logFailure(string $operation, Throwable $exception): void
    {
        $safeOperation = in_array($operation, self::OPERATIONS, true) ? $operation : 'unknown';
        error_log(sprintf(
            '[Driver API Error] operation=%s exception=%s',
            $safeOperation,
            get_class($exception)
        ));
    }
}
