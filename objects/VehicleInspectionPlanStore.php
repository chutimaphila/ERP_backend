<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleInspectionStore.php';

/**
 * Inspection plan of a round: appointments (date + location + factories) and X/Y progress per factory
 * (docs/vehicle-inspection-scope.md "Plan"). The API speaks customer codes; rows keep customer_data.ID
 * so OP access (user_customer_access, by ID) can join them.
 */
final class VehicleInspectionPlanStore
{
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
     * $allowedCodes: null = every factory; a list = only those factories (Operation users), and appointments
     * without one of them are left out.
     * @return array<string, mixed>
     */
    public function plan(int $roundId, ?array $allowedCodes): array
    {
        $round = $this->db->prepare('SELECT id FROM vi_rounds WHERE id = ?');
        $round->execute([$roundId]);
        if ($round->fetchColumn() === false) {
            throw new VehicleInspectionNotFound('Round not found.');
        }
        $visible = static function (?string $code) use ($allowedCodes): bool {
            return $allowedCodes === null || in_array($code, $allowedCodes, true);
        };

        $rows = $this->db->prepare(
            'SELECT a.id, a.appointment_date, a.location, a.plan_changed, a.updated_at, a.updated_by_name, ' .
            'f.customer_id, f.acknowledged_by_name, f.acknowledged_at FROM vi_appointments a ' .
            'LEFT JOIN vi_appointment_factories f ON f.appointment_id = a.id WHERE a.round_id = ? ORDER BY a.appointment_date, a.id'
        );
        $rows->execute([$roundId]);
        $rows = $rows->fetchAll(PDO::FETCH_ASSOC);
        $customers = $this->customersById(array_column($rows, 'customer_id'));

        $appointments = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!isset($appointments[$id])) {
                $appointments[$id] = [
                    'id' => $id,
                    'date' => $row['appointment_date'],
                    'location' => $row['location'],
                    'planChanged' => (bool) $row['plan_changed'],
                    'updatedAt' => $row['updated_at'],
                    'updatedBy' => $row['updated_by_name'],
                    'factories' => [],
                ];
            }
            $customer = $customers[(int) $row['customer_id']] ?? null;
            if ($row['customer_id'] !== null && $customer !== null && $visible($customer['code'])) {
                $appointments[$id]['factories'][] = $customer + [
                    'acknowledgedBy' => $row['acknowledged_by_name'],
                    'acknowledgedAt' => $row['acknowledged_at'],
                ];
            }
        }
        $appointments = array_values(array_filter($appointments, static function (array $appointment) use ($allowedCodes): bool {
            return $allowedCodes === null || $appointment['factories'] !== [];
        }));

        $planned = [];
        foreach ($appointments as $appointment) {
            foreach ($appointment['factories'] as $factory) {
                $planned[$factory['code']] = $factory;
            }
        }
        // numeric codes become int array keys in PHP: cast back to string wherever keys are read
        $expected = $this->vehicleCounts(array_map('strval', array_keys($planned)));
        $inspected = $this->inspectedCounts($roundId);

        $progress = [];
        foreach ($planned as $code => $factory) {
            $code = (string) $code;
            $progress[] = [
                'code' => $code,
                'shortName' => $factory['shortName'],
                'fullName' => $factory['fullName'],
                'expectedVehicles' => $expected[$code] ?? 0,
                'inspectedVehicles' => $inspected[$code]['inspected'] ?? 0,
                'pendingCorrectionVehicles' => $inspected[$code]['pending'] ?? 0,
            ];
        }
        $outsideCodes = array_values(array_filter(array_map('strval', array_keys($inspected)), static function (string $code) use ($planned, $visible): bool {
            return !isset($planned[$code]) && $visible($code === '' ? null : $code);
        }));
        $names = $this->customersByCode(array_filter($outsideCodes, static function (string $code): bool { return $code !== ''; }));
        $outside = array_map(static function (string $code) use ($inspected, $names): array {
            return [
                'code' => $code === '' ? null : $code,
                'shortName' => $names[$code]['shortName'] ?? null,
                'fullName' => $names[$code]['fullName'] ?? null,
                'inspectedVehicles' => $inspected[$code]['inspected'],
                'pendingCorrectionVehicles' => $inspected[$code]['pending'],
            ];
        }, $outsideCodes);

        return ['roundId' => $roundId, 'appointments' => $appointments, 'progress' => $progress, 'outsidePlan' => $outside];
    }

    public function createAppointment(array $input): int
    {
        $ids = $this->customerIds($input['customerCodes']);
        $this->db->beginTransaction();
        try {
            $round = $this->db->prepare('SELECT id FROM vi_rounds WHERE id = ? FOR UPDATE');
            $round->execute([$input['roundId']]);
            if ($round->fetchColumn() === false) {
                throw new VehicleInspectionNotFound('Round not found.');
            }
            $this->db->prepare('INSERT INTO vi_appointments (round_id, appointment_date, location, created_at) VALUES (?, ?, ?, ?)')
                ->execute([$input['roundId'], $input['date'], $input['location'], self::now()]);
            $id = (int) $this->db->lastInsertId();
            $this->writeFactories($id, $ids);
            $this->db->commit();
            return $id;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /**
     * Any real change marks the appointment "plan changed" and clears every acknowledgement, so the OPs confirm again.
     * @return bool false when nothing changed (acknowledgements kept)
     */
    public function updateAppointment(array $input, array $actor): bool
    {
        $ids = $this->customerIds($input['customerCodes']);
        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare('SELECT appointment_date, location FROM vi_appointments WHERE id = ? FOR UPDATE');
            $current->execute([$input['id']]);
            $row = $current->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                throw new VehicleInspectionNotFound('Appointment not found.');
            }
            $factories = $this->db->prepare('SELECT customer_id FROM vi_appointment_factories WHERE appointment_id = ? ORDER BY customer_id');
            $factories->execute([$input['id']]);
            $currentIds = array_map('intval', $factories->fetchAll(PDO::FETCH_COLUMN));
            $newIds = $ids;
            sort($newIds);
            if ($row['appointment_date'] === $input['date'] && $row['location'] === $input['location'] && $currentIds === $newIds) {
                $this->db->commit();
                return false;
            }
            $this->db->prepare(
                'UPDATE vi_appointments SET appointment_date = ?, location = ?, plan_changed = 1, updated_at = ?, updated_by_name = ? WHERE id = ?'
            )->execute([$input['date'], $input['location'], self::now(), $actor['name'], $input['id']]);
            $this->db->prepare('DELETE FROM vi_appointment_factories WHERE appointment_id = ?')->execute([$input['id']]);
            $this->writeFactories($input['id'], $ids);
            $this->db->commit();
            return true;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    public function deleteAppointment(int $id): void
    {
        $statement = $this->db->prepare('DELETE FROM vi_appointments WHERE id = ?');
        $statement->execute([$id]);
        if ($statement->rowCount() === 0) {
            throw new VehicleInspectionNotFound('Appointment not found.');
        }
    }

    /**
     * Appointments of open rounds that involve the caller's factories (null = every factory), oldest date first.
     * pendingCount = appointments where one of those factories is not acknowledged yet (the menu badge).
     * @return array{pendingCount:int, appointments:list<array<string, mixed>>}
     */
    public function notices(?array $customerIds): array
    {
        if ($customerIds === []) {
            return ['pendingCount' => 0, 'appointments' => []];
        }
        $scope = $customerIds === null ? '' : ' AND f.customer_id IN (' . self::marks($customerIds) . ')';
        $statement = $this->db->prepare(
            'SELECT a.id, a.round_id, r.year, r.round_no, r.month, a.appointment_date, a.location, a.plan_changed, ' .
            'f.customer_id, f.acknowledged_by_name, f.acknowledged_at FROM vi_appointments a ' .
            'JOIN vi_rounds r ON r.id = a.round_id JOIN vi_appointment_factories f ON f.appointment_id = a.id ' .
            "WHERE r.status = 'open'" . $scope . ' ORDER BY a.appointment_date, a.id, f.customer_id'
        );
        $statement->execute(array_values($customerIds ?? []));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $customers = $this->customersById(array_column($rows, 'customer_id'));
        $appointments = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!isset($appointments[$id])) {
                $appointments[$id] = [
                    'id' => $id,
                    'roundId' => (int) $row['round_id'],
                    'year' => (int) $row['year'],
                    'roundNumber' => (int) $row['round_no'],
                    'month' => (int) $row['month'],
                    'date' => $row['appointment_date'],
                    'location' => $row['location'],
                    'planChanged' => (bool) $row['plan_changed'],
                    'pending' => false,
                    'factories' => [],
                ];
            }
            $customer = $customers[(int) $row['customer_id']] ?? ['customerId' => (int) $row['customer_id'], 'code' => null, 'shortName' => null, 'fullName' => null];
            $appointments[$id]['factories'][] = $customer + [
                'acknowledgedBy' => $row['acknowledged_by_name'],
                'acknowledgedAt' => $row['acknowledged_at'],
            ];
            if ($row['acknowledged_at'] === null) {
                $appointments[$id]['pending'] = true;
            }
        }
        $appointments = array_values($appointments);
        $pending = count(array_filter($appointments, static function (array $appointment): bool { return $appointment['pending']; }));
        return ['pendingCount' => $pending, 'appointments' => $appointments];
    }

    /**
     * Marks the caller's not-yet-acknowledged factories of one appointment. Once every factory of the appointment
     * is acknowledged, the "plan changed" mark is cleared.
     */
    public function acknowledge(int $appointmentId, ?array $customerIds, array $actor): void
    {
        if ($customerIds === []) {
            throw new VehicleInspectionNotFound('Appointment not found.');
        }
        $scope = $customerIds === null ? '' : ' AND customer_id IN (' . self::marks($customerIds) . ')';
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM vi_appointments WHERE id = ? FOR UPDATE');
            $lock->execute([$appointmentId]);
            $mine = $this->db->prepare('SELECT COUNT(*) FROM vi_appointment_factories WHERE appointment_id = ?' . $scope);
            $mine->execute(array_merge([$appointmentId], $customerIds ?? []));
            if ($lock->fetchColumn() === false || (int) $mine->fetchColumn() === 0) {
                throw new VehicleInspectionNotFound('Appointment not found.');
            }
            $this->db->prepare(
                'UPDATE vi_appointment_factories SET acknowledged_by_user_id = ?, acknowledged_by_name = ?, acknowledged_at = ? ' .
                'WHERE appointment_id = ? AND acknowledged_at IS NULL' . $scope
            )->execute(array_merge([$actor['id'], $actor['name'], self::now(), $appointmentId], $customerIds ?? []));
            $this->db->prepare(
                'UPDATE vi_appointments SET plan_changed = 0 WHERE id = ? AND NOT EXISTS ' .
                '(SELECT 1 FROM vi_appointment_factories WHERE appointment_id = ? AND acknowledged_at IS NULL)'
            )->execute([$appointmentId, $appointmentId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    private function writeFactories(int $appointmentId, array $customerIds): void
    {
        $insert = $this->db->prepare('INSERT INTO vi_appointment_factories (appointment_id, customer_id) VALUES (?, ?)');
        foreach ($customerIds as $customerId) {
            $insert->execute([$appointmentId, $customerId]);
        }
    }

    /** @return list<int> customer_data.ID per code; unknown codes are a 400 */
    private function customerIds(array $codes): array
    {
        $statement = $this->customerDb->prepare('SELECT ID, CODE FROM customer_data WHERE CODE IN (' . self::marks($codes) . ')');
        $statement->execute($codes);
        $byCode = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byCode[(string) $row['CODE']][] = (int) $row['ID'];
        }
        $ids = [];
        foreach ($codes as $code) {
            if (count($byCode[$code] ?? []) !== 1) {
                throw new InvalidArgumentException('Unknown factory: ' . $code);
            }
            $ids[] = $byCode[$code][0];
        }
        return $ids;
    }

    /** @return array<int, array{customerId:int, code:string, shortName:?string, fullName:?string}> */
    private function customersById(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, static function ($id): bool { return $id !== null; }))));
        if ($ids === []) {
            return [];
        }
        $statement = $this->customerDb->prepare('SELECT ID, CODE, SHORT_NAME, FULL_NAME FROM customer_data WHERE ID IN (' . self::marks($ids) . ')');
        $statement->execute($ids);
        $customers = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $customers[(int) $row['ID']] = [
                'customerId' => (int) $row['ID'],
                'code' => trim((string) $row['CODE']),
                'shortName' => $row['SHORT_NAME'],
                'fullName' => $row['FULL_NAME'],
            ];
        }
        return $customers;
    }

    /** @return array<string, array{shortName:?string, fullName:?string}> */
    private function customersByCode(array $codes): array
    {
        $codes = array_values($codes);
        if ($codes === []) {
            return [];
        }
        $statement = $this->customerDb->prepare('SELECT CODE, SHORT_NAME, FULL_NAME FROM customer_data WHERE CODE IN (' . self::marks($codes) . ')');
        $statement->execute($codes);
        $names = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(string) $row['CODE']] = ['shortName' => $row['SHORT_NAME'], 'fullName' => $row['FULL_NAME']];
        }
        return $names;
    }

    /** @return array<string, int> vehicles per customer code (vehicles_data has no active flag: every row counts) */
    private function vehicleCounts(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $statement = $this->vehicleDb->prepare(
            'SELECT TRIM(M_CUSTOMER) AS code, COUNT(*) AS total FROM vehicles_data WHERE TRIM(M_CUSTOMER) IN (' . self::marks($codes) . ') GROUP BY TRIM(M_CUSTOMER)'
        );
        $statement->execute(array_values($codes));
        $counts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['code']] = (int) $row['total'];
        }
        return $counts;
    }

    /** @return array<string, array{inspected:int, pending:int}> by the latest entry per vehicle; '' = no factory */
    private function inspectedCounts(int $roundId): array
    {
        $statement = $this->db->prepare(
            'SELECT COALESCE(i.customer_code, \'\') AS code, COUNT(*) AS inspected, SUM(i.status = \'PENDING_CORRECTION\') AS pending ' .
            'FROM (' . VehicleInspectionStore::latestEntrySql() . ') i WHERE i.round_id = ? GROUP BY COALESCE(i.customer_code, \'\')'
        );
        $statement->execute([$roundId]);
        $counts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['code']] = ['inspected' => (int) $row['inspected'], 'pending' => (int) $row['pending']];
        }
        return $counts;
    }

    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
