<?php

declare(strict_types=1);

require_once __DIR__ . '/DriverFieldPolicy.php';

class Driver
{
    private PDO $conn;

    private string $employeeTable = 'kpattgroup_admin.employee_mt';

    public const DRIVER_TYPES = [
        'Driver',
        'Driver Subcontract',
        'Driver Addon',
        'Driver Standy'
    ];

    /** True: working company employees, i.e. every position except DRIVER_TYPES (blank included). */
    private bool $companyEmployees;

    public function __construct(PDO $db, bool $companyEmployees = false)
    {
        $this->conn = $db;
        $this->companyEmployees = $companyEmployees;
    }

    private function getBaseWhereClause(): string
    {
        $driverTypes = "'" . implode("', '", self::DRIVER_TYPES) . "'";
        $position = $this->companyEmployees
            ? "(POSIT IS NULL OR TRIM(POSIT) NOT IN ($driverTypes))"
            : "TRIM(POSIT) IN ($driverTypes)";

        return "
            WHERE $position
            AND RESIGN IS NULL
        ";
    }

    private function getSelectColumns(): string
    {
        return "\n            " . implode(",\n            ", DriverFieldPolicy::employeeFields()) . "\n        ";
    }

    private function appendSearchCondition(
        string $query,
        string $keyword
    ): array {
        $keyword = trim($keyword);
        $params = [];

        if ($keyword !== '') {
            $query .= "
                AND (
                    EMPLOYEE_CODE LIKE :kw_code
                    OR TITLE_NAME LIKE :kw_title
                    OR FNAME LIKE :kw_fname
                    OR LNAME LIKE :kw_lname
                    OR CONCAT(COALESCE(TITLE_NAME, ''), ' ', COALESCE(FNAME, ''), ' ', COALESCE(LNAME, '')) LIKE :kw_fullname
                    OR DRIVER_LC_NO LIKE :kw_license
                    OR M_CUSTOMER LIKE :kw_customer
                )
            ";

            $searchTerm = '%' . $keyword . '%';

            $params = [
                ':kw_code'     => $searchTerm,
                ':kw_title'    => $searchTerm,
                ':kw_fname'    => $searchTerm,
                ':kw_lname'    => $searchTerm,
                ':kw_fullname' => $searchTerm,
                ':kw_license'  => $searchTerm,
                ':kw_customer' => $searchTerm
            ];
        }

        return [$query, $params];
    }

