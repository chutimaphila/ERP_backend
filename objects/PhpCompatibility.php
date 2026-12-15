<?php

declare(strict_types=1);

/** Small PHP 7.4-compatible equivalents for helpers introduced in PHP 8+. */
final class PhpCompatibility
{
    public static function startsWith(string $value, string $prefix): bool
    {
        return $prefix === '' || strncmp($value, $prefix, strlen($prefix)) === 0;
    }

    public static function endsWith(string $value, string $suffix): bool
    {
        if ($suffix === '') {
            return true;
        }

        $suffixLength = strlen($suffix);
        return strlen($value) >= $suffixLength && substr($value, -$suffixLength) === $suffix;
    }

    public static function contains(string $value, string $needle): bool
    {
        return $needle === '' || strpos($value, $needle) !== false;
    }

    public static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }
}
