<?php

class Driver
{
    private PDO $conn;

    private string $tableName = 'kpattgroup_admin.employee_mt';

    // ประเภทพนักงานขับรถที่ระบบรองรับ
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

    /**
     * เงื่อนไขกลางสำหรับคนขับปัจจุบัน
     */
    private function getBaseWhereClause(): string
    {
        $driverTypes = "'" . implode("', '", self::DRIVER_TYPES) . "'";

        return "
        WHERE TRIM(POSIT) IN ($driverTypes)
        AND RESIGN IS NULL
    ";
    }

    /**
     * คอลัมน์พื้นฐานที่อนุญาตให้แสดงใน Driver Information
     */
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

    /**
     * สร้างเงื่อนไขค้นหาจาก Keyword
     */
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
                    OR FNAME LIKE :kw_fname
                    OR LNAME LIKE :kw_lname
                    OR TNAME LIKE :kw_tname
                    OR CONCAT(FNAME, ' ', LNAME) LIKE :kw_fullname
                )
            ";

            $searchTerm = '%' . $keyword . '%';

            $params = [
                ':kw_code' => $searchTerm,
                ':kw_fname' => $searchTerm,
                ':kw_lname' => $searchTerm,
                ':kw_tname' => $searchTerm,
                ':kw_fullname' => $searchTerm
            ];
        }

        return [$query, $params];
    }

    /**
     * ค้นหาพนักงานขับรถ
     */
    public function search(
        string $keyword = '',
        int $limit = 50,
        int $offset = 0
    ): array {
        $query = "
            SELECT " . $this->getSelectColumns() . "
            FROM " . $this->tableName . "
        ";

        $query .= $this->getBaseWhereClause();

        [$query, $params] = $this->appendSearchCondition(
            $query,
            $keyword
        );

        $query .= "
            ORDER BY EMPLOYEE_CODE ASC
            LIMIT :limit OFFSET :offset
        ";

        file_put_contents(
            __DIR__ . '/sql-debug.txt',
            $query . PHP_EOL . '====================' . PHP_EOL
        );

        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', max(1, min($limit, 100)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);

        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * ดึงรายละเอียดคนขับรายบุคคล
     */
    public function getByCode(string $employeeCode)
    {
        $query = "
            SELECT " . $this->getSelectColumns() . "
            FROM " . $this->tableName . "
        ";

        $query .= $this->getBaseWhereClause();

        $query .= "
            AND EMPLOYEE_CODE = :code
            LIMIT 1
        ";

        $stmt = $this->conn->prepare($query);

        $stmt->bindValue(
            ':code',
            trim($employeeCode),
            PDO::PARAM_STR
        );

        $stmt->execute();

        return $stmt->fetch();
    }

    /**
     * ดึงข้อมูลคนขับทั้งหมดสำหรับ Export
     */
    public function getAll(string $keyword = ''): array
    {
        $query = "
            SELECT " . $this->getSelectColumns() . "
            FROM " . $this->tableName . "
        ";

        $query .= $this->getBaseWhereClause();

        [$query, $params] = $this->appendSearchCondition(
            $query,
            $keyword
        );

        $query .= " ORDER BY EMPLOYEE_CODE ASC";

        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }

        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * นับจำนวนคนขับตาม Keyword
     */
    public function count(string $keyword = ''): int
    {
        $query = "
            SELECT COUNT(*) AS total
            FROM " . $this->tableName . "
        ";

        $query .= $this->getBaseWhereClause();

        [$query, $params] = $this->appendSearchCondition(
            $query,
            $keyword
        );

        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }

        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }
}