    public function search(
        string $keyword = '',
        int $limit = 50,
        int $offset = 0
    ): array {
        $query = "
            SELECT " . $this->getSelectColumns() . "
            FROM " . $this->employeeTable . "
        " . $this->getBaseWhereClause();

        [$query, $params] = $this->appendSearchCondition($query, $keyword);

        $query .= "
            ORDER BY EMPLOYEE_CODE ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', max(1, min($limit, 1000)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);

        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function getByCode(string $code)
    {
        $query = "
            SELECT " . $this->getSelectColumns() . "
            FROM " . $this->employeeTable . "
        " . $this->getBaseWhereClause() . "
            AND TRIM(CODE) = :code
            LIMIT 1
        ";

        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':code', trim($code), PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->fetch();
    }

    /** "FNAME LNAME" (the format vehicles_data.DRIVER_NAME is matched on) of a working driver, else null. */
    public function getVehicleDriverName(string $employeeCode): ?string
    {
        $statement = $this->conn->prepare(
            "SELECT FNAME, LNAME FROM {$this->employeeTable} " .
            $this->getBaseWhereClause() .
            ' AND EMPLOYEE_CODE = :employee_code LIMIT 2'
        );
        $statement->bindValue(':employee_code', $employeeCode, PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            return null;
        }
        $name = trim(trim((string) $rows[0]['FNAME']) . ' ' . trim((string) $rows[0]['LNAME']));
        return $name === '' ? null : $name;
    }

    /** Read one document reference only for a currently eligible driver. */
    public function getDocumentReferenceByEmployeeCode(string $employeeCode, string $documentType): ?string
    {
        $employeeCode = trim($employeeCode);
        if ($employeeCode === '' || preg_match('//u', $employeeCode) !== 1 ||
            mb_strlen($employeeCode, 'UTF-8') > 6 || preg_match('/[\x00-\x1F\x7F]/', $employeeCode) === 1) {
            throw new InvalidArgumentException('Invalid employee code.');
        }
        if ($documentType === 'criminalrecord') {
            $column = 'CRIMINALRECORD_NAME';
        } elseif ($documentType === 'drivinglicense') {
            $column = 'DRIVINGLICENSE_NAME';
        } elseif ($documentType === 'idcard') {
            $column = 'IDCARD_NAME';
        } else {
            throw new InvalidArgumentException('Unsupported employee document type.');
        }

        $statement = $this->conn->prepare(
            "SELECT EMPLOYEE_CODE, {$column} FROM {$this->employeeTable} " .
            $this->getBaseWhereClause() .
            ' AND EMPLOYEE_CODE = :employee_code LIMIT 2'
        );
        $statement->bindValue(':employee_code', $employeeCode, PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 1) {
            throw new DriverDocumentReferenceAmbiguousException('Employee document reference is ambiguous.');
        }
        if ($rows === []) {
            return null;
        }

        $reference = $rows[0][$column] ?? null;
        if ($reference === null || (is_string($reference) && trim($reference) === '')) {
            return null;
        }
        if (!is_string($reference)) {
            throw new UnexpectedValueException('Employee document reference is invalid.');
        }
        return $reference;
    }

    /** Verify a submitted file reference against a current driver row before upstream retrieval. */
    public function getDocumentReferenceByStoredValue(string $documentType, string $reference): ?string
    {
        if ($documentType === 'healthcheck') {
            $column = 'HEALTHCHECKUP_NAME';
        } elseif ($documentType === 'profile') {
            $column = 'PROFILEIMAGE_NAME';
        } elseif ($documentType === 'criminalrecord') {
            $column = 'CRIMINALRECORD_NAME';
        } elseif ($documentType === 'drivinglicense') {
            $column = 'DRIVINGLICENSE_NAME';
        } elseif ($documentType === 'idcard') {
            $column = 'IDCARD_NAME';
        } else {
            throw new InvalidArgumentException('Unsupported employee document type.');
        }

        if ($reference === '' || trim($reference) === '' || !mb_check_encoding($reference, 'UTF-8') ||
            mb_strlen($reference, 'UTF-8') > 100 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            throw new InvalidArgumentException('Invalid employee document reference.');
        }

        $statement = $this->conn->prepare(
            "SELECT {$column} FROM {$this->employeeTable} " .
            $this->getBaseWhereClause() .
            " AND BINARY {$column} = BINARY :reference LIMIT 1"
        );
        $statement->bindValue(':reference', $reference, PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }

        $row = $rows[0];
        $storedReference = $row[$column] ?? null;
        if (!is_string($storedReference) || $storedReference !== $reference || trim($storedReference) === '') {
            return null;
        }

        return $storedReference;
    }

    /** Return a file reference only when its dedicated endpoint requests it. */
    public function getHealthCheckFileReferenceByCode(string $code): ?string
    {
        return $this->getFileReferenceByCode($code, 'HEALTHCHECKUP_NAME');
    }

    /** Return a file reference only when its dedicated endpoint requests it. */
    public function getProfileImageFileReferenceByCode(string $code): ?string
    {
        return $this->getFileReferenceByCode($code, 'PROFILEIMAGE_NAME');
    }

    private function getFileReferenceByCode(string $code, string $field): ?string
    {
        $allowedFields = ['HEALTHCHECKUP_NAME', 'PROFILEIMAGE_NAME'];
        if (!in_array($field, $allowedFields, true)) {
            throw new InvalidArgumentException('Unsupported driver file reference.');
        }

        $code = trim($code);
        if ($code === '' || strlen($code) > 64 || preg_match('/^[a-zA-Z0-9\-_]+$/', $code) !== 1) {
            throw new InvalidArgumentException('Invalid driver identifier.');
        }

        $query = "
            SELECT {$field}
            FROM {$this->employeeTable}
        " . $this->getBaseWhereClause() . "
            AND TRIM(CODE) = :code
            LIMIT 2
        ";

        $statement = $this->conn->prepare($query);
        $statement->bindValue(':code', $code, PDO::PARAM_STR);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) > 1) {
            throw new DriverFileReferenceAmbiguousException('Driver file reference is ambiguous.');
        }
        if ($rows === []) {
            return null;
        }

        $reference = $rows[0][$field] ?? null;
        if ($reference === null || (is_string($reference) && trim($reference) === '')) {
            return null;
        }
        if (!is_string($reference)) {
            throw new UnexpectedValueException('Driver file reference is invalid.');
        }

        return $reference;
    }

    public function getAll(string $keyword = ''): array
    {
        $query = "
            SELECT " . $this->getSelectColumns() . "
            FROM " . $this->employeeTable . "
        " . $this->getBaseWhereClause();

        [$query, $params] = $this->appendSearchCondition($query, $keyword);

        $query .= " ORDER BY EMPLOYEE_CODE ASC";

        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }

        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function count(string $keyword = ''): int
    {
        $query = "
            SELECT COUNT(*) AS total
            FROM " . $this->employeeTable . "
        " . $this->getBaseWhereClause();

        [$query, $params] = $this->appendSearchCondition($query, $keyword);

        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }

        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }
}

final class DriverFileReferenceAmbiguousException extends RuntimeException
{
}

final class DriverDocumentReferenceAmbiguousException extends RuntimeException
{
}
