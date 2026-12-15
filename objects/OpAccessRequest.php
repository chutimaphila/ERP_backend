<?php

declare(strict_types=1);

/** Validates the body of a "replace this Operation user's factory access" request. */
final class OpAccessRequest
{
    public const MAX_CUSTOMERS = 500;

    /** @return array{user_id: int, customer_ids: list<int>} */
    public static function fromJson(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data !== [] && array_values($data) === $data)) {
            throw new InvalidArgumentException('Request body must be a JSON object.');
        }
        if (array_diff(array_keys($data), ['user_id', 'customer_ids']) !== []) {
            throw new InvalidArgumentException('Unknown request field.');
        }
        $userId = $data['user_id'] ?? null;
        $ids = $data['customer_ids'] ?? null;
        if (!is_int($userId) || $userId < 1) {
            throw new InvalidArgumentException('user_id must be a positive integer.');
        }
        if (!is_array($ids) || count($ids) > self::MAX_CUSTOMERS) {
            throw new InvalidArgumentException('customer_ids must be a list of at most ' . self::MAX_CUSTOMERS . ' ids.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('customer_ids must contain positive integers only.');
            }
        }
        return ['user_id' => $userId, 'customer_ids' => array_values(array_unique($ids))];
    }
}
