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

    /** Return one unambiguous customer mapping, or null for missing/duplicate codes. */
    public function detail(string $code): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT CODE, SHORT_NAME, FULL_NAME FROM customer_data WHERE CODE = :code LIMIT 2'
        );
        $statement->bindValue(':code', $code, PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            return null;
        }

        return [
            'CODE' => (string) $rows[0]['CODE'],
            'SHORT_NAME' => $rows[0]['SHORT_NAME'] === null ? null : (string) $rows[0]['SHORT_NAME'],
            'FULL_NAME' => $rows[0]['FULL_NAME'] === null ? null : (string) $rows[0]['FULL_NAME'],
        ];
    }

    /**
     * Return only unique, usable customer codes for lookup forms.
     * @param list<int>|null $onlyIds restrict to these customer_data.ID values (null = all)
     */
    public function uniqueCustomers(?array $onlyIds = null): array
    {
        if ($onlyIds === []) {
            return [];
        }
        $sql = 'SELECT c.CODE, c.SHORT_NAME, c.FULL_NAME FROM customer_data c ' .
            'INNER JOIN (' .
                "SELECT CODE FROM customer_data WHERE CODE IS NOT NULL AND TRIM(CODE) <> '' " .
                'GROUP BY CODE HAVING COUNT(*) = 1' .
            ') unique_customer ON unique_customer.CODE = c.CODE';
        if ($onlyIds === null) {
            $statement = $this->connection->query($sql . ' ORDER BY c.CODE');
        } else {
            $statement = $this->connection->prepare(
                $sql . ' WHERE c.ID IN (' . implode(',', array_fill(0, count($onlyIds), '?')) . ') ORDER BY c.CODE'
            );
            $statement->execute(array_values($onlyIds));
        }
        $customers = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $customers[] = [
                'CODE' => (string) $row['CODE'],
                'SHORT_NAME' => $row['SHORT_NAME'] === null ? null : (string) $row['SHORT_NAME'],
                'FULL_NAME' => $row['FULL_NAME'] === null ? null : (string) $row['FULL_NAME'],
            ];
        }
        return $customers;
    }
}
