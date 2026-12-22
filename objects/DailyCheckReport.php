<?php

declare(strict_types=1);

require_once __DIR__ . '/Permission.php';
require_once __DIR__ . '/RoleAuthorizationPolicy.php';

/**
 * "รายงานตรวจรถประจำวัน": the drivers' daily vehicle checks kept by KPN DRIVER (Driver Support), read-only.
 * GET /inspections?company=&date= lists one row per check (only the failed items); GET /inspections/{id} adds every item.
 * KPN DRIVER may give a check a new id when the driver deletes and resends it the same day.
 */
final class DailyCheckReport
{
    /**
     * Maintenance viewers only, the same rule as the frontend menu (owner 2026-12-22: OP does not see it):
     * vehicle_inspection.read, and either vehicle_inspection.write or no vehicle_inspection.acknowledge (OP).
     */
    public static function allowed(RoleAuthorizationPolicy $policy, string $role): bool
    {
        return $policy->allows($role, Permission::VEHICLE_INSPECTION_READ)
            && ($policy->allows($role, Permission::VEHICLE_INSPECTION_WRITE)
                || !$policy->allows($role, Permission::VEHICLE_INSPECTION_ACKNOWLEDGE));
    }

    /** @param mixed $value */
    public static function id($value): int
    {
        if (!is_string($value) || preg_match('/\A[1-9]\d{0,9}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid inspection.');
        }

        return (int) $value;
    }

    /**
     * @param mixed $list `inspections` of GET /inspections
     * @return list<array>
     */
    public static function rows($list): array
    {
        if (!is_array($list)) {
            throw new UnexpectedValueException('Invalid inspection list.');
        }
        $rows = [];
        foreach ($list as $item) {
            if (is_array($item)) {
                $rows[] = self::row($item, false);
            }
        }

        return $rows;
    }

    /** One check with only the fields the page shows; $withItems adds every checklist item (GET /inspections/{id}). */
    public static function row(array $item, bool $withItems): array
    {
        $driver = is_array($item['driver'] ?? null) ? $item['driver'] : [];
        $row = [
            'id' => is_int($item['id'] ?? null) ? $item['id'] : null,
            'busNo' => self::text($item['busNo'] ?? null, 20),
            'plate' => self::text($item['plate'] ?? null, 30),
            'date' => self::text($item['date'] ?? null, 10),
            'submittedAt' => self::text($item['submittedAt'] ?? null, 40),
            'submittedAtThai' => self::text($item['submittedAtThai'] ?? null, 10),
            'driver' => [
                'name' => self::text($driver['name'] ?? null, 100),
                'employeeCode' => self::text($driver['employeeCode'] ?? null, 20),
            ],
            'formVersion' => self::text($item['formVersion'] ?? null, 100),
            'odometer' => is_int($item['odometer'] ?? null) ? $item['odometer'] : null,
            'vehicleType' => self::text($item['vehicleType'] ?? null, 20),
            'licenseType' => self::text($item['licenseType'] ?? null, 10),
            'passed' => ($item['passed'] ?? null) === true,
            'itemCount' => is_int($item['itemCount'] ?? null) ? $item['itemCount'] : null,
            'failedItems' => self::items($item['failedItems'] ?? null, false),
            'addition' => self::text($item['addition'] ?? null, 1000),
        ];
        if ($withItems) {
            $row['items'] = self::items($item['items'] ?? null, true);
        }

        return $row;
    }

    /** @param mixed $list */
    private static function items($list, bool $withPassed): array
    {
        $items = [];
        foreach (is_array($list) ? $list : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = [
                'no' => is_int($item['no'] ?? null) ? $item['no'] : null,
                'name' => self::text($item['name'] ?? null, 200),
                'note' => self::text($item['note'] ?? null, 1000),
            ];
            if ($withPassed) {
                $row['passed'] = ($item['passed'] ?? null) === true;
            }
            $items[] = $row;
        }

        return $items;
    }

    /** @param mixed $value */
    private static function text($value, int $max): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max, 'UTF-8');
    }
}
