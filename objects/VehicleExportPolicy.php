<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleSearchCriteria.php';

/** Request allowlist and CSV projection for the approved Vehicle export. */
final class VehicleExportPolicy
{
    private const COLUMNS = [
        'VH_CODE' => 'เบอร์รถ',
        'VH_TYPE' => 'ประเภทรถ',
        'VH_REGIS_PLATE' => 'ทะเบียนรถ',
        'VH_REGIS_PROVINCE' => 'จังหวัดทะเบียน',
        'TAX_EXP_DATE' => 'วันสิ้นอายุป้ายทะเบียนภาษี',
        'ACT_EXP_DATE' => 'วันหมดอายุ พ.ร.บ.',
        'INRC_EXP_DATE' => 'วันหมดอายุประกัน',
        'VH_GPS' => 'GPS',
        'OWNER_NAME' => 'เจ้าของรถ',
        'DRIVER_NAME' => 'ผู้ขับรถ',
        'CUSTOMER_SHORT_NAME' => 'บริษัทที่วิ่งงาน',
        'UDATE' => 'อัปเดตล่าสุด',
    ];

    public static function columns(): array
    {
        return self::COLUMNS;
    }

    /** @return array{scope: string, columns: array<int, string>, ids: array<int, int>, filters: array<string, string>} */
    public static function fromJson(string $json): array
    {
        $request = json_decode($json, true);
        if (!is_array($request) || json_last_error() !== JSON_ERROR_NONE || array_values($request) === $request) {
            throw new InvalidArgumentException('Invalid export request.');
        }
        $allowedKeys = ['scope', 'columns', 'ids', 'filters', 'page', 'limit'];
        if (array_diff(array_keys($request), $allowedKeys) !== []) {
            throw new InvalidArgumentException('Unsupported export parameter.');
        }
        $scope = $request['scope'] ?? null;
        if (!is_string($scope) || !in_array($scope, ['SELECTED', 'FILTERED', 'ALL'], true)) {
            throw new InvalidArgumentException('Export scope is invalid.');
        }

        $requestedColumns = array_key_exists('columns', $request)
            ? $request['columns']
            : array_keys(self::COLUMNS);
        if (!is_array($requestedColumns) || $requestedColumns === []) {
            throw new InvalidArgumentException('Select at least one export column.');
        }
        foreach ($requestedColumns as $column) {
            if (!is_string($column) || !array_key_exists($column, self::COLUMNS)) {
                throw new InvalidArgumentException('Export column is invalid.');
            }
        }
        $requestedColumns = array_values(array_unique($requestedColumns));
        $columns = array_values(array_filter(array_keys(self::COLUMNS), static function (string $column) use ($requestedColumns): bool {
            return in_array($column, $requestedColumns, true);
        }));

        $ids = [];
        if ($scope === 'SELECTED') {
            if (!isset($request['ids']) || !is_array($request['ids']) || $request['ids'] === []) {
                throw new InvalidArgumentException('Selected vehicle IDs are required.');
            }
            foreach ($request['ids'] as $id) {
                if (is_int($id)) {
                    $parsed = $id;
                } elseif (is_string($id) && preg_match('/\\A[0-9]+\\z/', $id) === 1) {
                    $digits = ltrim($id, '0');
                    $maximum = (string) PHP_INT_MAX;
                    if ($digits === '' || strlen($digits) > strlen($maximum) ||
                        (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
                        throw new InvalidArgumentException('Vehicle IDs must be positive integers.');
                    }
                    $parsed = (int) $digits;
                } else {
                    throw new InvalidArgumentException('Vehicle IDs must be positive integers.');
                }
                if ($parsed < 1) {
                    throw new InvalidArgumentException('Vehicle IDs must be positive integers.');
                }
                $ids[$parsed] = $parsed;
            }
            $ids = array_values($ids);
        } elseif (array_key_exists('ids', $request)) {
            throw new InvalidArgumentException('Vehicle IDs are only supported for SELECTED scope.');
        }

        $filters = ['keyword' => '', 'customer' => 'ALL', 'gps' => 'ALL', 'tax_status' => 'ALL', 'owner' => 'ALL'];
        if ($scope === 'FILTERED') {
            $filterInput = $request['filters'] ?? [];
            if (!is_array($filterInput)) {
                throw new InvalidArgumentException('Export filters are invalid.');
            }
            $criteria = VehicleSearchCriteria::fromQuery($filterInput);
            $filters = $criteria['filters'];
        } elseif (isset($request['filters']) && !is_array($request['filters'])) {
            throw new InvalidArgumentException('Export filters are invalid.');
        }

        return ['scope' => $scope, 'columns' => $columns, 'ids' => $ids, 'filters' => $filters];
    }

    /** Convert a selected CSV value to safe spreadsheet text. */
    public static function csvValue($value): string
    {
        $text = $value === null ? '' : (string) $value;
        if (preg_match('/^[\\s\\x00-\\x1F]*[=+\\-@]/u', $text) === 1) {
            return "'" . $text;
        }
        return $text;
    }
}
