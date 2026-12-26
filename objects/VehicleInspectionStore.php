<?php

declare(strict_types=1);

final class VehicleInspectionNotFound extends RuntimeException {}
final class VehicleInspectionConflict extends RuntimeException {}

/**
 * Vehicle Inspection rounds and results in kpattgroup_vehicles (docs/vehicle-inspection-scope.md).
 * Vehicles (kpattgroup_admin) and customers (kpattgroup_mk) are read-only here.
 * $allowedCodes: null = every factory, list = only vehicles whose customer code is in the list (Operation users).
 */
final class VehicleInspectionStore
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

    /** @return list<array<string, mixed>> newest first; pendingCorrection counts vehicles whose latest entry is not PASSED */
    public function listRounds(?array $allowedCodes): array
    {
        if ($allowedCodes === []) {
            $allowedCodes = ['']; // matches nothing but still lists rounds
        }
        $scope = $allowedCodes === null ? '' : ' AND i.customer_code IN (' . self::marks($allowedCodes) . ')';
        $statement = $this->db->prepare(
            'SELECT r.id, r.year, r.round_no, r.month, r.remarks, r.status, r.created_by_name, r.created_at, r.closed_at, ' .
            'COUNT(i.id) AS inspected, SUM(i.status = \'PENDING_CORRECTION\') AS pending ' .
            'FROM vi_rounds r LEFT JOIN (' . self::latestEntrySql() . ') i ON i.round_id = r.id' . $scope . ' ' .
            'GROUP BY r.id ORDER BY r.year DESC, r.round_no DESC'
        );
        $statement->execute($allowedCodes ?? []);
        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'year' => (int) $row['year'],
                'roundNumber' => (int) $row['round_no'],
                'month' => (int) $row['month'],
                'remarks' => $row['remarks'],
                'status' => $row['status'],
                'inspectedVehicles' => (int) $row['inspected'],
                'pendingCorrectionVehicles' => (int) $row['pending'],
                'createdBy' => $row['created_by_name'],
                'createdAt' => $row['created_at'],
                'closedAt' => $row['closed_at'],
            ];
        }, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function createRound(array $round, array $actor): int
    {
        try {
            $this->db->prepare(
                'INSERT INTO vi_rounds (year, round_no, month, remarks, status, created_by_user_id, created_by_name, created_at) ' .
                'VALUES (?, ?, ?, ?, \'open\', ?, ?, ?)'
            )->execute([$round['year'], $round['roundNo'], $round['month'], $round['remarks'], $actor['id'], $actor['name'], self::now()]);
        } catch (PDOException $exception) {
            if (self::isDuplicate($exception)) {
                throw new VehicleInspectionConflict('This round already exists.');
            }
            throw $exception;
        }
        return (int) $this->db->lastInsertId();
    }

    public function closeRound(int $id): void
    {
        $statement = $this->db->prepare('UPDATE vi_rounds SET status = \'closed\', closed_at = COALESCE(closed_at, ?) WHERE id = ?');
        $statement->execute([self::now(), $id]);
        if ($statement->rowCount() === 0 && !$this->roundStatus($id)) {
            throw new VehicleInspectionNotFound('Round not found.');
        }
    }

    /** Reopens a closed round (new entries allowed again; Operation users see its plans). */
    public function openRound(int $id): void
    {
        $statement = $this->db->prepare('UPDATE vi_rounds SET status = \'open\', closed_at = NULL WHERE id = ?');
        $statement->execute([$id]);
        if ($statement->rowCount() === 0 && !$this->roundStatus($id)) {
            throw new VehicleInspectionNotFound('Round not found.');
        }
    }

    /** @return array{plans:int, inspections:int, images:int} what deleteRound would remove, for the confirm dialog */
    public function roundDeletePreview(int $id): array
    {
        if (!$this->roundStatus($id)) {
            throw new VehicleInspectionNotFound('Round not found.');
        }
        $count = function (string $sql) use ($id): int {
            $statement = $this->db->prepare($sql);
            $statement->execute([$id]);
            return (int) $statement->fetchColumn();
        };
        return [
            'plans' => $count('SELECT COUNT(*) FROM vi_plans WHERE round_id = ?'),
            'inspections' => $count('SELECT COUNT(*) FROM vi_inspections WHERE round_id = ?'),
            'images' => $count('SELECT COUNT(*) FROM vi_inspection_images g JOIN vi_inspections i ON i.id = g.inspection_id WHERE i.round_id = ?'),
        ];
    }

    /**
     * Hard-deletes a round with everything in it: its plans (and appointments), inspections, corrections, items,
     * additions and image rows. Returns the image file names to remove after the commit.
     * @return list<string>
     */
    public function deleteRound(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM vi_rounds WHERE id = ? FOR UPDATE');
            $lock->execute([$id]);
            if ($lock->fetchColumn() === false) {
                throw new VehicleInspectionNotFound('Round not found.');
            }
            $files = $this->db->prepare(
                'SELECT g.filename FROM vi_inspection_images g JOIN vi_inspections i ON i.id = g.inspection_id WHERE i.round_id = ?'
            );
            $files->execute([$id]);
            $filenames = $files->fetchAll(PDO::FETCH_COLUMN);
            // parent_id has no CASCADE (see migration), so corrections go first; they share the round of their parent
            $this->db->prepare('DELETE FROM vi_inspections WHERE round_id = ? AND parent_id IS NOT NULL')->execute([$id]);
            $this->db->prepare('DELETE FROM vi_inspections WHERE round_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM vi_plans WHERE round_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM vi_rounds WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $filenames;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /** @return list<array<string, mixed>> entries of a round without checklist details */
    public function listInspections(int $roundId, ?array $allowedCodes): array
    {
        return $this->searchInspections([
            'roundId' => $roundId, 'dateFrom' => null, 'dateTo' => null, 'customerCode' => null, 'noCustomer' => false, 'status' => null,
            'firstOnly' => false, 'findings' => false,
        ], $allowedCodes);
    }

    /**
     * Entries matching VehicleInspectionInput::inspectionFilters, by inspection date then plate. Each has vehicleCode and
     * vehicleType (current vehicles_data values); with findings also failedItems, additions and latestCorrection.
     * @return list<array<string, mixed>>
     */
    public function searchInspections(array $filters, ?array $allowedCodes): array
    {
        if ($allowedCodes === []) {
            return [];
        }
        $this->adoptVehicleCustomers();
        $where = [];
        $params = [];
        if (!empty($filters['noCustomer'])) {
            $where[] = 'customer_code IS NULL';
        }
        foreach (['roundId' => 'round_id = ?', 'customerCode' => 'customer_code = ?', 'status' => 'status = ?'] as $key => $sql) {
            if ($filters[$key] !== null) {
                $where[] = $sql;
                $params[] = $filters[$key];
            }
        }
        if ($filters['dateFrom'] !== null) {
            $where[] = 'inspection_date BETWEEN ? AND ?';
            array_push($params, $filters['dateFrom'], $filters['dateTo']);
        }
        if ($filters['firstOnly']) {
            $where[] = 'parent_id IS NULL';
        }
        if ($allowedCodes !== null) {
            $where[] = 'customer_code IN (' . self::marks($allowedCodes) . ')';
            $params = array_merge($params, $allowedCodes);
        }
        // shortcut: hard cap instead of paging, page when one filter can match more than 2000 entries
        $statement = $this->db->prepare(
            'SELECT id, round_id, parent_id, vehicle_id, registration_plate, customer_code, form_type, inspection_date, status, ' .
            'reinspection_date, recorded_by_name, created_at, updated_at, updated_by_name FROM vi_inspections WHERE ' .
            implode(' AND ', $where) . ' ORDER BY inspection_date, registration_plate, created_at, id LIMIT 2000'
        );
        $statement->execute($params);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $names = $this->customerNames(array_column($rows, 'customer_code'));
        $vehicles = $this->vehicleCodes(array_column($rows, 'vehicle_id'));
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['id']] = $this->summary($row, $names) + [
                'vehicleCode' => $vehicles[(int) $row['vehicle_id']]['code'] ?? null,
                'vehicleType' => $vehicles[(int) $row['vehicle_id']]['type'] ?? null,
            ];
        }
        return array_values($filters['findings'] ? $this->withFindings($result) : $result);
    }

    /** @return array<string, mixed> */
    public function getInspection(int $id, ?array $allowedCodes): array
    {
        $row = $this->inspectionRow($id);
        if ($row === null || ($allowedCodes !== null && !in_array($row['customer_code'], $allowedCodes, true))) {
            throw new VehicleInspectionNotFound('Inspection not found.');
        }
        $detail = $this->summary($row, $this->customerNames([$row['customer_code']]));
        $detail['mileage'] = $row['mileage'] === null ? null : (int) $row['mileage'];
        $detail['remarks'] = $row['remarks'];
        $items = $this->db->prepare('SELECT item_no, result, problem_type, description FROM vi_inspection_items WHERE inspection_id = ? ORDER BY item_no');
        $items->execute([$id]);
        $detail['items'] = array_map(static function (array $item): array {
            return ['itemNo' => (int) $item['item_no'], 'result' => $item['result'], 'problemType' => $item['problem_type'], 'description' => $item['description']];
        }, $items->fetchAll(PDO::FETCH_ASSOC));
        $additions = $this->db->prepare('SELECT id, name, description FROM vi_inspection_additions WHERE inspection_id = ? ORDER BY id');
        $additions->execute([$id]);
        $detail['additions'] = array_map(static function (array $addition): array {
            return ['id' => (int) $addition['id'], 'name' => $addition['name'], 'description' => $addition['description']];
        }, $additions->fetchAll(PDO::FETCH_ASSOC));
        $corrections = $this->db->prepare('SELECT id FROM vi_inspections WHERE parent_id = ? ORDER BY created_at, id');
        $corrections->execute([$row['parent_id'] === null ? $id : (int) $row['parent_id']]);
        $detail['correctionIds'] = array_map('intval', $corrections->fetchAll(PDO::FETCH_COLUMN));
        $images = $this->db->prepare(
            'SELECT g.id, g.item_no, g.addition_id, g.file_size, d.name AS addition_name FROM vi_inspection_images g ' .
            'LEFT JOIN vi_inspection_additions d ON d.id = g.addition_id WHERE g.inspection_id = ? ORDER BY g.id'
        );
        $images->execute([$id]);
        $detail['images'] = array_map(static function (array $image): array {
            return [
                'id' => (int) $image['id'],
                'itemNo' => $image['item_no'] === null ? null : (int) $image['item_no'],
                'additionId' => $image['addition_id'] === null ? null : (int) $image['addition_id'],
                'additionName' => $image['addition_name'],
                'size' => (int) $image['file_size'],
            ];
        }, $images->fetchAll(PDO::FETCH_ASSOC));
        return $detail;
    }

    /**
     * First inspection (parentId null, round must be open) or correction entry (any round state).
     * @return array{id:int, additionIds:list<int>} additionIds follow the order of $input['additions']
     */
    public function createInspection(array $input, array $actor): array
    {
        $this->db->beginTransaction();
        try {
            $round = $this->roundStatus($input['roundId'], true);
            if ($round === null) {
                throw new VehicleInspectionNotFound('Round not found.');
            }
            if ($input['parentId'] === null) {
                if ($round !== 'open') {
                    throw new VehicleInspectionConflict('This round is closed.');
                }
                $vehicle = $this->vehicle($input['vehicleId']);
                $plate = $vehicle['plate'];
                $code = $vehicle['code'];
            } else {
                $parent = $this->inspectionRow($input['parentId']);
                if ($parent === null || $parent['parent_id'] !== null || (int) $parent['round_id'] !== $input['roundId']
                    || (int) $parent['vehicle_id'] !== $input['vehicleId']) {
                    throw new VehicleInspectionNotFound('First inspection not found in this round.');
                }
                $plate = $parent['registration_plate']; // a correction re-checks the same vehicle as recorded
                $code = $parent['customer_code'];
            }
            $this->db->prepare(
                'INSERT INTO vi_inspections (round_id, parent_id, vehicle_id, registration_plate, customer_code, form_type, mileage, ' .
                'inspection_date, status, reinspection_date, remarks, recorded_by_user_id, recorded_by_name, created_at) ' .
                'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $input['roundId'], $input['parentId'], $input['vehicleId'], $plate, $code, $input['formType'], $input['mileage'],
                $input['inspectionDate'], $input['status'], $input['reinspectionDate'], $input['remarks'], $actor['id'], $actor['name'], self::now(),
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->writeItems($id, $input['items']);
            $additionIds = $this->writeAdditions($id, $input['additions']);
            $this->db->commit();
            return ['id' => $id, 'additionIds' => $additionIds];
        } catch (PDOException $exception) {
            $this->db->rollBack();
            if (self::isDuplicate($exception)) {
                throw new VehicleInspectionConflict('This vehicle is already inspected in this round.');
            }
            throw $exception;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /**
     * Replaces the editable fields. Additions sent with an "id" of this inspection are kept (so their images stay),
     * those without an id are added and the rest are deleted. Images of deleted Additions and, on a first inspection,
     * of items that are no longer FAIL are deleted too (a correction keeps evidence photos of items that now pass).
     * @return array{additionIds:list<int>, removedImages:list<string>} removedImages: files to delete after the commit
     */
    public function updateInspection(array $input, array $actor): array
    {
        $this->db->beginTransaction();
        try {
            $row = $this->inspectionRow($input['id'], true);
            if ($row === null) {
                throw new VehicleInspectionNotFound('Inspection not found.');
            }
            $this->db->prepare(
                'UPDATE vi_inspections SET form_type = ?, mileage = ?, inspection_date = ?, status = ?, reinspection_date = ?, remarks = ?, ' .
                'updated_at = ?, updated_by_name = ? WHERE id = ?'
            )->execute([
                $input['formType'], $input['mileage'], $input['inspectionDate'], $input['status'], $input['reinspectionDate'],
                $input['remarks'], self::now(), $actor['name'], $input['id'],
            ]);
            $this->db->prepare('DELETE FROM vi_inspection_items WHERE inspection_id = ?')->execute([$input['id']]);
            $this->writeItems($input['id'], $input['items']);

            $existing = $this->db->prepare('SELECT id FROM vi_inspection_additions WHERE inspection_id = ?');
            $existing->execute([$input['id']]);
            $existingIds = array_map('intval', $existing->fetchAll(PDO::FETCH_COLUMN));
            $keptIds = [];
            $additionIds = [];
            $update = $this->db->prepare('UPDATE vi_inspection_additions SET name = ?, description = ? WHERE id = ? AND inspection_id = ?');
            $insert = $this->db->prepare('INSERT INTO vi_inspection_additions (inspection_id, name, description) VALUES (?, ?, ?)');
            foreach ($input['additions'] as $addition) {
                if ($addition['id'] !== null && in_array($addition['id'], $existingIds, true)) {
                    $update->execute([$addition['name'], $addition['description'], $addition['id'], $input['id']]);
                    $keptIds[] = $addition['id'];
                    $additionIds[] = $addition['id'];
                } else {
                    $insert->execute([$input['id'], $addition['name'], $addition['description']]);
                    $additionIds[] = (int) $this->db->lastInsertId();
                }
            }
            $removedAdditions = array_values(array_diff($existingIds, $keptIds));
            $failedItems = [];
            foreach ($input['items'] as $item) {
                if ($item['result'] === 'FAIL' || $row['parent_id'] !== null) {
                    $failedItems[] = $item['itemNo'];
                }
            }
            // a removed Addition also takes the evidence photos its corrections hold (addition_id cascades)
            $orphans = '(inspection_id = ? AND item_no IS NOT NULL' . ($failedItems === [] ? '' : ' AND item_no NOT IN (' . self::marks($failedItems) . ')') . ')' .
                ($removedAdditions === [] ? '' : ' OR addition_id IN (' . self::marks($removedAdditions) . ')');
            $orphanParams = array_merge([$input['id']], $failedItems, $removedAdditions);
            $files = $this->db->prepare('SELECT filename FROM vi_inspection_images WHERE ' . $orphans);
            $files->execute($orphanParams);
            $removedImages = $files->fetchAll(PDO::FETCH_COLUMN);
            $this->db->prepare('DELETE FROM vi_inspection_images WHERE ' . $orphans)->execute($orphanParams);
            $delete = $this->db->prepare('DELETE FROM vi_inspection_additions WHERE id = ?');
            foreach ($removedAdditions as $removedId) {
                $delete->execute([$removedId]);
            }
            $this->db->commit();
            return ['additionIds' => $additionIds, 'removedImages' => $removedImages];
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /**
     * Hard delete. A first inspection takes its correction entries with it.
     * @return list<string> image file names to remove from disk after the commit
     */
    public function deleteInspection(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $row = $this->inspectionRow($id, true);
            if ($row === null) {
                throw new VehicleInspectionNotFound('Inspection not found.');
            }
            $files = $this->db->prepare(
                'SELECT g.filename FROM vi_inspection_images g JOIN vi_inspections i ON i.id = g.inspection_id WHERE i.id = ? OR i.parent_id = ? ' .
                'OR g.addition_id IN (SELECT d.id FROM vi_inspection_additions d WHERE d.inspection_id = ?)'
            );
            $files->execute([$id, $id, $id]);
            $filenames = $files->fetchAll(PDO::FETCH_COLUMN);
            // parent_id has no CASCADE (see migration), so corrections go first
            $this->db->prepare('DELETE FROM vi_inspections WHERE parent_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM vi_inspections WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $filenames;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /**
     * Links an already stored file to a FAIL item (any item of a correction: evidence of the fix) or an Addition of the
     * entry (a correction: any Addition of its first inspection or sibling corrections, as a passed Addition has no row
     * of its own); at most 10 images per item/Addition of one entry.
     */
    public function addImage(int $inspectionId, ?int $itemNo, ?int $additionId, string $filename, int $size): int
    {
        $this->db->beginTransaction();
        try {
            $row = $this->inspectionRow($inspectionId, true);
            if ($row === null) {
                throw new VehicleInspectionNotFound('Inspection not found.');
            }
            if ($itemNo !== null) {
                $target = $this->db->prepare('SELECT result FROM vi_inspection_items WHERE inspection_id = ? AND item_no = ?');
                $target->execute([$inspectionId, $itemNo]);
                $result = $target->fetchColumn();
                if ($result === false || ($result !== 'FAIL' && $row['parent_id'] === null)) {
                    throw new InvalidArgumentException('Images can only be attached to a failed item.');
                }
                $count = $this->db->prepare('SELECT COUNT(*) FROM vi_inspection_images WHERE inspection_id = ? AND item_no = ?');
                $count->execute([$inspectionId, $itemNo]);
            } else {
                $target = $this->db->prepare(
                    'SELECT 1 FROM vi_inspection_additions d JOIN vi_inspections i ON i.id = d.inspection_id WHERE d.id = ? AND (i.id = ? OR i.id = ? OR i.parent_id = ?)'
                );
                $target->execute([$additionId, $inspectionId, $row['parent_id'], $row['parent_id']]);
                if ($target->fetchColumn() === false) {
                    throw new VehicleInspectionNotFound('Addition not found.');
                }
                $count = $this->db->prepare('SELECT COUNT(*) FROM vi_inspection_images WHERE inspection_id = ? AND addition_id = ?');
                $count->execute([$inspectionId, $additionId]);
            }
            if ((int) $count->fetchColumn() >= 10) {
                throw new VehicleInspectionConflict('At most 10 images per item.');
            }
            $this->db->prepare(
                'INSERT INTO vi_inspection_images (inspection_id, item_no, addition_id, filename, file_size, created_at) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$inspectionId, $itemNo, $additionId, $filename, $size, self::now()]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();
            return $id;
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /** @return string the file name; 404 outside the caller's factories */
    public function imageFile(int $id, ?array $allowedCodes): string
    {
        $statement = $this->db->prepare('SELECT g.filename, i.customer_code FROM vi_inspection_images g JOIN vi_inspections i ON i.id = g.inspection_id WHERE g.id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || ($allowedCodes !== null && !in_array($row['customer_code'], $allowedCodes, true))) {
            throw new VehicleInspectionNotFound('Image not found.');
        }
        return (string) $row['filename'];
    }

    /** @return string the file name to delete after this call */
    public function deleteImage(int $id): string
    {
        $filename = $this->imageFile($id, null);
        $this->db->prepare('DELETE FROM vi_inspection_images WHERE id = ?')->execute([$id]);
        return $filename;
    }

    /** @return list<string>|null customer codes of the given customer_data IDs */
    public function customerCodes(?array $customerIds): ?array
    {
        if ($customerIds === null || $customerIds === []) {
            return $customerIds;
        }
        $statement = $this->customerDb->prepare('SELECT CODE FROM customer_data WHERE ID IN (' . self::marks($customerIds) . ')');
        $statement->execute(array_values($customerIds));
        return array_values(array_filter(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)), 'strlen'));
    }

    /**
     * Vehicles still waiting for a correction: the latest entry per vehicle and round is PENDING_CORRECTION with a
     * re-inspection date (past dates included, so overdue ones show). id opens the correction flow.
     * @return list<array<string, mixed>>
     */
    public function correctionAgenda(?array $allowedCodes): array
    {
        if ($allowedCodes === []) {
            return [];
        }
        $scope = $allowedCodes === null ? '' : ' AND i.customer_code IN (' . self::marks($allowedCodes) . ')';
        $statement = $this->db->prepare(
            'SELECT i.id, i.round_id, i.vehicle_id, i.registration_plate, i.customer_code, i.reinspection_date, ' .
            "(SELECT COUNT(*) FROM vi_inspection_items t WHERE t.inspection_id = i.id AND t.result = 'FAIL') + " .
            '(SELECT COUNT(*) FROM vi_inspection_additions d WHERE d.inspection_id = i.id) AS issues ' .
            'FROM vi_inspections i JOIN (' . self::latestEntrySql() . ') l ON l.id = i.id ' .
            "WHERE i.status = 'PENDING_CORRECTION' AND i.reinspection_date IS NOT NULL" . $scope .
            ' ORDER BY i.reinspection_date, i.registration_plate, i.id'
        );
        $statement->execute(array_values($allowedCodes ?? []));
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $names = $this->customerNames(array_column($rows, 'customer_code'));
        $vehicles = $this->vehicleCodes(array_column($rows, 'vehicle_id'));
        return array_map(static function (array $row) use ($names, $vehicles): array {
            $code = $row['customer_code'];
            return [
                'id' => (int) $row['id'],
                'roundId' => (int) $row['round_id'],
                'registrationPlate' => $row['registration_plate'],
                'vehicleCode' => $vehicles[(int) $row['vehicle_id']]['code'] ?? null,
                'customerCode' => $code,
                'customerShortName' => $names[$code]['shortName'] ?? null,
                'customerFactory' => $names[$code]['fullName'] ?? null,
                'date' => $row['reinspection_date'],
                'issueCount' => (int) $row['issues'],
            ];
        }, $rows);
    }

    /** Latest entry (first inspection or its newest correction) per vehicle and round. */
    public static function latestEntrySql(): string
    {
        return 'SELECT x.round_id, x.customer_code, x.status, x.id FROM vi_inspections x ' .
            'WHERE NOT EXISTS (SELECT 1 FROM vi_inspections y WHERE y.round_id = x.round_id AND y.vehicle_id = x.vehicle_id ' .
            'AND (y.created_at > x.created_at OR (y.created_at = x.created_at AND y.id > x.id)))';
    }

    private function writeItems(int $id, array $items): void
    {
        $insert = $this->db->prepare('INSERT INTO vi_inspection_items (inspection_id, item_no, result, problem_type, description) VALUES (?, ?, ?, ?, ?)');
        foreach ($items as $item) {
            $insert->execute([$id, $item['itemNo'], $item['result'], $item['problemType'], $item['description']]);
        }
    }

    /** @return list<int> new ids in input order */
    private function writeAdditions(int $id, array $additions): array
    {
        $insert = $this->db->prepare('INSERT INTO vi_inspection_additions (inspection_id, name, description) VALUES (?, ?, ?)');
        $ids = [];
        foreach ($additions as $addition) {
            $insert->execute([$id, $addition['name'], $addition['description']]);
            $ids[] = (int) $this->db->lastInsertId();
        }
        return $ids;
    }

    private function roundStatus(int $id, bool $lock = false): ?string
    {
        $statement = $this->db->prepare('SELECT status FROM vi_rounds WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        $status = $statement->fetchColumn();
        return $status === false ? null : (string) $status;
    }

    private function inspectionRow(int $id, bool $lock = false): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM vi_inspections WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Entries saved while their vehicle had no factory keep customer_code NULL (the "อื่นๆ" history card). Once Admin
     * sets the vehicle's M_CUSTOMER, give those entries that code so they move under the factory. Only NULLs are
     * filled; an entry that already has a factory keeps its snapshot.
     * shortcut: runs on every search; move to the vehicle update path if the NULL rows ever grow large.
     */
    private function adoptVehicleCustomers(): void
    {
        $ids = array_map('intval', $this->db->query('SELECT DISTINCT vehicle_id FROM vi_inspections WHERE customer_code IS NULL')
            ->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return;
        }
        $statement = $this->vehicleDb->prepare('SELECT ID, M_CUSTOMER FROM vehicles_data WHERE ID IN (' . self::marks($ids) . ')');
        $statement->execute($ids);
        $update = $this->db->prepare('UPDATE vi_inspections SET customer_code = ? WHERE vehicle_id = ? AND customer_code IS NULL');
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $code = is_string($row['M_CUSTOMER']) ? trim($row['M_CUSTOMER']) : '';
            if ($code !== '') {
                $update->execute([$code, (int) $row['ID']]);
            }
        }
    }

    /** @return array{plate:string, code:?string} */
    private function vehicle(int $id): array
    {
        $statement = $this->vehicleDb->prepare('SELECT VH_REGIS_PLATE, M_CUSTOMER FROM vehicles_data WHERE ID = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !is_string($row['VH_REGIS_PLATE']) || trim($row['VH_REGIS_PLATE']) === '') {
            throw new VehicleInspectionNotFound('Vehicle not found.');
        }
        $code = is_string($row['M_CUSTOMER']) ? trim($row['M_CUSTOMER']) : '';
        return ['plate' => $row['VH_REGIS_PLATE'], 'code' => $code === '' ? null : $code];
    }

    /** @return array<int, array{code:?string, type:?string}> by vehicles_data.ID */
    private function vehicleCodes(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $statement = $this->vehicleDb->prepare('SELECT ID, VH_CODE, VH_TYPE FROM vehicles_data WHERE ID IN (' . self::marks($ids) . ')');
        $statement->execute($ids);
        $vehicles = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $vehicles[(int) $row['ID']] = ['code' => $row['VH_CODE'], 'type' => $row['VH_TYPE']];
        }
        return $vehicles;
    }

    /**
     * Adds failedItems, additions and latestCorrection (newest correction of a first inspection, or null).
     * @param array<int, array<string, mixed>> $entries by id
     * @return array<int, array<string, mixed>>
     */
    private function withFindings(array $entries): array
    {
        $ids = array_keys($entries);
        foreach ($entries as $id => $entry) {
            $entries[$id] += ['failedItems' => [], 'additions' => [], 'latestCorrection' => null, 'correctionCount' => 0];
        }
        $items = $this->db->prepare(
            "SELECT inspection_id, item_no, problem_type, description FROM vi_inspection_items WHERE result = 'FAIL' AND inspection_id IN (" .
            self::marks($ids) . ') ORDER BY inspection_id, item_no'
        );
        $items->execute($ids);
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $entries[(int) $item['inspection_id']]['failedItems'][] = [
                'itemNo' => (int) $item['item_no'], 'problemType' => $item['problem_type'], 'description' => $item['description'],
            ];
        }
        $additions = $this->db->prepare('SELECT inspection_id, name, description FROM vi_inspection_additions WHERE inspection_id IN (' . self::marks($ids) . ') ORDER BY id');
        $additions->execute($ids);
        foreach ($additions->fetchAll(PDO::FETCH_ASSOC) as $addition) {
            $entries[(int) $addition['inspection_id']]['additions'][] = ['name' => $addition['name'], 'description' => $addition['description']];
        }
        $corrections = $this->db->prepare(
            'SELECT id, parent_id, inspection_date, status, reinspection_date FROM vi_inspections WHERE parent_id IN (' . self::marks($ids) . ') ORDER BY created_at, id'
        );
        $corrections->execute($ids);
        foreach ($corrections->fetchAll(PDO::FETCH_ASSOC) as $correction) { // ordered, so the last one wins
            $entries[(int) $correction['parent_id']]['correctionCount'] = ($entries[(int) $correction['parent_id']]['correctionCount'] ?? 0) + 1;
            $entries[(int) $correction['parent_id']]['latestCorrection'] = [
                'id' => (int) $correction['id'],
                'inspectionDate' => $correction['inspection_date'],
                'status' => $correction['status'],
                'reinspectionDate' => $correction['reinspection_date'],
            ];
        }
        return $entries;
    }

    /** @return array<string, array{shortName:?string, fullName:?string}> */
    private function customerNames(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, 'is_string')));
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

    private function summary(array $row, array $names): array
    {
        $code = $row['customer_code'];
        return [
            'id' => (int) $row['id'],
            'roundId' => (int) $row['round_id'],
            'parentId' => $row['parent_id'] === null ? null : (int) $row['parent_id'],
            'isCorrection' => $row['parent_id'] !== null,
            'vehicleId' => (int) $row['vehicle_id'],
            'registrationPlate' => $row['registration_plate'],
            'customerCode' => $code,
            'customerShortName' => $names[$code]['shortName'] ?? null,
            'customerFactory' => $names[$code]['fullName'] ?? null,
            'formType' => $row['form_type'],
            'inspectionDate' => $row['inspection_date'],
            'status' => $row['status'],
            'reinspectionDate' => $row['reinspection_date'],
            'recordedBy' => $row['recorded_by_name'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
            'updatedBy' => $row['updated_by_name'],
        ];
    }

    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private static function isDuplicate(PDOException $exception): bool
    {
        return (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
