<?php

declare(strict_types=1);

require_once __DIR__ . '/DriverWriteRepository.php';

/**
 * Points one document column of an active driver, company employee or vehicle at a new stored file.
 * The caller deletes the previous file only after this commits, and only when no row still uses it.
 */
final class DocumentReplaceRepository
{
    private const COLUMN_PATTERN = '/\A[A-Z_]{1,40}\z/';
    private PDO $db;
    private string $scope;

    /** Scope: driver, employee (both employee_mt) or vehicle (kpattgroup_admin.vehicles_data). */
    public function __construct(PDO $db, string $scope)
    {
        if (!in_array($scope, ['driver', 'employee', 'vehicle'], true)) {
            throw new InvalidArgumentException('Unknown registry scope.');
        }
        $this->db = $db;
        $this->scope = $scope;
    }

    /**
     * @param string|int $locator employee CODE, or vehicle ID
     * @return array{previous: ?string, stillUsed: bool} the reference that was replaced
     */
    public function replace($locator, string $column, string $reference, string $now): array
    {
        if (!preg_match(self::COLUMN_PATTERN, $column)) throw new InvalidArgumentException('Invalid document column.');
        $vehicle = $this->scope === 'vehicle';
        $table = $vehicle ? 'kpattgroup_admin.vehicles_data' : 'employee_mt';
        // Employees: TRIM like the read routes, so padded legacy CODE values still match.
        $key = $vehicle ? 'ID' : 'TRIM(CODE)';
        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT ID, ' . $column . ($vehicle ? '' : ', POSIT, RESIGN')
                . ' FROM ' . $table . ' WHERE ' . $key . ' = ? FOR UPDATE');
            $select->execute([$vehicle ? $locator : trim((string) $locator)]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) > 1) throw new DomainException('Ambiguous record locator.');
            if (!$rows || (!$vehicle && ($rows[0]['RESIGN'] !== null
                || !DriverWriteRepository::inScope($this->scope, $rows[0]['POSIT'])))) {
                throw new OutOfBoundsException('Missing active record.');
            }
            $previous = $rows[0][$column];
            $update = $this->db->prepare('UPDATE ' . $table . ' SET ' . $column . ' = ?, UDATE = ? WHERE ID = ?');
            $update->execute([$reference, $now, $rows[0]['ID']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Document reference update failed.');
            $stillUsed = false;
            if (is_string($previous) && trim($previous) !== '') {
                $stillUsed = $this->isReferenced($table, $column, $previous)
                    || (!$vehicle && $this->isReferenced('employee_mt_resign', $column, $previous));
            }
            $this->db->commit();
            return ['previous' => is_string($previous) && trim($previous) !== '' ? $previous : null, 'stillUsed' => $stillUsed];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    // Legacy rows sometimes share one file; a shared file must survive the replacement.
    private function isReferenced(string $table, string $column, string $reference): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM ' . $table . ' WHERE ' . $column . ' = ? LIMIT 1');
        $query->execute([$reference]);
        return $query->fetchColumn() !== false;
    }
}
