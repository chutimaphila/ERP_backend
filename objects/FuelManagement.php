<?php

declare(strict_types=1);

/**
 * "จัดการน้ำมัน" (HR & GA, 2026-12-24): the fuel fills drivers save in the K-PATT Driver app (receipt number and card
 * included), every change made afterwards, confirming a fill with its petrol station, and the fuel cards. Everything is stored in KPN DRIVER (partner API §3.14); here: request validation and the fields the page needs.
 * The card PIN is never asked for or stored.
 */
final class FuelManagement
{
    public const MAX_BODY_BYTES = 4096;
    private const MAX_RANGE_DAYS = 93;
    private const EDITED_FIELDS = ['filledAt', 'odometer', 'liters', 'amount', 'billNo', 'card', 'station'];

    /**
     * ?from=Y-m-d&to=Y-m-d, at most 93 days
     *
     * @param array<string, mixed> $get
     * @return array{from: string, to: string}
     */
    public static function listQuery(array $get): array
    {
        $query = ['from' => self::day($get['from'] ?? null), 'to' => self::day($get['to'] ?? null)];
        $days = (new DateTimeImmutable($query['from']))->diff(new DateTimeImmutable($query['to']));
        if ($days->invert === 1 || $days->days >= self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('Invalid date range.');
        }

        return $query;
    }

    /**
     * Confirms a fill. A page older than 2026-12-28 sends no station / odometer: both stay as they are.
     *
     * @param mixed $body
     * @return array{id: int, billNo: string, cardId: int, station?: string, odometer?: int}
     */
    public static function billRequest($body): array
    {
        $confirms = is_array($body) && (array_key_exists('station', $body) || array_key_exists('odometer', $body));
        self::fields($body, array_merge(['id', 'billNo', 'cardId'], $confirms ? ['station', 'odometer'] : []));
        $bill = ['id' => self::id($body['id']), 'billNo' => self::text($body['billNo'], 30, true), 'cardId' => self::id($body['cardId'])];

        return $confirms ? $bill + ['station' => self::text($body['station'], 50, true), 'odometer' => self::id($body['odometer'])] : $bill;
    }

    /**
     * @param mixed $body id null = a new card
     * @return array<string, mixed>
     */
    public static function cardRequest($body): array
    {
        self::fields($body, ['id', 'name', 'number', 'issuedOn', 'expiresOn', 'amount', 'note']);
        $name = self::text($body['name'], 20, true);
        $number = self::text($body['number'], 30, true);
        $amount = $body['amount'];
        if (preg_match('/\A[A-Za-z0-9 -]{1,20}\z/', $name) !== 1 || preg_match('/\A[0-9][0-9 -]{3,28}[0-9]\z/', $number) !== 1
            || (!is_int($amount) && !is_float($amount)) || $amount < 0 || $amount > 9999999.99) {
            throw new InvalidArgumentException('Invalid card.');
        }
        $issued = self::day($body['issuedOn']);
        $expires = self::day($body['expiresOn']);
        if ($expires <= $issued) {
            throw new InvalidArgumentException('Invalid card dates.');
        }
        $card = ['name' => $name, 'number' => $number, 'issuedOn' => $issued, 'expiresOn' => $expires, 'amount' => $amount, 'note' => self::text($body['note'], 200, false)];

        return $body['id'] === null ? $card : ['id' => self::id($body['id'])] + $card;
    }

    /**
     * KPN DRIVER's records → the fields the page shows.
     *
     * @param mixed $data
     * @return list<array<string, mixed>>
     */
    public static function records($data): array
    {
        if (!is_array($data) || !isset($data['records']) || !is_array($data['records'])) {
            throw new UnexpectedValueException('Invalid fuel answer.');
        }

        return array_values(array_map([self::class, 'record'], $data['records']));
    }

    /**
     * @param mixed $row
     * @return array<string, mixed>
     */
    public static function record($row): array
    {
        if (!is_array($row) || !is_int($row['id'] ?? null) || !is_string($row['filledAt'] ?? null)) {
            throw new UnexpectedValueException('Invalid fuel record.');
        }
        $driver = is_array($row['driver'] ?? null) ? $row['driver'] : [];
        $card = is_array($row['card'] ?? null) ? $row['card'] : null;

        return [
            'id' => $row['id'],
            'filledAt' => $row['filledAt'],
            'savedAt' => $row['savedAt'] ?? null,
            'company' => $row['company'] ?? null,
            'busNo' => $row['busNo'] ?? null,
            'plate' => $row['plate'] ?? null,
            'driver' => ['name' => $driver['name'] ?? null, 'employeeCode' => $driver['employeeCode'] ?? null],
            'odometer' => $row['odometer'] ?? null,
            'previousOdometer' => $row['previousOdometer'] ?? null,
            'liters' => $row['liters'] ?? null,
            'amount' => $row['amount'] ?? null,
            'billNo' => $row['billNo'] ?? null,
            'card' => $card === null ? null : ['id' => $card['id'] ?? null, 'name' => $card['name'] ?? null],
            'station' => $row['station'] ?? null,
            'billedBy' => $row['billedBy'] ?? null,
            'billedAt' => $row['billedAt'] ?? null,
            'edits' => array_values(array_filter(array_map([self::class, 'edit'], is_array($row['edits'] ?? null) ? $row['edits'] : []))),
        ];
    }

