<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/driver_files.php';
require_once __DIR__ . '/DriverFileRequest.php';
require_once __DIR__ . '/DriverFileResponseSender.php';
require_once __DIR__ . '/ErpFileClient.php';
require_once __DIR__ . '/Driver.php';

/** Shared pipeline for the fixed, on-demand employee file endpoints. */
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
        $route = null;

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            DriverFileHttpError::send(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.');
        }

        try {
            $query = $_GET;
            $rawQuery = is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : '';
            $referenceLookup = 'stored_value';
            if ($kind === 'document') {
                $documentRequest = DriverFileRequest::employeeDocument($query, $rawQuery);
                $identifier = $documentRequest['employeeCode'];
                $route = self::route($documentRequest['type']);
                $referenceLookup = 'employee_code';
            } elseif (in_array($kind, ['criminalrecord', 'drivinglicense', 'idcard'], true)) {
                $parameterName = match ($kind) {
                    'criminalrecord' => 'criminalrecord_file',
                    'drivinglicense' => 'drivinglicense',
                    'idcard' => 'idcard',
                };
                $identifier = DriverFileRequest::databaseReference($query, $rawQuery, $parameterName);
                $route = self::route($kind);
            } else {
                $parameterName = $kind === 'profile' ? 'profile' : 'healthcheck_file';
                if (array_key_exists($parameterName, $query)) {
                    $identifier = DriverFileRequest::databaseReference($query, $rawQuery, $parameterName);
                } else {
                    $identifier = DriverFileRequest::code($query, $rawQuery, ['code']);
                    $referenceLookup = 'code';
                }
                $route = self::route($kind);
            }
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
                $reference = $referenceResolver($route['reference_method'], $identifier);
            } else {
                require_once __DIR__ . '/../config/erp_database.php';
                $driver = new Driver(Database::connect('kpattgroup_admin'));
                $reference = match ($referenceLookup) {
                    'stored_value' => $driver->getDocumentReferenceByStoredValue($route['reference_method'], $identifier),
                    'employee_code' => $driver->getDocumentReferenceByEmployeeCode($identifier, $route['reference_method']),
                    'code' => match ($route['reference_method']) {
                        'healthcheck' => $driver->getHealthCheckFileReferenceByCode($identifier),
                        'profile' => $driver->getProfileImageFileReferenceByCode($identifier),
                        default => throw new LogicException('Unsupported legacy driver file route.'),
                    },
                    default => throw new LogicException('Unsupported employee file lookup.'),
                };
            }

            if ($reference === null) {
                DriverFileHttpError::send(404, 'FILE_NOT_FOUND', 'Requested file was not found.');
            }

            $client = $clientFactory !== null
                ? $clientFactory($route['reference_method'])
                : new ErpFileClient(null, ErpApiConfig::getBaseUrl());
            $file = match ($route['reference_method']) {
                'healthcheck' => $client->healthCheckDocument($reference),
                'profile' => $client->profileImage($reference),
                'criminalrecord' => $client->criminalRecordDocument($reference),
                'drivinglicense' => $client->drivingLicenseDocument($reference),
                'idcard' => $client->idCardDocument($reference),
                default => throw new LogicException('Unsupported employee file route.'),
            };

            DriverFileResponseSender::send($file);
        } catch (DriverFileReferenceAmbiguousException) {
            DriverFileHttpError::send(409, 'DRIVER_REFERENCE_AMBIGUOUS', 'Driver file reference is ambiguous.');
        } catch (ErpFileException $exception) {
            if ($exception->reason() === 'file_not_found') {
                DriverFileHttpError::send(404, 'FILE_NOT_FOUND', 'Requested file was not found.');
            }
            $diagnostic = $exception->reason();
            if ($exception->upstreamStatus() !== null) {
                $diagnostic .= '; upstream_http=' . $exception->upstreamStatus();
            }
            if ($exception->upstreamContentType() !== null) {
                $diagnostic .= '; upstream_content_type=' . $exception->upstreamContentType();
            }
            if ($exception->transportErrorCode() !== null) {
                $diagnostic .= '; curl_errno=' . $exception->transportErrorCode();
            }
            error_log('[Driver File API] upstream operation failed (' . $diagnostic . ').');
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
            'criminalrecord' => ['reference_method' => 'criminalrecord'],
            'drivinglicense' => ['reference_method' => 'drivinglicense'],
            'idcard' => ['reference_method' => 'idcard'],
            default => throw new InvalidArgumentException('Unknown driver file operation.'),
        };
    }

    public static function isLoopbackAddress(string $address): bool
    {
        return in_array($address, ['127.0.0.1', '::1'], true);
    }
}
