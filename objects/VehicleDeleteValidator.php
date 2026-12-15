<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleUpdateValidator.php';

/** Validates the strict JSON contract for deleting one vehicle by ID. */
final class VehicleDeleteValidator
{
    /** Parse one positive integer ID from an object containing only `id`. */
    public static function fromJson(string $json): int
    {
        try {
            $payload = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Request body must contain valid JSON.');
        }

        if (!$payload instanceof stdClass) {
            throw new InvalidArgumentException('Request body must be a JSON object.');
        }
        $properties = get_object_vars($payload);
        if (count($properties) !== 1 || !array_key_exists('id', $properties)) {
            throw new InvalidArgumentException('Request body must contain only id.');
        }

        return VehicleUpdateValidator::parseId($properties['id']);
    }
}
