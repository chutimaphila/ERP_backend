<?php

declare(strict_types=1);

/** Strict request parser for the dedicated employee file endpoints. */
final class DriverFileRequest
{
    /** @param list<string> $allowedParameterNames */
    public static function code(array $query, string $rawQuery, array $allowedParameterNames = ['code']): string
    {
        $parts = explode('&', $rawQuery);
        if (count($parts) !== 1 || !str_contains($parts[0], '=')) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        [$rawName] = explode('=', $parts[0], 2);
        if (!in_array($rawName, $allowedParameterNames, true) ||
            array_keys($query) !== [$rawName] ||
            !is_string($query[$rawName])) {
            throw new InvalidArgumentException('Invalid request parameters.');
        }

        $code = trim($query[$rawName]);
        if ($code === '' || strlen($code) > 64 || preg_match('/\A[a-zA-Z0-9\-_]+\z/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid driver code.');
        }

        return $code;
    }
}
