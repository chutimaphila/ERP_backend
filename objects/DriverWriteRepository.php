<?php

declare(strict_types=1);

require_once __DIR__ . '/Driver.php';
require_once __DIR__ . '/LegacyDocumentStorage.php';

final class DriverWriteRepository
{
    private const REQUIRED = [
        'EMPLOYEE_TYPE' => 5,
        'TITLE_NAME' => 6,
        'FNAME' => 50,
        'LNAME' => 50,
        'DEPT' => 50,
        'POSIT' => 50,
        'BDATE' => 0,
        'REGISTOR' => 0,
        'IDENNO' => 13,
        'TEL' => 11,
        'ADDRESS' => 100,
        'DISTRICTS' => 20,
        'AMPHURES' => 20,
        'PROVINCES' => 20,
        'ZIPCODE' => 20,
    ];
    private const OPTIONAL = ['DRIVER_LC_NO' => 50, 'DRIVER_LC_TYPE' => 50, 'DRIVER_LC_EXP' => 0,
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
    ];
    private PDO $db;

    public function __construct(PDO $db) { $this->db = $db; }

    public static function validate(array $fields, bool $creating): array
    {
        $rules = self::REQUIRED + self::OPTIONAL;
        if (!$creating) unset($rules['EMPLOYEE_TYPE']);
        if (!$fields || array_diff_key($fields, $rules) || ($creating && array_diff_key(self::REQUIRED, $fields))) {
            throw new InvalidArgumentException('Unknown, missing or immutable employee field.');
        }
        foreach ($fields as $key => $value) {
            if ($value === null && array_key_exists($key, self::OPTIONAL)) continue;
            if (!is_string($value) || trim($value) === '' || preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException('Invalid employee field: ' . $key);
            }
            $value = trim($value);
            if ($rules[$key] === 0) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value || (int) substr($value, 0, 4) < 1000) {
                    throw new InvalidArgumentException('Invalid date: ' . $key);
                }
            } elseif (preg_match_all('/./us', $value) > $rules[$key]) {
                throw new InvalidArgumentException('Employee field too long: ' . $key);
            }
            $fields[$key] = $value;
        }
        if (isset($fields['POSIT']) && !in_array($fields['POSIT'], Driver::DRIVER_TYPES, true)) {
            throw new InvalidArgumentException('Position must be a supported driver position.');
        }
        return $fields;
    }

    public function save(string $action, ?string $code, array $fields, array $references = []): string
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
        $lock = $action === 'create';
        if ($lock && (int) $this->db->query("SELECT GET_LOCK('newerp_employee_code_allocation', 10)")->fetchColumn() !== 1) {
            throw new DomainException('Employee code allocator is busy.');
        }
        try {
            $this->db->beginTransaction();
            if ($action === 'create') {
                $fields = self::validate($fields, true);
                foreach ($references as $column => $ref) {
                    if (!LegacyDocumentStorage::validReference('employee', $column, $ref)) throw new InvalidArgumentException('Invalid stored document.');
                    $fields[$column] = $ref;
                }
                $code = $this->insertEmployee($fields, $now);
            } else {
                $lookup = $this->db->prepare('SELECT ID, POSIT, RESIGN FROM employee_mt WHERE CODE = ? FOR UPDATE');
                $lookup->execute([$code]);
                $rows = $lookup->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) > 1) throw new DomainException('Ambiguous employee code.');
                if (!$rows || $rows[0]['RESIGN'] !== null || !in_array(trim($rows[0]['POSIT']), Driver::DRIVER_TYPES, true)) {
                    throw new OutOfBoundsException('Missing active driver.');
                }
                if ($action === 'resign') {
                    $this->archiveEmployee($code, $now);
                } elseif ($action === 'update') {
                    $fields = self::validate($fields, false);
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

    private function archiveEmployee(string $code, string $now): void
    {
        // Both approved tables have matching employee columns. Check for schema drift
        // before copying so new source fields can never silently disappear.
        $source = $this->db->query('SHOW COLUMNS FROM employee_mt')->fetchAll(PDO::FETCH_COLUMN);
        $archive = $this->db->query('SHOW COLUMNS FROM employee_mt_resign')->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($source, $archive) || array_diff($archive, $source) || !in_array('RESIGN', $source, true)) {
            throw new DomainException('Incompatible archive schema.');
        }
        $columns = [];
        $select = [];
        foreach ($source as $name) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) throw new DomainException('Invalid archive schema.');
            $columns[] = '`' . $name . '`';
            $select[] = $name === 'RESIGN' ? '?' : '`' . $name . '`';
        }
        $copy = $this->db->prepare('INSERT INTO employee_mt_resign (' . implode(', ', $columns) . ') SELECT '
            . implode(', ', $select) . ' FROM employee_mt WHERE CODE = ? AND RESIGN IS NULL');
        $copy->execute([substr($now, 0, 10), $code]);
        if ($copy->rowCount() !== 1) throw new DomainException('Archive copy failed.');
        $remove = $this->db->prepare('DELETE FROM employee_mt WHERE CODE = ? AND RESIGN IS NULL');
        $remove->execute([$code]);
        if ($remove->rowCount() !== 1) throw new DomainException('Active row changed.');
    }

    private function insertEmployee(array $fields, string $now): string
    {
        $query = $this->db->prepare('SELECT EMPLOYEE_CODE FROM employee_mt WHERE EMPLOYEE_TYPE = ?
            UNION SELECT EMPLOYEE_CODE FROM employee_mt_resign WHERE EMPLOYEE_TYPE = ?');
        $query->execute([$fields['EMPLOYEE_TYPE'], $fields['EMPLOYEE_TYPE']]);
        $previous = $query->fetchAll(PDO::FETCH_COLUMN);
        $next = self::nextEmployeeCode($previous);
        $exists = $this->db->prepare('SELECT 1 FROM employee_mt WHERE EMPLOYEE_CODE = ?
            UNION ALL SELECT 1 FROM employee_mt_resign WHERE EMPLOYEE_CODE = ? LIMIT 1');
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

    public static function nextEmployeeCode(array $previous): string
    {
        $prefix = null;
        $maximum = -1;
        $width = 0;
        foreach ($previous as $code) {
            if (!is_string($code) || !preg_match('/\A([^0-9]*)([0-9]+)\z/u', trim($code), $parts)) {
                throw new DomainException('Employee code series is not defined.');
            }
            if ($prefix !== null && $parts[1] !== $prefix) throw new DomainException('Ambiguous employee code series.');
            $prefix = $parts[1];
            $number = (int) $parts[2];
            if ($number >= $maximum) {
                $width = $number === $maximum ? max($width, strlen($parts[2])) : strlen($parts[2]);
                $maximum = $number;
            }
        }
        if ($maximum < 0) throw new DomainException('Employee type has no existing code series.');
        $next = $prefix . str_pad((string) ($maximum + 1), $width, '0', STR_PAD_LEFT);
        if (preg_match_all('/./us', $next) > 6) throw new DomainException('Employee code series exhausted.');
        return $next;
    }
}
