<?php

declare(strict_types=1);

require_once __DIR__ . '/GpsVehicleRepository.php';

/**
 * Server-to-server vehicle API for the GPS Admin system (docs/gps-admin-vehicle-api.md).
 * Authenticated only by the X-API-Key header; no session, cookie or CORS.
 */
final class GpsVehicleApi
{
    /** Editable column => [max characters, blank stored as]. DRIVER_CODE is read-only. */
    private const EDITABLE = [
        'VH_CODE' => [15, ''],
        'VH_REGIS_PLATE' => [50, false], // false: may not be blank
        'VH_REGIS_PROVINCE' => [50, ''],
        'DRIVER_NAME' => [100, null],
        'TEL' => [11, ''],
    ];
    private const MAX_BODY = 16384;
    private const MAX_PER_PAGE = 500;

    /**
     * @param array<string, mixed> $server $_SERVER-like map (REQUEST_METHOD, HTTP_X_API_KEY, CONTENT_TYPE)
     * @param array<string, mixed> $query $_GET-like map
     * @param callable(bool $write): GpsVehicleRepository $repositoryFactory
     * @return array{0: int, 1: array<string, mixed>, 2?: array<string, string>} status, body, extra headers
     */
    public static function handle(string $operation, array $server, array $query, string $body, array $env, callable $repositoryFactory): array
    {
        $enabled = strtolower(trim((string) ($env['GPS_ADMIN_API_ENABLED'] ?? ''))) === 'true';
        $key = (string) ($env['GPS_ADMIN_API_KEY'] ?? '');
        if (!$enabled || preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1) {
            return self::error(503, 'GPS Admin API is unavailable.');
        }
        $given = $server['HTTP_X_API_KEY'] ?? null;
        if (!is_string($given) || !hash_equals($key, $given)) {
            return self::error(401, 'Service authentication failed.');
        }

        $method = (string) ($server['REQUEST_METHOD'] ?? '');
        try {
            if ($operation === 'list' && $method === 'GET') {
                $page = self::positiveInt($query['page'] ?? '1', 'page');
                $perPage = self::positiveInt($query['per_page'] ?? '100', 'per_page');
                if ($perPage > self::MAX_PER_PAGE) {
                    throw new GpsVehicleException(400, 'per_page must be at most ' . self::MAX_PER_PAGE . '.');
                }
                $result = $repositoryFactory(false)->page($page, $perPage);
                return [200, ['status' => 'success', 'data' => [
                    'items' => $result['items'], 'page' => $page, 'per_page' => $perPage, 'total' => $result['total'],
                ]]];
            }
            if ($operation === 'vehicle' && $method === 'GET') {
                $row = $repositoryFactory(false)->find(self::positiveInt($query['id'] ?? null, 'id'));
                return $row === null ? self::error(404, 'Vehicle not found.') : [200, ['status' => 'success', 'data' => $row]];
            }
            if ($operation === 'vehicle' && $method === 'PATCH') {
                if (stripos((string) ($server['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
                    return self::error(415, 'Content-Type must be application/json.');
                }
                if (strlen($body) > self::MAX_BODY) {
                    return self::error(413, 'Request body is too large.');
                }
                $request = self::validateUpdate($body);
                $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
                $row = $repositoryFactory(true)->update($request['id'], $request['fields'], $now);
                if ($row === null) {
                    return self::error(404, 'Vehicle not found.');
                }
                // Audit trail for writes made without a user identity: field names only, no values.
                error_log('[GPS Admin API] Vehicle ' . $request['id'] . ' updated: ' . implode(',', array_keys($request['fields'])));
                return [200, ['status' => 'success', 'message' => 'Vehicle updated.', 'data' => $row]];
            }
            return self::error(405, 'Method not allowed.', ['Allow' => $operation === 'list' ? 'GET' : 'GET, PATCH']);
        } catch (GpsVehicleException $exception) {
            return self::error($exception->status(), $exception->getMessage());
        } catch (PDOException $exception) {
            if (strncmp((string) $exception->getCode(), '23', 2) === 0) {
                return self::error(409, 'Update conflicts with an existing database constraint.');
            }
            error_log('[GPS Admin API] Database error (' . $operation . ').');
            return self::error(500, 'Unable to process the vehicle request.');
        } catch (Throwable $exception) {
            error_log('[GPS Admin API] Request failed (' . $operation . '; ' . get_class($exception) . ').');
            return self::error(500, 'Unable to process the vehicle request.');
        }
    }

    /** @return array{id: int, fields: array<string, string|null>} */
    public static function validateUpdate(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data) || array_values($data) === $data) {
            throw new GpsVehicleException(400, 'Body must be a JSON object.');
        }
        $id = $data['ID'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new GpsVehicleException(422, 'ID must be a positive integer.');
        }
        unset($data['ID']);
        if (array_key_exists('DRIVER_CODE', $data)) {
            throw new GpsVehicleException(422, 'DRIVER_CODE is read-only.');
        }

        $fields = [];
        foreach ($data as $name => $value) {
            if (!isset(self::EDITABLE[$name])) {
                throw new GpsVehicleException(422, 'Field ' . $name . ' cannot be updated.');
            }
            [$max, $blank] = self::EDITABLE[$name];
            if ($value !== null && !is_string($value)) {
                throw new GpsVehicleException(422, $name . ' must be a string.');
            }
            $value = trim((string) $value);
            if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new GpsVehicleException(422, $name . ' contains invalid characters.');
            }
            if (mb_strlen($value, 'UTF-8') > $max) {
                throw new GpsVehicleException(422, $name . ' must be at most ' . $max . ' characters.');
            }
            if ($value === '') {
                if ($blank === false) {
                    throw new GpsVehicleException(422, $name . ' is required.');
                }
                $value = $blank;
            }
            $fields[$name] = $value;
        }
        if ($fields === []) {
            throw new GpsVehicleException(422, 'Send at least one field to update.');
        }
        return ['id' => $id, 'fields' => $fields];
    }

    /** Endpoint entry: reads the request globals, answers and exits. */
    public static function dispatch(string $operation, callable $repositoryFactory): void
    {
        $body = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'PATCH') {
            $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        }
        $env = [];
        foreach (['GPS_ADMIN_API_ENABLED', 'GPS_ADMIN_API_KEY'] as $name) {
            $value = $_ENV[$name] ?? getenv($name);
            $env[$name] = is_string($value) ? $value : '';
        }
        $result = self::handle($operation, $_SERVER, $_GET, $body, $env, $repositoryFactory);
        http_response_code($result[0]);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        foreach ($result[2] ?? [] as $name => $value) {
            header($name . ': ' . $value);
        }
        echo json_encode($result[1], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private static function positiveInt($value, string $name): int
    {
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,8}\z/', $value) !== 1) {
            throw new GpsVehicleException(400, $name . ' must be a positive integer.');
        }
        return (int) $value;
    }

    private static function error(int $status, string $message, array $headers = []): array
    {
        return [$status, ['status' => 'error', 'message' => $message], $headers];
    }
}
