<?php

declare(strict_types=1);

/** Validate the public vehicle lookup query without changing plate semantics. */
final class VehicleInspectionRequest
{
    public const MAX_PLATE_CHARACTERS = 50;
    public const MAX_KEYWORD_CHARACTERS = 50;
    public const DEFAULT_SEARCH_LIMIT = 1000;
    public const MAX_SEARCH_LIMIT = 1000;

    /**
     * @param array<string, mixed> $query
     * @throws InvalidArgumentException
     */
    public static function registrationPlate(array $query, string $rawQuery): string
    {
        $plateKeyCount = 0;
        foreach (preg_split('/[&;]/', $rawQuery) ?: [] as $part) {
            if ($part === '') {
                continue;
            }
            $rawKey = explode('=', $part, 2)[0];
            if (urldecode($rawKey) === 'plate') {
                $plateKeyCount++;
            }
        }
        if ($plateKeyCount > 1) {
            throw new InvalidArgumentException('Plate must be provided once.');
        }

        $value = $query['plate'] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Plate must be a string.');
        }
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('Plate contains invalid characters.');
        }

        $plate = trim($value);
        if ($plate === '') {
            throw new InvalidArgumentException('Plate is required.');
        }
        if (mb_strlen($plate, 'UTF-8') > self::MAX_PLATE_CHARACTERS) {
            throw new InvalidArgumentException('Plate is too long.');
        }

        return $plate;
    }

    /** Invoke the trusted repository callback with an already validated plate. */
    public static function lookup(string $plate, callable $findByPlate): ?array
    {
        $result = $findByPlate($plate);
        if ($result !== null && !is_array($result)) {
            throw new UnexpectedValueException('Vehicle lookup returned an invalid result.');
        }
        return $result;
    }

    /** @param array<string,mixed> $query @return array{keyword:string,page:int,limit:int,offset:int} */
    public static function vehicleSearch(array $query, string $rawQuery): array
    {
        foreach (['keyword', 'page', 'limit'] as $key) {
            if (self::queryKeyCount($rawQuery, $key) > 1) {
                throw new InvalidArgumentException('Duplicate search parameter.');
            }
        }
        $value = $query['keyword'] ?? null;
        if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('Keyword must be a valid UTF-8 string.');
        }
        $keyword = trim($value);
        if ($keyword === '' || mb_strlen($keyword, 'UTF-8') > self::MAX_KEYWORD_CHARACTERS) {
            throw new InvalidArgumentException('Keyword is required and must not exceed 50 characters.');
        }
        $page = self::positiveInteger($query['page'] ?? '1', 'Page');
        $limit = self::positiveInteger($query['limit'] ?? (string) self::DEFAULT_SEARCH_LIMIT, 'Limit');
        $limit = min($limit, self::MAX_SEARCH_LIMIT);
        if ($page - 1 > intdiv(PHP_INT_MAX, $limit)) {
            throw new InvalidArgumentException('Pagination value is too large.');
        }
        $offset = ($page - 1) * $limit;
        if ($offset > PHP_INT_MAX - $limit) {
            throw new InvalidArgumentException('Pagination value is too large.');
        }
        return ['keyword' => $keyword, 'page' => $page, 'limit' => $limit, 'offset' => $offset];
    }

    private static function queryKeyCount(string $rawQuery, string $wanted): int
    {
        $count = 0;
        foreach (preg_split('/[&;]/', $rawQuery) ?: [] as $part) {
            if ($part !== '' && urldecode(explode('=', $part, 2)[0]) === $wanted) {
                $count++;
            }
        }
        return $count;
    }

    private static function positiveInteger(mixed $value, string $label): int
    {
        if (!is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1 || (float) $value > PHP_INT_MAX || (int) $value < 1) {
            throw new InvalidArgumentException($label . ' must be a positive integer.');
        }
        return (int) $value;
    }
}
