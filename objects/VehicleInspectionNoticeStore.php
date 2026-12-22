<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleInspectionStore.php';
require_once __DIR__ . '/CorrectionNoticeMessage.php';

/**
 * Correction notices (vi_correction_notices): raised when an inspection entry is saved, sent to Driver Support,
 * shown to OP. Vehicles (kpattgroup_admin) and customers (kpattgroup_mk) are read-only here.
 */
final class VehicleInspectionNoticeStore
{
    private const OP_LIST_LIMIT = 200;

    /** @var PDO */
    private $db;
    /** @var PDO */
    private $vehicleDb;
    /** @var PDO */
    private $customerDb;

    public function __construct(PDO $db, PDO $vehicleDb, PDO $customerDb)
    {
        $this->db = $db;
        $this->vehicleDb = $vehicleDb;
        $this->customerDb = $customerDb;
    }

    /**
     * Stores the notice of a just-saved entry: a failed result (first inspection or correction) or a correction
     * that passed. A first inspection that passed raises none.
     * @return array{id:int, message:array<string, mixed>}|null
     */
    public function record(int $inspectionId, string $inspectorName): ?array
    {
        $row = $this->one('SELECT * FROM vi_inspections WHERE id = ?', [$inspectionId]);
        if ($row === null) {
            return null;
        }
        $required = $row['status'] === 'PENDING_CORRECTION';
        if (!$required && $row['parent_id'] === null) {
            return null;
        }
        $correctionNo = 1;
        if ($row['parent_id'] !== null) {
            $count = $this->db->prepare(
                'SELECT COUNT(*) FROM vi_inspections WHERE parent_id = ? AND (created_at < ? OR (created_at = ? AND id <= ?))'
            );
            $count->execute([$row['parent_id'], $row['created_at'], $row['created_at'], $inspectionId]);
            $correctionNo = (int) $count->fetchColumn() + 1;
        }
        $round = $this->one('SELECT year, round_no, month FROM vi_rounds WHERE id = ?', [$row['round_id']]);
        $vehicle = $this->vehicleDb->prepare('SELECT VH_CODE, DRIVER_CODE, DRIVER_NAME FROM vehicles_data WHERE ID = ?');
        $vehicle->execute([$row['vehicle_id']]);
        $vehicle = $vehicle->fetch(PDO::FETCH_ASSOC) ?: [];
        $code = $row['customer_code'];
        $customer = ['code' => $code, 'shortName' => null, 'fullName' => null];
        if ($code !== null) {
            $names = $this->customerDb->prepare('SELECT SHORT_NAME, FULL_NAME FROM customer_data WHERE CODE = ?');
            $names->execute([$code]);
            $found = $names->fetch(PDO::FETCH_ASSOC);
            if ($found !== false) {
                $customer['shortName'] = self::text($found['SHORT_NAME']);
                $customer['fullName'] = self::text($found['FULL_NAME']);
            }
        }
        $items = $this->db->prepare("SELECT item_no, problem_type, description FROM vi_inspection_items WHERE inspection_id = ? AND result = 'FAIL' ORDER BY item_no");
        $items->execute([$inspectionId]);
        $additions = $this->db->prepare('SELECT name, description FROM vi_inspection_additions WHERE inspection_id = ? ORDER BY id');
        $additions->execute([$inspectionId]);

        $driver = ['employeeCode' => self::text($vehicle['DRIVER_CODE'] ?? null), 'name' => self::text($vehicle['DRIVER_NAME'] ?? null)];
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'));
        $message = CorrectionNoticeMessage::build([
            'event' => $required ? CorrectionNoticeMessage::REQUIRED : CorrectionNoticeMessage::DONE,
            'messageId' => CorrectionNoticeMessage::uuid(),
            'createdAt' => $now->format('c'),
            'inspectionId' => $inspectionId,
            'plate' => $row['registration_plate'],
            'vehicleCode' => self::text($vehicle['VH_CODE'] ?? null),
            'customer' => $customer,
            'driver' => $driver,
            'round' => ['year' => (int) $round['year'], 'roundNo' => (int) $round['round_no'], 'month' => (int) $round['month']],
            'correctionNo' => $correctionNo,
            'inspectionDate' => $row['inspection_date'],
            'reinspectionDate' => $row['reinspection_date'],
            'items' => array_map(static function (array $item): array {
                return ['itemNo' => (int) $item['item_no'], 'problemType' => $item['problem_type'], 'description' => $item['description']];
            }, $items->fetchAll(PDO::FETCH_ASSOC)),
            'additions' => $additions->fetchAll(PDO::FETCH_ASSOC),
            'inspector' => $inspectorName,
        ]);
        $this->db->prepare(
            'INSERT INTO vi_correction_notices (inspection_id, event, message_id, payload, registration_plate, customer_code, ' .
            "driver_code, driver_name, delivery_status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)"
        )->execute([
            $inspectionId, $message['vehicleInspection']['event'], $message['id'], json_encode($message, JSON_UNESCAPED_UNICODE),
            $row['registration_plate'], $code, $driver['employeeCode'], $driver['name'], $now->format('Y-m-d H:i:s'),
        ]);
        return ['id' => (int) $this->db->lastInsertId(), 'message' => $message];
    }