    /**
     * One change by the driver or the office: who, when, and each field before → after. Unreadable = left out (null).
     *
     * @param mixed $edit
     * @return array<string, mixed>|null
     */
    private static function edit($edit): ?array
    {
        if (!is_array($edit) || !is_string($edit['at'] ?? null) || !is_array($edit['changes'] ?? null)) {
            return null;
        }
        $changes = [];
        foreach ($edit['changes'] as $change) {
            if (is_array($change) && in_array($change['field'] ?? null, self::EDITED_FIELDS, true)
                && is_scalar($change['from'] ?? null) && is_scalar($change['to'] ?? null)) {
                $changes[] = ['field' => $change['field'], 'from' => $change['from'], 'to' => $change['to']];
            }
        }
        $by = is_array($edit['by'] ?? null) ? $edit['by'] : [];

        return ['at' => $edit['at'], 'by' => ['name' => $by['name'] ?? null, 'employeeCode' => $by['employeeCode'] ?? null, 'office' => ($by['office'] ?? false) === true], 'changes' => $changes];
    }

    /**
     * @param mixed $data
     * @return list<array<string, mixed>>
     */
    public static function cards($data): array
    {
        if (!is_array($data) || !isset($data['cards']) || !is_array($data['cards'])) {
            throw new UnexpectedValueException('Invalid card answer.');
        }
        $cards = [];
        foreach ($data['cards'] as $card) {
            if (!is_array($card) || !is_int($card['id'] ?? null) || !is_string($card['name'] ?? null)) {
                throw new UnexpectedValueException('Invalid card.');
            }
            $cards[] = array_intersect_key($card, array_flip(['id', 'name', 'number', 'issuedOn', 'expiresOn', 'amount', 'note', 'usedThisMonth', 'fillsThisMonth']));
        }

        return $cards;
    }

    /**
     * What to answer when KPN DRIVER refuses: [HTTP status, code].
     *
     * @param array{status: int, data: array} $answer
     * @return array{0: int, 1: string}
     */
    public static function refusal(array $answer): array
    {
        $codes = [
            'not_found' => [404, 'FUEL_NOT_FOUND'],
            'unknown_card' => [404, 'FUEL_CARD_NOT_FOUND'],
            'duplicate_name' => [409, 'FUEL_CARD_NAME_TAKEN'],
            'duplicate' => [409, 'FUEL_DUPLICATE'],
            'odometer_too_low' => [422, 'FUEL_ODOMETER_TOO_LOW'],
            'odometer_too_high' => [422, 'FUEL_ODOMETER_TOO_HIGH'],
        ];
        $message = $answer['data']['message'] ?? null;
        if (is_string($message) && isset($codes[$message])) {
            return $codes[$message];
        }
        if ($answer['status'] === 422) {
            return [422, 'INVALID_REQUEST'];
        }
        throw new UnexpectedValueException('Unexpected fuel answer.'); // e.g. an older KPN DRIVER without /fuel
    }

    /**
     * @param mixed $body
     * @param list<string> $names
     */
    private static function fields($body, array $names): void
    {
        if (!is_array($body) || array_diff($names, array_keys($body)) !== [] || array_diff(array_keys($body), $names) !== []) {
            throw new InvalidArgumentException('Invalid request body.');
        }
    }

    /** @param mixed $value */
    private static function id($value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new InvalidArgumentException('Invalid id.');
        }

        return $value;
    }

    /** @param mixed $value */
    private static function day($value): string
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Invalid date.');
        }

        return $value;
    }

    /** @param mixed $value */
    private static function text($value, int $max, bool $required): ?string
    {
        if ($value === null && !$required) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid text.');
        }
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value));
        if (mb_strlen($value) > $max || ($required && $value === '')) {
            throw new InvalidArgumentException('Invalid text.');
        }

        return $value === '' ? null : $value;
    }
}
