<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/PhpCompatibility.php';

final class SignatureStorageConfig
{
    public static function mode(?array $env = null): string
    {
        $env ??= $_ENV;
        $mode = $env['SIGNATURE_STORAGE_MODE'] ?? 'blob';
        if (!is_string($mode) || !in_array($mode, ['blob', 'dual', 'file_only'], true)) {
            throw new RuntimeException('Signature storage mode is invalid.');
        }
        return $mode;
    }

    public static function path(?array $env = null): string
    {
        $env ??= $_ENV;
        $path = $env['SIGNATURE_STORAGE_PATH'] ?? null;
        if (!is_string($path) || trim($path) === '' || trim($path) !== $path || preg_match('/[\x00-\x1f]/', $path)) {
            throw new RuntimeException('Signature storage is not configured.');
        }
        $absolute = DIRECTORY_SEPARATOR === '\\'
            ? preg_match('/\A(?:[A-Za-z]:[\\\\\/]|\\\\\\\\)/', $path) === 1
            : PhpCompatibility::startsWith($path, '/');
        if (!$absolute) throw new RuntimeException('Signature storage path must be absolute.');
        $normalized = strtolower(str_replace('\\', '/', $path));
        if (strpos($normalized, '/public_html/') !== false || substr($normalized, -12) === '/public_html') {
            throw new RuntimeException('Signature storage must be outside the public web root.');
        }
        return rtrim($path, '/\\');
    }

    public static function dualWriteEnabled(?array $env = null): bool
    {
        $env ??= $_ENV;
        return ($env['SIGNATURE_STORAGE_DUAL_WRITE_ENABLED'] ?? 'false') === 'true';
    }

    public static function fileOnlyEnabled(?array $env = null): bool
    {
        $env ??= $_ENV;
        return ($env['SIGNATURE_STORAGE_FILE_ONLY_ENABLED'] ?? 'false') === 'true';
    }
}
