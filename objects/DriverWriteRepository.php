<?php

declare(strict_types=1);

require_once __DIR__ . '/Driver.php';
require_once __DIR__ . '/LegacyDocumentStorage.php';

final class DriverWriteRepository
{
    private const REQUIRED = [
        'EMPLOYEE_TYPE' => 5,
        'FNAME' => 50,
        'LNAME' => 50,
        'POSIT' => 50,
        'IDENNO' => 13,
    ];
    /** NOT NULL text columns that may be left blank: a blank (or null) is stored as ''. */
    private const BLANKABLE = [
        'TITLE_NAME' => 6,
        'DEPT' => 50,
        'TEL' => 11,
        'ADDRESS' => 100,
        'DISTRICTS' => 20,
        'AMPHURES' => 20,
        'PROVINCES' => 20,
        'ZIPCODE' => 20,
    ];
    // BDATE and REGISTOR are NOT NULL dates until migration 20261222_employee_blank_dates.sql runs; blank means NULL.
    private const OPTIONAL = ['BDATE' => 0, 'REGISTOR' => 0, 'DRIVER_LC_NO' => 50, 'DRIVER_LC_TYPE' => 50, 'DRIVER_LC_EXP' => 0,
        'EnglishTitlename' => 5,
        'EnglishFirstname' => 50,
        'EnglishLastname' => 50,
        'IDCARD_EXP' => 0,
        'DRIVER_LC_ISSUE' => 0,
        'DRIVER_LC_ISSUE_LOCA' => 500,
        'HEALTHCHECKUP_DATE' => 0,
        'BANK_NAME' => 50,
        'BANK_ACCOUNT' => 50,
        'BANK_OWNER' => 50,
        'M_CUSTOMER' => 5,
        'RFID' => 10, // employee_mt.RFID is varchar(10), e.g. 4003719965
    ];
    public const REASON_MAX_LENGTH = 100;
    public const DRIVER_EMPLOYEE_TYPES = ['KPN', 'SUB'];
    /** Columns offered as combo-box choices: distinct values already used in the scope. */
    private const OPTION_FIELDS = ['DEPT', 'POSIT', 'TITLE_NAME', 'BANK_NAME'];
    // Archive-only columns (migration 20261219_employee_resign_reason.sql); the active table has neither.
    private const ARCHIVE_ONLY = ['DDATE', 'REASON'];
    /**
     * KPN codes of people who resigned before this date may be issued again (owner decision 2026-12-21).
     * From this date on, a code belongs to one person forever. SUB codes are never reused.
     */
    private const KPN_CODE_KEPT_FROM = '2026-12-22';
    private const MAIN_SERIES_GAP = 10;
    private const KEPT_ARCHIVE_SQL = "(COALESCE(EMPLOYEE_TYPE, '') <> 'KPN' OR RESIGN >= '" . self::KPN_CODE_KEPT_FROM . "')";
    private PDO $db;
    private string $scope;

    /** Scope 'driver' covers Driver::DRIVER_TYPES positions; 'employee' covers every other position. */
    public function __construct(PDO $db, string $scope = 'driver')
    {
        if (!in_array($scope, ['driver', 'employee'], true)) throw new InvalidArgumentException('Unknown registry scope.');
        $this->db = $db;
        $this->scope = $scope;
    }

    /** Form dates must use the Gregorian (C.E.) year; 2569 is a Buddhist-era year typed by mistake. */
    public static function isGregorianYear(string $date): bool
    {
        $year = (int) substr($date, 0, 4);
        return $year >= 1900 && $year <= 2100;
    }

    public static function inScope(string $scope, ?string $position): bool
    {
        $isDriver = in_array(trim((string) $position), Driver::DRIVER_TYPES, true);
        return $scope === 'driver' ? $isDriver : !$isDriver;
    }

