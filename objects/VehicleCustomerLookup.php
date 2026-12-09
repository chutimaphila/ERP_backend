<?php

declare(strict_types=1);

/** Batch customer short-name lookup for Vehicle Information without altering Driver behavior. */
final class VehicleCustomerLookup
{
    private const BATCH_SIZE = 500;
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    /** @param list<string> $codes @return array<string, ?string> */
    public function shortNames(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, static function ($code): bool {
            return is_string($code) && trim($code) !== '';
        })));
        $result = [];
        foreach (array_chunk($codes, self::BATCH_SIZE) as $batch) {
            $placeholders = [];
            foreach ($batch as $index => $_code) {
                $placeholders[] = ':code' . $index;
            }
            $statement = $this->connection->prepare(
                'SELECT CODE, SHORT_NAME FROM customer_data WHERE CODE IN (' . implode(',', $placeholders) . ')'
            );
            foreach ($batch as $index => $code) {
                $statement->bindValue(':code' . $index, $code, PDO::PARAM_STR);
            }
            $statement->execute();
            $groups = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $code = (string) ($row['CODE'] ?? '');
                $groups[$code][] = $row['SHORT_NAME'] === null ? null : (string) $row['SHORT_NAME'];
            }
            foreach ($batch as $code) {
                $values = $groups[$code] ?? [];
                $first = $values[0] ?? null;
                foreach ($values as $value) {
                    if ($value !== $first) {
                        $first = null;
                        break;
                    }
                }
                $result[$code] = $first;
            }
        }
        return $result;
    }
}
