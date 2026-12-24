<?php

declare(strict_types=1);

/**
 * Validates Vehicle Inspection request bodies and derives the inspection status
 * (docs/vehicle-inspection-scope.md). Throws InvalidArgumentException with a client-safe message.
 */
final class VehicleInspectionInput
{
    public const CHECKLIST_SIZE = 32;
    public const FORM_TYPES = ['BUS', 'VAN', 'MINIBUS'];
    private const MAX_TEXT = 2000;
    private const MAX_ADDITIONS = 50;

    /** @param mixed $body @return array{year:int, roundNo:int, month:int, remarks:?string} */
    public static function round($body): array
    {
        $body = self::object($body);
        return [
            'year' => self::intRange($body['year'] ?? null, 2000, 2100, 'year'),
            'roundNo' => self::intRange($body['roundNo'] ?? null, 1, 4, 'roundNo'),
            'month' => self::intRange($body['month'] ?? null, 1, 12, 'month'),
            'remarks' => self::optionalText($body['remarks'] ?? null, 'remarks'),
        ];
    }

    /**
     * Plan body: { year, roundNo, month, vehicleGroup: subcontract|company, title }.
     * @param mixed $body
     * @return array{year:int, roundNo:int, month:int, vehicleGroup:string, title:string}
     */
    public static function plan($body): array
    {
        $body = self::object($body);
        $group = $body['vehicleGroup'] ?? null;
        if (!in_array($group, ['subcontract', 'company'], true)) {
            throw new InvalidArgumentException('vehicleGroup must be subcontract or company.');
        }
        return [
            'year' => self::intRange($body['year'] ?? null, 2000, 2100, 'year'),
            'roundNo' => self::intRange($body['roundNo'] ?? null, 1, 4, 'roundNo'),
            'month' => self::intRange($body['month'] ?? null, 1, 12, 'month'),
            'vehicleGroup' => $group,
            'title' => self::requiredText($body['title'] ?? null, 'title', 255),
            // status of a newly created round; starts closed unless the user switched it on
            'open' => ($body['open'] ?? false) === true,
        ];
    }

