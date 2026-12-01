<?php

declare(strict_types=1);

/** Strict request parser for the dedicated employee file endpoints. */
final class DriverFileRequest
{
    public static function code(array $query, string $rawQuery): string
    {
        $parts = explode('&', $rawQuery);
        if (count($parts) !== 1 || !str_contains($parts[0], '=')) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        [$rawName] = explode('=', $parts[0], 2);
        if ($rawName !== 'code' || array_keys($query) !== ['code'] || !is_string($query['code'])) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        $code = trim($query['code']);
        if ($code === '' || strlen($code) > 64 || preg_match('/\A[a-zA-Z0-9\-_]+\z/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid driver code.');
        }

        return $code;
    }
}
