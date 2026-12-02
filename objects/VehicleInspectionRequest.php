<?php

declare(strict_types=1);

/** Validate the public vehicle lookup query without changing plate semantics. */
final class VehicleInspectionRequest
{
    public const MAX_PLATE_CHARACTERS = 50;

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
}
