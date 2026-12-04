<?php

declare(strict_types=1);

/** Resolves public request paths through the fixed API route allowlist. */
final class ApiRouteDispatcher
{
    private static function startsWith(string $value, string $prefix): bool
    {
        return $prefix === '' || strncmp($value, $prefix, strlen($prefix)) === 0;
    }
    /**
     * @param array<string, array{file: string, method: string}> $routes
     * @return array{path: string, route: array{file: string, method: string}}|null
     */
    public static function resolve(
        string $requestUri,
        array $routes,
        string $deploymentPrefix = '',
        bool $canonicalApiOnly = false
    ): ?array {
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return null;
        }

        $prefix = rtrim($deploymentPrefix, '/');
        if ($prefix !== '' && !self::startsWith($prefix, '/')) {
            return null;
        }

        if ($prefix !== '' && ($path === $prefix . '/api' || self::startsWith($path, $prefix . '/api/'))) {
            $path = substr($path, strlen($prefix));
        }

        if ($canonicalApiOnly && !self::startsWith($path, '/api/')) {
            return null;
        }

        $route = $routes[$path] ?? null;
        if (!is_array($route) || !is_string($route['file'] ?? null) || !is_string($route['method'] ?? null)) {
            return null;
        }

        return ['path' => $path, 'route' => $route];
    }

    /**
     * Dispatches only a fixed allowlisted PHP file and leaves request globals untouched.
     * Endpoint files remain responsible for method, CORS, authentication and response contracts.
     *
     * @param array<string, array{file: string, method: string}> $routes
     */
    public static function dispatch(
        string $requestUri,
        array $routes,
        string $deploymentPrefix = '',
        bool $canonicalApiOnly = false
    ): void {
        $resolved = self::resolve($requestUri, $routes, $deploymentPrefix, $canonicalApiOnly);
        if ($resolved === null) {
            self::notFound();
        }

        $backendRoot = realpath(__DIR__ . '/..');
        $endpointFile = realpath($resolved['route']['file']);
        if (
            $backendRoot === false ||
            $endpointFile === false ||
            !self::startsWith($endpointFile, $backendRoot . DIRECTORY_SEPARATOR) ||
            !is_file($endpointFile)
        ) {
            self::notFound();
        }

        try {
            require $endpointFile;
        } catch (Throwable $exception) {
            error_log('[API Dispatcher] Endpoint dispatch failed (' . get_class($exception) . ').');
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                echo '{"status":"error","message":"Internal server error."}';
            }
        }

        exit;
    }

    private static function notFound(): void
    {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo '{"status":"error","message":"Not found."}';
        exit;
    }
}