    /** Trimmed reason, 1-100 characters, no control characters. */
    public static function validateReason($reason): ?string
    {
        // Optional (2026-12-22): blank or missing is stored as NULL.
        if ($reason === null) return null;
        if (!is_string($reason) || preg_match('//u', $reason) !== 1) throw new InvalidArgumentException('Invalid reason.');
        $reason = trim($reason);
        if ($reason === '') return null;
        if (preg_match('/[\x00-\x1F\x7F]/', $reason)) throw new InvalidArgumentException('Invalid reason.');
        if (preg_match_all('/./us', $reason) > self::REASON_MAX_LENGTH) {
            throw new InvalidArgumentException('Reason must be at most ' . self::REASON_MAX_LENGTH . ' characters.');
        }
        return $reason;
    }

    public static function validate(array $fields, bool $creating, string $scope = 'driver'): array
    {
        $rules = self::REQUIRED + self::BLANKABLE + self::OPTIONAL;
        if (!$creating) unset($rules['EMPLOYEE_TYPE']);
        // Fixed on create, whatever the client sent: company employees are KPN, drivers belong to Operation.
        if ($creating && $scope === 'employee') $fields['EMPLOYEE_TYPE'] = 'KPN';
        if ($creating && $scope === 'driver') $fields['DEPT'] = 'Operation';
        if ($creating) $fields += array_fill_keys(array_keys(self::BLANKABLE), '');
        if (!$fields || array_diff_key($fields, $rules) || ($creating && array_diff_key(self::REQUIRED, $fields))) {
            throw new InvalidArgumentException('Unknown, missing or immutable employee field.');
        }
        foreach ($fields as $key => $value) {
            if (array_key_exists($key, self::BLANKABLE) && ($value === null || (is_string($value) && trim($value) === ''))) {
                $fields[$key] = '';
                continue;
            }
            if ($value === null && array_key_exists($key, self::OPTIONAL)) continue;
            if (!is_string($value) || trim($value) === '' || preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException('Invalid employee field: ' . $key);
            }
            $value = trim($value);
            if ($rules[$key] === 0) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    throw new InvalidArgumentException('Invalid date: ' . $key);
                }
                if (!self::isGregorianYear($value)) {
                    throw new InvalidArgumentException('Use a C.E. year (1900-2100), not B.E.: ' . $key);
                }
            } elseif (preg_match_all('/./us', $value) > $rules[$key]) {
                throw new InvalidArgumentException('Employee field too long: ' . $key);
            }
            if ($key === 'RFID' && !preg_match('/\A[0-9A-Za-z]+\z/', $value)) {
                throw new InvalidArgumentException('RFID must contain letters and digits only.');
            }
            $fields[$key] = $value;
        }
        // Company employees do not run customer routes; null still clears an old value.
        if ($scope === 'employee' && ($fields['M_CUSTOMER'] ?? null) !== null) {
            throw new InvalidArgumentException('Company employees have no customer.');
        }
        if ($creating && $scope === 'driver' && !in_array($fields['EMPLOYEE_TYPE'], self::DRIVER_EMPLOYEE_TYPES, true)) {
            throw new InvalidArgumentException('Employee type must be KPN or SUB.');
        }
        if (isset($fields['POSIT']) && !self::inScope($scope, $fields['POSIT'])) {
            throw new InvalidArgumentException($scope === 'driver'
                ? 'Position must be a supported driver position.'
                : 'Driver positions belong to the driver registry.');
        }
        return $fields;
    }

    /** @return array<string, list<string>> distinct non-blank values per OPTION_FIELDS column, active rows in scope */
    public function options(): array
    {
        $rows = $this->db->query('SELECT ' . implode(', ', self::OPTION_FIELDS) . ' FROM employee_mt WHERE RESIGN IS NULL')
            ->fetchAll(PDO::FETCH_ASSOC);
        $options = array_fill_keys(self::OPTION_FIELDS, []);
        foreach ($rows as $row) {
            if (!self::inScope($this->scope, $row['POSIT'])) continue;
            foreach (self::OPTION_FIELDS as $field) {
                $value = trim((string) $row[$field]);
                if ($value !== '') $options[$field][$value] = true;
            }
        }
        foreach ($options as $field => $values) {
            $values = array_map('strval', array_keys($values));
            sort($values, SORT_STRING);
            $options[$field] = $values;
        }
        return $options;
    }

    public function save(string $action, ?string $code, array $fields, array $references = [], ?string $reason = null): string
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
        $lock = $action === 'create';
        if ($lock && (int) $this->db->query("SELECT GET_LOCK('newerp_employee_code_allocation', 10)")->fetchColumn() !== 1) {
            throw new DomainException('Employee code allocator is busy.');
        }
        try {
            $this->db->beginTransaction();
            if ($action === 'create') {
                $fields = self::validate($fields, true, $this->scope);
                foreach ($references as $column => $ref) {
                    if (!LegacyDocumentStorage::validReference('employee', $column, $ref)) throw new InvalidArgumentException('Invalid stored document.');
                    $fields[$column] = $ref;
                }
                $this->assertRfidFree($fields['RFID'] ?? null, 0);
                $code = $this->insertEmployee($fields, $now);
            } else {
                // TRIM matches the read routes: legacy CODE values may carry padding the list never shows.
                $lookup = $this->db->prepare('SELECT ID, CODE, POSIT, RESIGN FROM employee_mt WHERE TRIM(CODE) = ? FOR UPDATE');
                $lookup->execute([trim((string) $code)]);
                $rows = $lookup->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) > 1) throw new DomainException('Ambiguous employee code.');
                if (!$rows || $rows[0]['RESIGN'] !== null || !self::inScope($this->scope, $rows[0]['POSIT'])) {
                    throw new OutOfBoundsException('Missing active employee.');
                }
                $code = $rows[0]['CODE'];
                if ($action === 'resign') {
                    $this->archiveEmployee($code, $now, self::validateReason($reason));
                } elseif ($action === 'update') {
                    $fields = self::validate($fields, false, $this->scope);
                    $this->assertRfidFree($fields['RFID'] ?? null, (int) $rows[0]['ID']);
                    $fields['UDATE'] = $now;
                    $assignments = array_map(static function ($name) { return $name . ' = ?'; }, array_keys($fields));
                    $this->db->prepare('UPDATE employee_mt SET ' . implode(', ', $assignments) . ' WHERE CODE = ? AND ID = ?')
                        ->execute(array_merge(array_values($fields), [$code, $rows[0]['ID']]));
                } else {
                    throw new InvalidArgumentException('Unknown operation.');
                }
            }
            $this->db->commit();
            return $code;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        } finally {
            if ($lock) $this->db->query("SELECT RELEASE_LOCK('newerp_employee_code_allocation')");
        }
    }

    // One card per active employee: the check-in scanner resolves a card to exactly one person.
    private function assertRfidFree(?string $rfid, int $ownId): void
    {
        if ($rfid === null) return;
        $taken = $this->db->prepare('SELECT 1 FROM employee_mt WHERE RFID = ? AND ID <> ? AND RESIGN IS NULL LIMIT 1');
        $taken->execute([$rfid, $ownId]);
        if ($taken->fetchColumn() !== false) throw new DomainException('RFID is assigned to another employee.');
    }

    private function archiveEmployee(string $code, string $now, ?string $reason): void
    {
        // The archive holds every employee column plus DDATE and REASON. Check for schema drift
        // before copying so new source fields can never silently disappear.
        $source = $this->db->query('SHOW COLUMNS FROM employee_mt')->fetchAll(PDO::FETCH_COLUMN);
        $archive = $this->db->query('SHOW COLUMNS FROM employee_mt_resign')->fetchAll(PDO::FETCH_COLUMN);
        $extra = array_values(array_diff($archive, $source));
        sort($extra);
        if (array_diff($source, $archive) || $extra !== self::ARCHIVE_ONLY
            || array_intersect(self::ARCHIVE_ONLY, $source) || !in_array('RESIGN', $source, true)) {
            throw new DomainException('Incompatible archive schema.');
        }
        $columns = [];
        $select = [];
        foreach ($source as $name) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) throw new DomainException('Invalid archive schema.');
            $columns[] = '`' . $name . '`';
            $select[] = $name === 'RESIGN' ? '?' : '`' . $name . '`';
        }
        $columns[] = '`DDATE`';
        $columns[] = '`REASON`';
        $select[] = '?';
        $select[] = '?';
        $copy = $this->db->prepare('INSERT INTO employee_mt_resign (' . implode(', ', $columns) . ') SELECT '
            . implode(', ', $select) . ' FROM employee_mt WHERE CODE = ? AND RESIGN IS NULL');
        $copy->execute([substr($now, 0, 10), $now, $reason, $code]);
        if ($copy->rowCount() !== 1) throw new DomainException('Archive copy failed.');
        $remove = $this->db->prepare('DELETE FROM employee_mt WHERE CODE = ? AND RESIGN IS NULL');
        $remove->execute([$code]);
        if ($remove->rowCount() !== 1) throw new DomainException('Active row changed.');
    }

    private function insertEmployee(array $fields, string $now): string
    {
        $query = $this->db->prepare('SELECT EMPLOYEE_CODE FROM employee_mt WHERE EMPLOYEE_TYPE = ?
            UNION SELECT EMPLOYEE_CODE FROM employee_mt_resign WHERE EMPLOYEE_TYPE = ? AND ' . self::KEPT_ARCHIVE_SQL);
        $query->execute([$fields['EMPLOYEE_TYPE'], $fields['EMPLOYEE_TYPE']]);
        $previous = $query->fetchAll(PDO::FETCH_COLUMN);
        $next = self::nextEmployeeCode($previous, $fields['EMPLOYEE_TYPE'] === 'KPN');
        $exists = $this->db->prepare('SELECT 1 FROM employee_mt WHERE EMPLOYEE_CODE = ?
            UNION ALL SELECT 1 FROM employee_mt_resign WHERE EMPLOYEE_CODE = ? AND ' . self::KEPT_ARCHIVE_SQL . ' LIMIT 1');
        $exists->execute([$next, $next]);
        if ($exists->fetchColumn() !== false) throw new DomainException('Employee code is already assigned.');

        $fields['EMPLOYEE_CODE'] = $next;
        $fields['CODE'] = bin2hex(random_bytes(16));
        $fields['UDATE'] = $now;
        $fields['CDATE'] = $now;
        $insert = $this->db->prepare('INSERT INTO employee_mt (' . implode(', ', array_keys($fields))
            . ') VALUES (' . implode(', ', array_fill(0, count($fields), '?')) . ')');
        $insert->execute(array_values($fields));
        if ($insert->rowCount() !== 1) throw new RuntimeException('Driver insert failed.');
        return $fields['CODE'];
    }

    /**
     * Highest suffix + 1. With $mainSeriesOnly (KPN), codes far above the main run are skipped: people
     * restored from the old KPN numbering keep codes like KPN393, and new codes continue after KPN128
     * (user decision 2026-12-23). The run ends at the first jump of more than MAIN_SERIES_GAP numbers;
     * the next code is the first number after it that nobody uses.
     */
    public static function nextEmployeeCode(array $previous, bool $mainSeriesOnly = false): string
    {
        $prefix = null;
        $maximum = -1;
        $width = 0;
        $used = [];
        foreach ($previous as $code) {
            if (!is_string($code) || !preg_match('/\A([^0-9]*)([0-9]+)\z/u', trim($code), $parts)) {
                throw new DomainException('Employee code series is not defined.');
            }
            if ($prefix !== null && $parts[1] !== $prefix) throw new DomainException('Ambiguous employee code series.');
            $prefix = $parts[1];
            $number = (int) $parts[2];
            $used[$number] = true;
            if ($number >= $maximum) {
                $width = $number === $maximum ? max($width, strlen($parts[2])) : strlen($parts[2]);
                $maximum = $number;
            }
        }
        if ($maximum < 0) throw new DomainException('Employee type has no existing code series.');
        $number = $maximum + 1;
        if ($mainSeriesOnly) {
            ksort($used);
            $end = null;
            foreach (array_keys($used) as $value) {
                if ($end !== null && $value - $end > self::MAIN_SERIES_GAP) break;
                $end = $value;
            }
            for ($number = $end + 1; isset($used[$number]); $number++);
        }
        $next = $prefix . str_pad((string) $number, $width, '0', STR_PAD_LEFT);
        if (preg_match_all('/./us', $next) > 6) throw new DomainException('Employee code series exhausted.');
        return $next;
    }
}
