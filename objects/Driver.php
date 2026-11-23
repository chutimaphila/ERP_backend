<?php

declare(strict_types=1);

class Driver
{
    private PDO $conn;

    private string $employeeTable = 'kpattgroup_admin.employee_mt';

    private const DRIVER_TYPES = [
        'Driver',
        'Driver Subcontract',
        'Driver Addon',
        'Driver Standy'
    ];

    public function __construct(PDO $db)
    {
        $this->conn = $db;
    }

    private function getBaseWhereClause(): string
    {
        $driverTypes = "'" . implode("', '", self::DRIVER_TYPES) . "'";

        return "
            WHERE TRIM(POSIT) IN ($driverTypes)
            AND RESIGN IS NULL
        ";
    }

    private function getSelectColumns(): string
    {
        return "
            ID,
            EMPLOYEE_TYPE,
            EMPLOYEE_CODE,
            RFID,
            TITLE_NAME,
            FNAME,
            LNAME,
            EnglishTitlename,
            EnglishFirstname,
            EnglishLastname,
            POSIT,
            REGISTOR,
            RESIGN,
            IDCARD_EXP,
            TEL,
            ADDRESS,
            DISTRICTS,
            AMPHURES,
            PROVINCES,
            ZIPCODE,
            DRIVER_LC_NO,
            DRIVER_LC_TYPE,
            DRIVER_LC_ISSUE,
            DRIVER_LC_ISSUE_LOCA,
            DRIVER_LC_EXP,
            HEALTHCHECKUP_NAME,
            HEALTHCHECKUP_DATE,
            CRIMINALRECORD_NAME,
            PROFILEIMAGE_NAME,
            IDCARD_NAME,
            DRIVINGLICENSE_NAME,
            M_CUSTOMER,
            UDATE
        ";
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

    public function getByCode(string $employeeCode)
    {
        $query = "
            SELECT " . $this->getSelectColumns() . "
            FROM " . $this->employeeTable . "
        " . $this->getBaseWhereClause() . "
            AND TRIM(EMPLOYEE_CODE) = :code
            LIMIT 1
        ";

        $stmt = $this->conn->prepare($query);
        $stmt->bindValue(':code', trim($employeeCode), PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->fetch();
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