    /**
     * Inspection search query (GET): roundId, or dateFrom + dateTo (at most 366 days); optional customerCode,
     * status, firstOnly=1 (no correction entries), findings=1 (failed items, additions, latest correction).
     * @return array{roundId:?int, dateFrom:?string, dateTo:?string, customerCode:?string, status:?string, firstOnly:bool, findings:bool}
     */
    public static function inspectionFilters(array $query): array
    {
        $roundId = ($query['roundId'] ?? '') === '' ? null : self::id($query['roundId'], 'roundId');
        $from = ($query['dateFrom'] ?? '') === '' ? null : self::date($query['dateFrom'], 'dateFrom');
        $to = ($query['dateTo'] ?? '') === '' ? null : self::date($query['dateTo'], 'dateTo');
        $code = $query['customerCode'] ?? '';
        // noCustomer=1: entries whose vehicle had no factory (M_CUSTOMER) when inspected, the "อื่นๆ" history card
        $noCustomer = ($query['noCustomer'] ?? '') === '1';
        if ($noCustomer && is_string($code) && trim($code) !== '') {
            throw new InvalidArgumentException('Send customerCode or noCustomer, not both.');
        }
        if (($from === null) !== ($to === null)
            || ($roundId === null && $from === null && !$noCustomer && (!is_string($code) || trim($code) === ''))) {
            throw new InvalidArgumentException('Send roundId, customerCode, noCustomer, or both dateFrom and dateTo.');
        }
        if ($from !== null && ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 366)) {
            throw new InvalidArgumentException('dateTo must be 0-366 days after dateFrom.');
        }
        if (!is_string($code) || ($code !== '' && preg_match('/\A[^\x00-\x1f]{1,5}\z/u', trim($code)) !== 1)) {
            throw new InvalidArgumentException('Invalid customerCode.');
        }
        $status = $query['status'] ?? '';
        if (!in_array($status, ['', 'PASSED', 'PENDING_CORRECTION'], true)) {
            throw new InvalidArgumentException('Invalid status.');
        }
        return [
            'roundId' => $roundId,
            'dateFrom' => $from,
            'dateTo' => $to,
            'customerCode' => trim($code) === '' ? null : trim($code),
            'noCustomer' => $noCustomer,
            'status' => $status === '' ? null : $status,
            'firstOnly' => ($query['firstOnly'] ?? '') === '1',
            'findings' => ($query['findings'] ?? '') === '1',
        ];
    }

    /** @param mixed $value */
    public static function id($value, string $field = 'id'): int
    {
        return self::intRange($value, 1, 4294967295, $field);
    }

    /**
     * Appointment body: create { planId, date, location, customerCodes } or update { id, ... }.
     * @param mixed $body
     * @return array<string, mixed>
     */
    /** Plan days must fall in the round's month or the month after it. */
    public static function assertRoundWindow(string $date, int $year, int $month): void
    {
        $nextYear = $month === 12 ? $year + 1 : $year;
        $nextMonth = $month === 12 ? 1 : $month + 1;
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = sprintf('%04d-%02d-%s', $nextYear, $nextMonth, date('t', mktime(0, 0, 0, $nextMonth, 1, $nextYear)));
        if ($date < $first || $date > $last) {
            throw new InvalidArgumentException("date must be between {$first} and {$last}.");
        }
    }

    public static function appointment($body, bool $create): array
    {
        $body = self::object($body);
        $codes = $body['customerCodes'] ?? null;
        if (!is_array($codes) || $codes === [] || count($codes) > 100) {
            throw new InvalidArgumentException('customerCodes must list 1-100 factories.');
        }
        $clean = [];
        foreach ($codes as $code) {
            if (!is_string($code) || preg_match('/\A[^\x00-\x1f]{1,5}\z/u', trim($code)) !== 1) {
                throw new InvalidArgumentException('customerCodes contains an invalid code.');
            }
            $clean[trim($code)] = true;
        }
        $input = [
            'date' => self::date($body['date'] ?? null, 'date'),
            'location' => self::requiredText($body['location'] ?? null, 'location', 255),
            'customerCodes' => array_map('strval', array_keys($clean)),
        ];
        return $create
            ? ['planId' => self::id($body['planId'] ?? null, 'planId')] + $input
            : ['id' => self::id($body['id'] ?? null)] + $input;
    }

    /**
     * Upload body: { inspectionId, itemNo | additionId, image: base64 JPEG }. The bytes are checked by the image storage.
     * @param mixed $body
     * @return array{inspectionId:int, itemNo:?int, additionId:?int, bytes:string}
     */
    public static function image($body): array
    {
        $body = self::object($body);
        $hasItem = ($body['itemNo'] ?? null) !== null;
        if ($hasItem === (($body['additionId'] ?? null) !== null)) {
            throw new InvalidArgumentException('Send either itemNo or additionId.');
        }
        $image = $body['image'] ?? null;
        $bytes = is_string($image) ? base64_decode(preg_replace('/\Adata:image\/jpeg;base64,/', '', $image), true) : false;
        if (!is_string($bytes) || $bytes === '') {
            throw new InvalidArgumentException('image must be base64 JPEG data.');
        }
        return [
            'inspectionId' => self::id($body['inspectionId'] ?? null, 'inspectionId'),
            'itemNo' => $hasItem ? self::intRange($body['itemNo'], 1, 32, 'itemNo') : null,
            'additionId' => $hasItem ? null : self::id($body['additionId'], 'additionId'),
            'bytes' => $bytes,
        ];
    }

    /**
     * Body for create (with roundId/vehicleId/parentId) or update (with id).
     * @param mixed $body
     * @return array<string, mixed>
     */
    public static function inspection($body, bool $create): array
    {
        $body = self::object($body);
        $result = $create
            ? [
                'roundId' => self::id($body['roundId'] ?? null, 'roundId'),
                'vehicleId' => self::id($body['vehicleId'] ?? null, 'vehicleId'),
                'parentId' => ($body['parentId'] ?? null) === null ? null : self::id($body['parentId'], 'parentId'),
            ]
            : ['id' => self::id($body['id'] ?? null)];

        $formType = $body['formType'] ?? null;
        if (!is_string($formType) || !in_array($formType, self::FORM_TYPES, true)) {
            throw new InvalidArgumentException('Invalid formType.');
        }
        $mileage = $body['mileage'] ?? null;
        $result['formType'] = $formType;
        $result['mileage'] = $mileage === null || $mileage === '' ? null : self::intRange($mileage, 0, 9999999, 'mileage');
        $result['inspectionDate'] = self::date($body['inspectionDate'] ?? null, 'inspectionDate');
        $result['items'] = self::items($body['items'] ?? null);
        $result['additions'] = self::additions($body['additions'] ?? []);
        $result['remarks'] = self::optionalText($body['remarks'] ?? null, 'remarks');
        $result['status'] = self::status($result['items'], $result['additions']);

        $reinspection = $body['reinspectionDate'] ?? null;
        if ($result['status'] === 'PASSED') {
            $result['reinspectionDate'] = null; // not needed and not kept when everything passed
        } else {
            $result['reinspectionDate'] = self::date($reinspection, 'reinspectionDate');
            if ($result['reinspectionDate'] < $result['inspectionDate']) {
                throw new InvalidArgumentException('reinspectionDate must be on or after inspectionDate.');
            }
        }
        return $result;
    }

    /**
     * New vehicle registration: create { registrationPlate, province?, driverName, drivingLicenseType, formType, mileage,
     * customerCode, customerName, inspectionDate, items (32), remarks? } or update { id, ... }.
     * result is derived from the items.
     * customerName is the "short · full" label the user picked, kept as a snapshot for display.
     * @param mixed $body
     * @return array<string, mixed>
     */
    public static function registration($body, bool $create): array
    {
        $body = self::object($body);
        $formType = $body['formType'] ?? null;
        if (!is_string($formType) || !in_array($formType, self::FORM_TYPES, true)) {
            throw new InvalidArgumentException('Invalid formType.');
        }
        $items = self::items($body['items'] ?? null);
        return ($create ? [] : ['id' => self::id($body['id'] ?? null)]) + [
            'registrationPlate' => self::requiredText($body['registrationPlate'] ?? null, 'registrationPlate', 50),
            'province' => self::optionalText($body['province'] ?? null, 'province', 100),
            'driverName' => self::requiredText($body['driverName'] ?? null, 'driverName', 300),
            'drivingLicenseType' => self::drivingLicenseType($body['drivingLicenseType'] ?? null),
            'formType' => $formType,
            'mileage' => self::intRange($body['mileage'] ?? null, 0, 9999999, 'mileage'),
            'customerCode' => self::requiredText($body['customerCode'] ?? null, 'customerCode', 50),
            'customerName' => self::requiredText($body['customerName'] ?? null, 'customerName', 300),
            'inspectionDate' => self::date($body['inspectionDate'] ?? null, 'inspectionDate'),
            'items' => $items,
            'remarks' => self::optionalText($body['remarks'] ?? null, 'remarks'),
            'result' => self::status($items, []),
        ];
    }

    /** Stored short forms of the Thai driving licence types the registration form offers (2026-12-24). */
    public const DRIVING_LICENSE_TYPES = ['รถยนต์ส่วนบุคคล', 'รถยนต์ส่วนบุคคลตลอดชีพ', 'ท.1', 'ท.2', 'ท.3', 'ท.4', 'ท.5'];

    /** @param mixed $value */
    private static function drivingLicenseType($value): string
    {
        if (!is_string($value) || !in_array($value, self::DRIVING_LICENSE_TYPES, true)) {
            throw new InvalidArgumentException('Invalid drivingLicenseType.');
        }
        return $value;
    }

    /**
     * PASSED only when all 32 items pass and there is no Addition; otherwise PENDING_CORRECTION.
     * @param list<array{result:string}> $items
     */
    public static function status(array $items, array $additions): string
    {
        foreach ($items as $item) {
            if ($item['result'] !== 'PASS') {
                return 'PENDING_CORRECTION';
            }
        }
        return $additions === [] ? 'PASSED' : 'PENDING_CORRECTION';
    }

    /** @param mixed $value @return list<array{itemNo:int, result:string, problemType:?string, description:?string}> */
    private static function items($value): array
    {
        if (!is_array($value) || count($value) !== self::CHECKLIST_SIZE) {
            throw new InvalidArgumentException('items must contain exactly 32 results.');
        }
        $items = [];
        foreach ($value as $raw) {
            $raw = self::object($raw);
            $no = self::intRange($raw['itemNo'] ?? null, 1, self::CHECKLIST_SIZE, 'itemNo');
            if (isset($items[$no])) {
                throw new InvalidArgumentException('Duplicate itemNo.');
            }
            $result = $raw['result'] ?? null;
            if ($result !== 'PASS' && $result !== 'FAIL') {
                throw new InvalidArgumentException('Invalid item result.');
            }
            $problemType = null;
            $description = null;
            if ($result === 'FAIL') {
                // The problem type is no longer asked for (2026-12-24); older clients may still send one.
                $problemType = self::optionalText($raw['problemType'] ?? null, 'problemType', 100);
                $description = self::requiredText($raw['description'] ?? null, 'description', self::MAX_TEXT);
            } else { // PASS keeps no problem type; an optional note (pass remark or correction re-check)
                $description = self::optionalText($raw['description'] ?? null, 'description', self::MAX_TEXT);
            }
            $items[$no] = ['itemNo' => $no, 'result' => $result, 'problemType' => $problemType, 'description' => $description];
        }
        ksort($items);
        return array_values($items);
    }

    /** @param mixed $value @return list<array{id:?int, name:string, description:string}> */
    private static function additions($value): array
    {
        if (!is_array($value) || count($value) > self::MAX_ADDITIONS || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
            throw new InvalidArgumentException('Invalid additions.');
        }
        return array_map(static function ($raw): array {
            $raw = self::object($raw);
            return [
                // id only matters on update: it keeps an existing Addition (and its images)
                'id' => ($raw['id'] ?? null) === null ? null : self::id($raw['id'], 'addition id'),
                'name' => self::requiredText($raw['name'] ?? null, 'addition name', 255),
                'description' => self::requiredText($raw['description'] ?? null, 'addition description', self::MAX_TEXT),
            ];
        }, $value);
    }

    /** @param mixed $value @return array<string, mixed> */
    private static function object($value): array
    {
        if (!is_array($value) || ($value !== [] && array_keys($value) === range(0, count($value) - 1))) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        return $value;
    }

    /** @param mixed $value */
    private static function intRange($value, int $min, int $max, string $field): int
    {
        if (is_string($value) && preg_match('/\A[0-9]{1,10}\z/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        return $value;
    }

    /** @param mixed $value */
    private static function date($value, string $field): string
    {
        if (!is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 2000 || (int) $m[1] > 2100) {
            throw new InvalidArgumentException("Invalid {$field}."); // Gregorian YYYY-MM-DD only
        }
        return $value;
    }

    /** @param mixed $value */
    private static function requiredText($value, string $field, int $max): string
    {
        $text = self::optionalText($value, $field, $max);
        if ($text === null) {
            throw new InvalidArgumentException("{$field} is required.");
        }
        return $text;
    }

    /** @param mixed $value */
    private static function optionalText($value, string $field, int $max = self::MAX_TEXT): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("Invalid {$field}.");
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$field} is too long.");
        }
        return $value === '' ? null : $value;
    }
}
