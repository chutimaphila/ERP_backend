<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/driver_files.php';
require_once __DIR__ . '/DriverFileRequest.php';
require_once __DIR__ . '/DriverFileResponseSender.php';
require_once __DIR__ . '/ErpFileClient.php';
require_once __DIR__ . '/Driver.php';

/** Shared pipeline for the two fixed, on-demand employee file endpoints. */
final class DriverFileEndpoint
{
    /** Optional resolver/client factory are internal seams for synthetic integration tests only. */
    public static function dispatch(
        string $kind,
        ?callable $referenceResolver = null,
        ?callable $clientFactory = null
    ): never
    {
        $configuration = DriverFileConfig::fromEnvironment();
        $route = self::route($kind);

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            DriverFileHttpError::send(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.');
        }

        try {
            $code = DriverFileRequest::code(
                $_GET,
                is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : '',
                $kind === 'profile' ? ['code', 'profile'] : ['code', 'healthcheck_file']
            );
        } catch (InvalidArgumentException) {
            DriverFileHttpError::send(400, 'INVALID_REQUEST', 'Invalid driver code or request parameters.');
        }

        if (!$configuration->isEnabledLocally() && !$configuration->isEnabledInProduction()) {
            DriverFileHttpError::send(503, 'FILE_INTEGRATION_UNAVAILABLE', 'Driver file access is unavailable.');
        }

        if ($configuration->isEnabledLocally() &&
            !self::isLoopbackAddress(is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '')) {
            DriverFileHttpError::send(403, 'LOCAL_ACCESS_ONLY', 'Driver file access is unavailable.');
        }

        require_once __DIR__ . '/../middleware/require_driver_file_access.php';
        requireDriverFileAccess();

        try {
            if ($referenceResolver !== null) {
                $reference = $referenceResolver($route['reference_method'], $code);
            } else {
                require_once __DIR__ . '/../config/erp_database.php';
                $driver = new Driver(Database::connect('kpattgroup_admin'));
                $reference = $route['reference_method'] === 'healthcheck'
                    ? $driver->getHealthCheckFileReferenceByCode($code)
                    : $driver->getProfileImageFileReferenceByCode($code);
            }

            if ($reference === null) {
                DriverFileHttpError::send(404, 'FILE_NOT_FOUND', 'Requested file was not found.');
            }

            $client = $clientFactory !== null ? $clientFactory($route['reference_method']) : new ErpFileClient();
            $file = $route['reference_method'] === 'healthcheck'
                ? $client->healthCheckDocument($reference)
                : $client->profileImage($reference);

            DriverFileResponseSender::send($file);
        } catch (DriverFileReferenceAmbiguousException) {
            DriverFileHttpError::send(409, 'DRIVER_REFERENCE_AMBIGUOUS', 'Driver file reference is ambiguous.');
        } catch (ErpFileException $exception) {
            if ($exception->reason() === 'file_not_found') {
                DriverFileHttpError::send(404, 'FILE_NOT_FOUND', 'Requested file was not found.');
            }
            error_log('[Driver File API] upstream operation failed.');
            DriverFileHttpError::send(502, 'FILE_UNAVAILABLE', 'Requested file is unavailable.');
        } catch (Throwable) {
            error_log('[Driver File API] file retrieval failed.');
            DriverFileHttpError::send(500, 'FILE_UNAVAILABLE', 'Requested file is unavailable.');
        }
    }

    private static function route(string $kind): array
    {
        return match ($kind) {
            'healthcheck' => ['reference_method' => 'healthcheck'],
            'profile' => ['reference_method' => 'profile'],
            default => throw new InvalidArgumentException('Unknown driver file operation.'),
        };
    }

    public static function isLoopbackAddress(string $address): bool
    {
        return in_array($address, ['127.0.0.1', '::1'], true);
    }
}
