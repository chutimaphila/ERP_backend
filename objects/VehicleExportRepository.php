<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleInformationRepository.php';
require_once __DIR__ . '/VehicleExportPolicy.php';

/** Read-only, bounded-memory CSV export for the approved Vehicle fields. */
final class VehicleExportRepository
{
    private const BATCH_SIZE = 500;
    private PDO $vehicleConnection;
    private VehicleInformationRepository $information;
    private VehicleCustomerLookup $customerLookup;

    public function __construct(PDO $vehicleConnection, PDO $customerConnection)
    {
        $this->vehicleConnection = $vehicleConnection;
        $this->information = new VehicleInformationRepository($vehicleConnection, $customerConnection);
        $this->customerLookup = new VehicleCustomerLookup($customerConnection);
    }

    /** Write a complete UTF-8/BOM CSV to a caller-provided stream. */
    public function writeCsv($stream, array $request, ?DateTimeImmutable $today = null): int
    {
        if (!is_resource($stream) || !isset($request['scope'], $request['columns']) ||
            !in_array($request['scope'], ['SELECTED', 'FILTERED', 'ALL'], true)) {
            throw new InvalidArgumentException('Export request is invalid.');
        }
        $approvedColumns = VehicleExportPolicy::columns();
        $columns = $request['columns'];
        if (!is_array($columns) || $columns === []) {
            throw new InvalidArgumentException('Export columns are invalid.');
        }
        foreach ($columns as $column) {
            if (!is_string($column) || !array_key_exists($column, $approvedColumns)) {
                throw new InvalidArgumentException('Export column is invalid.');
            }
        }
        if (fwrite($stream, "\xEF\xBB\xBF") === false ||
            fputcsv($stream, array_map(static function (string $column) use ($approvedColumns): string {
                return $approvedColumns[$column];
            }, $columns), ',', '"', '') === false) {
            throw new RuntimeException('Unable to write CSV output.');
        }

        $scope = $request['scope'];
        $ids = $scope === 'SELECTED' ? ($request['ids'] ?? []) : [];
        if ($scope === 'SELECTED' && (!is_array($ids) || $ids === [])) {
            throw new InvalidArgumentException('Selected vehicle IDs are required.');
        }
        $filters = $scope === 'FILTERED' ? ($request['filters'] ?? []) : [
            'keyword' => '', 'customer' => 'ALL', 'gps' => 'ALL', 'tax_status' => 'ALL', 'owner' => 'ALL',
        ];
        if (!is_array($filters)) {
            throw new InvalidArgumentException('Export filters are invalid.');
        }
        $today = ($today ?? VehicleExpiryPolicy::today())->setTimezone(new DateTimeZone(VehicleExpiryPolicy::TIMEZONE));
        list($where, $parameters) = $this->information->whereForFilters($filters, $today);
        if ($scope === 'ALL') {
            $where = 'WHERE 1 = 1';
            $parameters = [];
        } elseif ($scope === 'SELECTED') {
            $placeholders = [];
            $parameters = [];
            foreach (array_values(array_unique($ids)) as $index => $id) {
                if (!is_int($id) || $id < 1) {
                    throw new InvalidArgumentException('Vehicle IDs must be positive integers.');
                }
                $placeholder = ':selected_id_' . $index;
                $placeholders[] = $placeholder;
                $parameters[$placeholder] = $id;
            }
            $where = 'WHERE v.ID IN (' . implode(', ', $placeholders) . ')';
        }

        $lastId = 0;
        $rowCount = 0;
        while (true) {
            $sql = 'SELECT v.ID, v.VH_CODE, v.VH_TYPE, v.VH_REGIS_PLATE, v.VH_REGIS_PROVINCE, ' .
                VehicleExpiryPolicy::sqlNormalizedDate() . ' AS TAX_EXP_DATE, v.ACT_EXP_DATE, v.INRC_EXP_DATE, ' .
                "NULLIF(TRIM(v.VH_GPS), '') AS VH_GPS, v.OWNER_NAME, v.DRIVER_NAME, v.M_CUSTOMER, v.UDATE " .
                'FROM kpattgroup_admin.vehicles_data v ' . $where .
                ' AND v.ID > :export_after_id ORDER BY v.ID ASC LIMIT :export_batch_size';
            $statement = $this->vehicleConnection->prepare($sql);
            foreach ($parameters as $name => $value) {
                $statement->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $statement->bindValue(':export_after_id', $lastId, PDO::PARAM_INT);
            $statement->bindValue(':export_batch_size', self::BATCH_SIZE, PDO::PARAM_INT);
            $statement->execute();
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            $customerCodes = [];
            foreach ($rows as $row) {
                if (is_string($row['M_CUSTOMER'] ?? null)) {
                    $customerCodes[] = $row['M_CUSTOMER'];
                }
            }
            $customerNames = $this->customerLookup->shortNames($customerCodes);
            foreach ($rows as $row) {
                $lastId = (int) $row['ID'];
                $customerCode = is_string($row['M_CUSTOMER'] ?? null) ? $row['M_CUSTOMER'] : '';
                $values = [
                    'VH_CODE' => $row['VH_CODE'] ?? null,
                    'VH_TYPE' => $row['VH_TYPE'] ?? null,
                    'VH_REGIS_PLATE' => $row['VH_REGIS_PLATE'] ?? null,
                    'VH_REGIS_PROVINCE' => $row['VH_REGIS_PROVINCE'] ?? null,
                    'TAX_EXP_DATE' => VehicleExpiryPolicy::normalizeDate($row['TAX_EXP_DATE'] ?? null),
                    'ACT_EXP_DATE' => VehicleExpiryPolicy::normalizeDate($row['ACT_EXP_DATE'] ?? null),
                    'INRC_EXP_DATE' => VehicleExpiryPolicy::normalizeDate($row['INRC_EXP_DATE'] ?? null),
                    'VH_GPS' => $row['VH_GPS'] ?? null,
                    'OWNER_NAME' => $row['OWNER_NAME'] ?? null,
                    'DRIVER_NAME' => $row['DRIVER_NAME'] ?? null,
                    'CUSTOMER_SHORT_NAME' => $customerCode === '' ? null : ($customerNames[$customerCode] ?? null),
                    'UDATE' => $row['UDATE'] ?? null,
                ];
                $csvRow = [];
                foreach ($columns as $column) {
                    $csvRow[] = VehicleExportPolicy::csvValue($values[$column]);
                }
                if (fputcsv($stream, $csvRow, ',', '"', '') === false) {
                    throw new RuntimeException('Unable to write CSV output.');
                }
                $rowCount++;
            }
            if (count($rows) < self::BATCH_SIZE) {
                break;
            }
        }
        return $rowCount;
    }
}
