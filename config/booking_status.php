<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * Booking system status API ("สถานะจัดรถ", docs/arrange-status-api.md).
 * Server-to-server only: the token stays in the Backend .env and never reaches the browser.
 */
final class BookingStatusConfig
{
    /** The address changes when the booking system goes live, so any HTTPS address in .env is accepted. */
    public static function getBaseUrl(): string
    {
        $url = $_ENV['BOOKING_STATUS_API_BASE_URL'] ?? '';
        $parts = is_string($url) && preg_match('/[\x00-\x20\x7f\\\\]/', $url) !== 1 ? parse_url($url) : false;
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Invalid or missing configuration: BOOKING_STATUS_API_BASE_URL.');
        }

        return $url;
    }

    public static function getToken(): string
    {
        $token = $_ENV['BOOKING_STATUS_TOKEN'] ?? '';
        if (!is_string($token) || preg_match('/\A[\x21-\x7e]+\z/', $token) !== 1) {
            throw new InvalidArgumentException('Invalid or missing configuration: BOOKING_STATUS_TOKEN.');
        }

        return $token;
    }
}