    /** @param array{status:string, error:?string} $result */
    public function saveDelivery(int $id, array $result): void
    {
        $attempted = in_array($result['status'], ['SENT', 'FAILED'], true);
        $this->db->prepare(
            'UPDATE vi_correction_notices SET delivery_status = ?, delivery_error = ?, delivery_attempts = delivery_attempts + ?, ' .
            'delivered_at = ? WHERE id = ?'
        )->execute([$result['status'], $result['error'], $attempted ? 1 : 0, $result['status'] === 'SENT' ? self::now() : null, $id]);
    }

    /**
     * The stored message of a notice that may be sent again (not yet SENT, and it has a driver).
     * @return array<string, mixed>
     */
    public function resendable(int $id): array
    {
        $row = $this->one('SELECT delivery_status, payload FROM vi_correction_notices WHERE id = ?', [$id]);
        if ($row === null) {
            throw new VehicleInspectionNotFound('Notice not found.');
        }
        if (!in_array($row['delivery_status'], ['PENDING', 'FAILED', 'DISABLED'], true)) {
            throw new VehicleInspectionConflict('This notice cannot be sent again.');
        }
        return json_decode($row['payload'], true);
    }

    /**
     * Delivery state of the notices of one entry, for the inspection detail page. [] before the migration runs.
     * @return list<array<string, mixed>>
     */
    public function forInspection(int $inspectionId): array
    {
        try {
            $statement = $this->db->prepare(
                'SELECT id, event, driver_name, delivery_status, delivery_error, delivered_at, created_at ' .
                'FROM vi_correction_notices WHERE inspection_id = ? ORDER BY id'
            );
            $statement->execute([$inspectionId]);
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1146) {
                return [];
            }
            throw $exception;
        }
        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'event' => $row['event'],
                'driverName' => $row['driver_name'],
                'deliveryStatus' => $row['delivery_status'],
                'deliveryError' => $row['delivery_error'],
                'deliveredAt' => $row['delivered_at'],
                'createdAt' => $row['created_at'],
            ];
        }, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Newest notices of the caller's factories and the count not yet acknowledged.
     * @param list<string>|null $allowedCodes null = every factory
     * @return array{pendingCount:int, notices:list<array<string, mixed>>}
     */
    public function listForOperation(?array $allowedCodes): array
    {
        if ($allowedCodes === []) {
            return ['pendingCount' => 0, 'notices' => []];
        }
        $scope = $allowedCodes === null ? '1 = 1' : 'customer_code IN (' . implode(',', array_fill(0, count($allowedCodes), '?')) . ')';
        $params = array_values($allowedCodes ?? []);
        $count = $this->db->prepare('SELECT COUNT(*) FROM vi_correction_notices WHERE acknowledged_at IS NULL AND ' . $scope);
        $count->execute($params);
        $list = $this->db->prepare(
            'SELECT id, inspection_id, event, payload, registration_plate, customer_code, driver_name, delivery_status, delivered_at, ' .
            'created_at, acknowledged_by_name, acknowledged_at FROM vi_correction_notices WHERE ' . $scope .
            ' ORDER BY created_at DESC, id DESC LIMIT ' . self::OP_LIST_LIMIT
        );
        $list->execute($params);
        return [
            'pendingCount' => (int) $count->fetchColumn(),
            'notices' => array_map(static function (array $row): array {
                $message = json_decode($row['payload'], true);
                return [
                    'id' => (int) $row['id'],
                    'inspectionId' => (int) $row['inspection_id'],
                    'event' => $row['event'],
                    'registrationPlate' => $row['registration_plate'],
                    'vehicleCode' => $message['vehicleInspection']['vehicleCode'] ?? null,
                    'customerCode' => $row['customer_code'],
                    'customerShortName' => $message['vehicleInspection']['company']['shortName'] ?? null,
                    'roundLabel' => $message['vehicleInspection']['round']['label'] ?? null,
                    'body' => $message['body'] ?? [],
                    'inspector' => $message['sender']['fullName'] ?? null,
                    'driverName' => $row['driver_name'],
                    'deliveryStatus' => $row['delivery_status'],
                    'deliveredAt' => $row['delivered_at'],
                    'createdAt' => $row['created_at'],
                    'acknowledgedBy' => $row['acknowledged_by_name'],
                    'acknowledgedAt' => $row['acknowledged_at'],
                ];
            }, $list->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    /**
     * One OP user is enough per notice. Acknowledging twice is not an error.
     * @param list<string>|null $allowedCodes
     * @param array{id:int, name:string} $actor
     */
    public function acknowledge(int $id, ?array $allowedCodes, array $actor): void
    {
        $row = $this->one('SELECT customer_code FROM vi_correction_notices WHERE id = ?', [$id]);
        if ($row === null || ($allowedCodes !== null && !in_array($row['customer_code'], $allowedCodes, true))) {
            throw new VehicleInspectionNotFound('Notice not found.');
        }
        $this->db->prepare(
            'UPDATE vi_correction_notices SET acknowledged_by_user_id = ?, acknowledged_by_name = ?, acknowledged_at = ? ' .
            'WHERE id = ? AND acknowledged_at IS NULL'
        )->execute([$actor['id'], $actor['name'], self::now(), $id]);
    }

    private function one(string $sql, array $params): ?array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param mixed $value */
    private static function text($value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
