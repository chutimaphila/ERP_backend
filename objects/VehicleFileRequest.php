<?php

declare(strict_types=1);

require_once __DIR__ . '/PhpCompatibility.php';

/** Strict parser for ID-based vehicle document requests. */
final class VehicleFileRequest
{
    private const TYPES = ['registration', 'insurance', 'act', 'tax'];

    /** @return array{id:int,type:string} */
    public static function fromQuery(array $query, string $rawQuery): array
    {
        $seen = [];
        $parts = explode('&', $rawQuery);
        if (count($parts) !== 2) {
            throw new InvalidArgumentException('Invalid vehicle document request.');
        }
        foreach ($parts as $part) {
            if ($part === '' || !PhpCompatibility::contains($part, '=')) {
                throw new InvalidArgumentException('Invalid vehicle document request.');
            }
            [$name] = explode('=', $part, 2);
            if (!in_array($name, ['id', 'type'], true) || isset($seen[$name])) {
                throw new InvalidArgumentException('Invalid vehicle document request.');
            }
            $seen[$name] = true;
        }
        if (count($seen) !== 2 || count($query) !== 2 ||
            !array_key_exists('id', $query) || !array_key_exists('type', $query) ||
            !is_string($query['id']) || !is_string($query['type'])) {
            throw new InvalidArgumentException('Invalid vehicle document request.');
        }

        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $query['id']) !== 1) {
            throw new InvalidArgumentException('Invalid vehicle document request.');
        }
        $id = filter_var($query['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($id) || !in_array($query['type'], self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid vehicle document request.');
        }
        return ['id' => $id, 'type' => $query['type']];
    }
}
