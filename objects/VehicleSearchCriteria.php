<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleInformationRepository.php';

/** Validated, shared request criteria for the Vehicle read/search alias. */
final class VehicleSearchCriteria
{
    /** @return array{filters: array<string, string>, page: int, limit: int} */
    public static function fromQuery(array $query): array
    {
        $keyword = trim(self::stringValue($query, 'keyword', ''));
        if (mb_strlen($keyword, 'UTF-8') > 100) {
            throw new InvalidArgumentException('Keyword must not exceed 100 characters.');
        }
        $customer = self::stringValue($query, 'customer', VehicleInformationRepository::ALL_FILTER);
        if ($customer !== VehicleInformationRepository::ALL_FILTER &&
            ($customer === '' || mb_strlen($customer, 'UTF-8') > 5)) {
            throw new InvalidArgumentException('Customer filter is invalid.');
        }
        $gps = self::stringValue($query, 'gps', VehicleInformationRepository::ALL_FILTER);
        if ($gps !== VehicleInformationRepository::ALL_FILTER && $gps !== VehicleInformationRepository::MISSING_GPS_FILTER &&
            ($gps === '' || mb_strlen($gps, 'UTF-8') > 50)) {
            throw new InvalidArgumentException('GPS filter is invalid.');
        }
        $taxStatus = self::stringValue($query, 'tax_status', VehicleInformationRepository::ALL_FILTER);
        if (!in_array($taxStatus, ['ALL', 'MISSING', 'EXPIRED', '1_WEEK', '30_DAYS', 'VALID'], true)) {
            throw new InvalidArgumentException('Tax status filter is invalid.');
        }
        $owner = self::stringValue($query, 'owner', VehicleInformationRepository::ALL_FILTER);
        if (!in_array($owner, ['ALL', 'COMPANY', 'OTHER'], true)) {
            throw new InvalidArgumentException('Owner filter is invalid.');
        }
        $pageInput = self::stringValue($query, 'page', '1');
        $limitInput = self::stringValue($query, 'limit', '50');
        if (preg_match('/\A[0-9]+\z/', $pageInput) !== 1 || (int) $pageInput < 1 ||
            preg_match('/\A[0-9]+\z/', $limitInput) !== 1 || (int) $limitInput < 1) {
            throw new InvalidArgumentException('Page and limit must be positive integers.');
        }
        $page = (int) $pageInput;
        $limit = min((int) $limitInput, 1000);
        if ($page > intdiv(PHP_INT_MAX, $limit) + 1) {
            throw new InvalidArgumentException('Pagination value is too large.');
        }
        return [
            'filters' => ['keyword' => $keyword, 'customer' => $customer, 'gps' => $gps, 'tax_status' => $taxStatus, 'owner' => $owner],
            'page' => $page,
            'limit' => $limit,
        ];
    }

    private static function stringValue(array $query, string $name, string $default): string
    {
        $value = $query[$name] ?? $default;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid request parameter.');
        }
        return $value;
    }
}
