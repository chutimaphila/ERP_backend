<?php
class Driver
{
    private $conn;
    private $table_name = "kpattgroup_admin.employee_mt";

    public function __construct($db)
    {
        $this->conn = $db;
    }

    // ค้นหาพนักงานขับรถตามคำค้น (รหัสพนักงาน, ชื่อ, นามสกุล)
    public function search($keyword = "")
    {
        $query = "SELECT EMPLOYEE_CODE, PREFIX, FIRST_NAME, LAST_NAME, POSITION, PHONE, STATUS 
                  FROM " . $this->table_name . " 
                  WHERE (EMPLOYEE_CODE LIKE :kw OR FIRST_NAME LIKE :kw OR LAST_NAME LIKE :kw)
                  ORDER BY EMPLOYEE_CODE ASC LIMIT 50";

        $stmt = $this->conn->prepare($query);
        $searchTerm = "%" . $keyword . "%";
        $stmt->bindParam(":kw", $searchTerm);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    // ดึงรายละเอียดคนขับรายบุคคล
    public function getByCode($employeeCode)
    {
        $query = "SELECT * FROM " . $this->table_name . " WHERE EMPLOYEE_CODE = :code LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(":code", $employeeCode);
        $stmt->execute();

        return $stmt->fetch();
    }
}
