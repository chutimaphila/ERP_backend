<?php

declare(strict_types=1);

require_once __DIR__ . '/VehicleInspectionStore.php';

/**
 * New vehicle registrations (docs/vehicle-inspection-scope.md "Registration"): the 32-item check of a
 * vehicle before it is taken on. pending -> accepted | rejected by the inspection team; an accepted one waits for
 * AdminHR to enter it into vehicles_data by hand and mark it received. Only pending ones can be edited or deleted.
 */
final class VehicleInspectionRegistrationStore
{
    public const DECISIONS = ['accepted', 'rejected'];

    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Newest first. $waitingForHr: only accepted ones AdminHR has not received yet.
     * @return list<array<string, mixed>>
     */
    public function list(bool $waitingForHr = false): array
    {
        $where = $waitingForHr ? " WHERE decision = 'accepted' AND hr_received_at IS NULL" : '';
        $rows = $this->db->query('SELECT * FROM vi_registrations' . $where . ' ORDER BY created_at DESC, id DESC LIMIT 500');
        return array_map([self::class, 'summary'], $rows->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        $row = $this->row($id);
        $items = $this->db->prepare('SELECT item_no, result, problem_type, description FROM vi_registration_items WHERE registration_id = ? ORDER BY item_no');
        $items->execute([$id]);
        return self::summary($row) + [
            'remarks' => $row['remarks'],
            'items' => array_map(static function (array $item): array {
                return ['itemNo' => (int) $item['item_no'], 'result' => $item['result'], 'problemType' => $item['problem_type'], 'description' => $item['description']];
            }, $items->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    public function create(array $input, array $actor): int
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT INTO vi_registrations (registration_plate, province, driver_name, driving_license_type, form_type, mileage, customer_code, ' .
                'customer_name, inspection_date, result, remarks, recorded_by_user_id, recorded_by_name, created_at) ' .
                'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $input['registrationPlate'], $input['province'], $input['driverName'], $input['drivingLicenseType'], $input['formType'],
                $input['mileage'], $input['customerCode'], $input['customerName'], $input['inspectionDate'],
                $input['result'], $input['remarks'], $actor['id'], $actor['name'], self::now(),
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->writeItems($id, $input['items']);
            $this->db->commit();
            return $id;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    public function update(array $input, array $actor): void
    {
        $this->db->beginTransaction();
        try {
            $this->assertPending($this->row($input['id'], true));
            $this->db->prepare(
                'UPDATE vi_registrations SET registration_plate = ?, province = ?, driver_name = ?, driving_license_type = ?, form_type = ?, mileage = ?, ' .
                'customer_code = ?, customer_name = ?, inspection_date = ?, result = ?, remarks = ?, updated_at = ?, updated_by_name = ? WHERE id = ?'
            )->execute([
                $input['registrationPlate'], $input['province'], $input['driverName'], $input['drivingLicenseType'], $input['formType'],
                $input['mileage'], $input['customerCode'], $input['customerName'], $input['inspectionDate'],
                $input['result'], $input['remarks'], self::now(), $actor['name'], $input['id'],
            ]);
            $this->db->prepare('DELETE FROM vi_registration_items WHERE registration_id = ?')->execute([$input['id']]);
            $this->writeItems($input['id'], $input['items']);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    public function delete(int $id): void
    {
        $this->db->beginTransaction();
        try {
            $this->assertPending($this->row($id, true));
            $this->db->prepare('DELETE FROM vi_registrations WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /**
     * pending -> accepted | rejected; 409 when already decided. Accepting no longer needs all 32 items passed
     * (2026-12-24): a vehicle with open corrections can still go to AdminHR, its result shows what is left.
     */
    public function decide(int $id, string $decision, array $actor): void
    {
        if (!in_array($decision, self::DECISIONS, true)) {
            throw new InvalidArgumentException('decision must be accepted or rejected.');
        }
        $statement = $this->db->prepare(
            "UPDATE vi_registrations SET decision = ?, decided_by_name = ?, decided_at = ? WHERE id = ? AND decision = 'pending'"
        );
        $statement->execute([$decision, $actor['name'], self::now(), $id]);
        if ($statement->rowCount() === 0) {
            $this->assertPending($this->row($id)); // 404 when missing, 409 when decided
        }
    }

    /** AdminHR marks an accepted registration as entered into the vehicle data; 409 unless accepted and not yet received. */
    public function receive(int $id, array $actor): void
    {
        $statement = $this->db->prepare(
            "UPDATE vi_registrations SET hr_received_by_name = ?, hr_received_at = ? WHERE id = ? AND decision = 'accepted' AND hr_received_at IS NULL"
        );
        $statement->execute([$actor['name'], self::now(), $id]);
        if ($statement->rowCount() === 0) {
            $this->row($id); // 404 when missing
            throw new VehicleInspectionConflict('Only an accepted registration not yet received can be received.');
        }
    }

    private function writeItems(int $id, array $items): void
    {
        $insert = $this->db->prepare('INSERT INTO vi_registration_items (registration_id, item_no, result, problem_type, description) VALUES (?, ?, ?, ?, ?)');
        foreach ($items as $item) {
            $insert->execute([$id, $item['itemNo'], $item['result'], $item['problemType'], $item['description']]);
        }
    }

    /** @return array<string, mixed> */
    private function row(int $id, bool $lock = false): array
    {
        $statement = $this->db->prepare('SELECT * FROM vi_registrations WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new VehicleInspectionNotFound('Registration not found.');
        }
        return $row;
    }

    private function assertPending(array $row): void
    {
        if ($row['decision'] !== 'pending') {
            throw new VehicleInspectionConflict('This registration is already decided.');
        }
    }

    /** @return array<string, mixed> */
    private static function summary(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'registrationPlate' => $row['registration_plate'],
            'province' => $row['province'],
            'driverName' => $row['driver_name'],
            'drivingLicenseType' => $row['driving_license_type'],
            'formType' => $row['form_type'],
            'mileage' => $row['mileage'] === null ? null : (int) $row['mileage'],
            'customerCode' => $row['customer_code'],
            'customerName' => $row['customer_name'],
            'inspectionDate' => $row['inspection_date'],
            'result' => $row['result'],
            'decision' => $row['decision'],
            'decidedBy' => $row['decided_by_name'],
            'decidedAt' => $row['decided_at'],
            'hrReceivedBy' => $row['hr_received_by_name'],
            'hrReceivedAt' => $row['hr_received_at'],
            'recordedBy' => $row['recorded_by_name'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
            'updatedBy' => $row['updated_by_name'],
        ];
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
