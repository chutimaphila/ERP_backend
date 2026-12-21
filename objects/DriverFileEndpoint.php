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
        ?callable $clientFactory = null,
        bool $companyEmployees = false
    ): void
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
                if ($kind === 'criminalrecord') {
                    $parameterName = 'criminalrecord_file';
                } elseif ($kind === 'drivinglicense') {
                    $parameterName = 'drivinglicense';
                } elseif ($kind === 'idcard') {
                    $parameterName = 'idcard';
                } else {
                    throw new InvalidArgumentException('Unknown driver file operation.');
                }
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
        } catch (InvalidArgumentException $compatException) {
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
        requireDriverFileAccess($route['reference_method']);
        if ($companyEmployees) {
            // Company employee files also need the employee registry permission.
            requireDriverPermission(Permission::EMPLOYEE_READ, true);
        }
        // Authorization is done: release the session lock so this user's other requests do not queue.
        session_write_close();

        try {
            if ($referenceResolver !== null) {
                $reference = $referenceResolver($route['reference_method'], $identifier);
            } else {
                require_once __DIR__ . '/../config/erp_database.php';
                $driver = new Driver(Database::connect('kpattgroup_admin'), $companyEmployees);
                if ($referenceLookup === 'stored_value') {
                    $reference = $driver->getDocumentReferenceByStoredValue($route['reference_method'], $identifier);
                } elseif ($referenceLookup === 'employee_code') {
                    $reference = $driver->getDocumentReferenceByEmployeeCode($identifier, $route['reference_method']);
                } elseif ($referenceLookup === 'code' && $route['reference_method'] === 'healthcheck') {
                    $reference = $driver->getHealthCheckFileReferenceByCode($identifier);
                } elseif ($referenceLookup === 'code' && $route['reference_method'] === 'profile') {
                    $reference = $driver->getProfileImageFileReferenceByCode($identifier);
                } elseif ($referenceLookup === 'code') {
                    throw new LogicException('Unsupported legacy driver file route.');
                } else {
                    throw new LogicException('Unsupported employee file lookup.');
                }
            }

            if ($reference === null) {
                DriverFileHttpError::send(404, 'FILE_NOT_FOUND', 'Requested file was not found.');
            }

            $client = $clientFactory !== null
                ? $clientFactory($route['reference_method'])
                : new ErpFileClient(null, ErpApiConfig::getBaseUrl());
            if ($route['reference_method'] === 'healthcheck') {
                $file = $client->healthCheckDocument($reference);
            } elseif ($route['reference_method'] === 'profile') {
                $file = $client->profileImage($reference);
            } elseif ($route['reference_method'] === 'criminalrecord') {
                $file = $client->criminalRecordDocument($reference);
            } elseif ($route['reference_method'] === 'drivinglicense') {
                $file = $client->drivingLicenseDocument($reference);
            } elseif ($route['reference_method'] === 'idcard') {
                $file = $client->idCardDocument($reference);
            } else {
                throw new LogicException('Unsupported employee file route.');
            }

            DriverFileResponseSender::send($file);
        } catch (DriverFileReferenceAmbiguousException $compatException) {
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
        } catch (Throwable $compatException) {
            error_log('[Driver File API] file retrieval failed.');
            DriverFileHttpError::send(500, 'FILE_UNAVAILABLE', 'Requested file is unavailable.');
        }
    }

    private static function route(string $kind): array
    {
        if ($kind === 'healthcheck' || $kind === 'profile' || $kind === 'criminalrecord' ||
            $kind === 'drivinglicense' || $kind === 'idcard') {
            return ['reference_method' => $kind];
        }

        throw new InvalidArgumentException('Unknown driver file operation.');
    }

    public static function isLoopbackAddress(string $address): bool
    {
        return in_array($address, ['127.0.0.1', '::1'], true);
    }
}
