<?php

declare(strict_types=1);

require_once __DIR__ . '/ErpFileClient.php';

final class DriverFileResponseSender
{
    public static function send(ErpFileResponse $file): never
    {
        $allowedTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
        if (
            !in_array($file->contentType(), $allowedTypes, true) ||
            !preg_match('/\A[a-z0-9][a-z0-9.-]{0,80}\z/', $file->filename()) ||
            !in_array($file->disposition(), ['inline', 'attachment'], true)
        ) {
            throw new LogicException('Validated file response metadata is invalid.');
        }

        http_response_code(200);
        header('Content-Type: ' . $file->contentType());
        header('Content-Disposition: ' . $file->disposition() . '; filename="' . $file->filename() . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($file->body()));
        echo $file->body();
        exit;
    }
}

/** Minimal safe JSON error helper for download endpoints. */
final class DriverFileHttpError
{
    public static function send(int $statusCode, string $code, string $message): never
    {
        header('Cache-Control: private, no-store');
        if (function_exists('sendResponse')) {
            sendResponse($statusCode, 'error', $message, ['code' => $code]);
        }

        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'status' => 'error',
            'message' => $message,
            'data' => ['code' => $code],
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
