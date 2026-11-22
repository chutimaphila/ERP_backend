<?php

declare(strict_types=1);

// รับเฉพาะ GET Request
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed.'
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

// JSON Error Response
function jsonError(int $statusCode, string $message): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode([
        'success' => false,
        'message' => $message
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

try {
    // โหลด Database และ Driver Class
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/Driver.php';

    // 1. รับ Keyword
    $keyword = $_GET['keyword'] ?? '';

    if (!is_string($keyword)) {
        jsonError(400, 'Invalid keyword.');
    }

    $keyword = trim($keyword);

    if (mb_strlen($keyword, 'UTF-8') > 100) {
        jsonError(400, 'Keyword must not exceed 100 characters.');
    }

    // 2. กำหนดคอลัมน์ที่อนุญาตให้ Export
    $exportColumns = [
        'id' => [
            'header' => 'ID',
            'field' => 'ID'
        ],
        'employee_type' => [
            'header' => 'Employee Type',
            'field' => 'EMPLOYEE_TYPE'
        ],
        'employee_code' => [
            'header' => 'Employee Code',
            'field' => 'EMPLOYEE_CODE'
        ],
        'rfid' => [
            'header' => 'RFID',
            'field' => 'RFID'
        ],
        'title_name' => [
            'header' => 'Title',
            'field' => 'TITLE_NAME'
        ],
        'firstname' => [
            'header' => 'First Name',
            'field' => 'FNAME'
        ],
        'lastname' => [
            'header' => 'Last Name',
            'field' => 'LNAME'
        ],
        'english_title' => [
            'header' => 'English Title',
            'field' => 'EnglishTitlename'
        ],
        'english_firstname' => [
            'header' => 'English First Name',
            'field' => 'EnglishFirstname'
        ],
        'english_lastname' => [
            'header' => 'English Last Name',
            'field' => 'EnglishLastname'
        ],
        'position' => [
            'header' => 'Position',
            'field' => 'POSIT'
        ],
        'register_date' => [
            'header' => 'Register Date',
            'field' => 'REGISTOR'
        ],
        'resign_date' => [
            'header' => 'Resign Date',
            'field' => 'RESIGN'
        ],
        'idcard_expiry' => [
            'header' => 'ID Card Expiry',
            'field' => 'IDCARD_EXP'
        ],
        'phone' => [
            'header' => 'Phone',
            'field' => 'TEL'
        ],
        'address' => [
            'header' => 'Address',
            'field' => 'ADDRESS'
        ],
        'districts' => [
            'header' => 'District',
            'field' => 'DISTRICTS'
        ],
        'amphures' => [
            'header' => 'Amphur',
            'field' => 'AMPHURES'
        ],
        'provinces' => [
            'header' => 'Province',
            'field' => 'PROVINCES'
        ],
        'zipcode' => [
            'header' => 'Zip Code',
            'field' => 'ZIPCODE'
        ],
        'license_number' => [
            'header' => 'Driver License Number',
            'field' => 'DRIVER_LC_NO'
        ],
        'license_type' => [
            'header' => 'Driver License Type',
            'field' => 'DRIVER_LC_TYPE'
        ],
        'license_issue_date' => [
            'header' => 'Driver License Issue Date',
            'field' => 'DRIVER_LC_ISSUE'
        ],
        'license_issue_location' => [
            'header' => 'Driver License Issue Location',
            'field' => 'DRIVER_LC_ISSUE_LOCA'
        ],
        'license_expiry_date' => [
            'header' => 'Driver License Expiry Date',
            'field' => 'DRIVER_LC_EXP'
        ],
        'healthcheckup_name' => [
            'header' => 'Health Checkup File',
            'field' => 'HEALTHCHECKUP_NAME'
        ],
        'healthcheckup_date' => [
            'header' => 'Health Checkup Date',
            'field' => 'HEALTHCHECKUP_DATE'
        ],
        'criminalrecord_name' => [
            'header' => 'Criminal Record File',
            'field' => 'CRIMINALRECORD_NAME'
        ],
        'idcard_name' => [
            'header' => 'ID Card File',
            'field' => 'IDCARD_NAME'
        ],
        'drivinglicense_name' => [
            'header' => 'Driving License File',
            'field' => 'DRIVINGLICENSE_NAME'
        ]
    ];

    // 3. รับ Columns ที่ต้องการ Export
    if (array_key_exists('columns', $_GET)) {

        if (!is_string($_GET['columns'])) {
            jsonError(400, 'Invalid columns parameter.');
        }

        $requestedColumns = array_map(
            'trim',
            explode(',', $_GET['columns'])
        );

        // ป้องกันการส่งค่าว่าง
        if (
            empty($requestedColumns) ||
            in_array('', $requestedColumns, true)
        ) {
            jsonError(400, 'Please select at least one column.');
        }

        // ตัด Column ที่ซ้ำ โดยรักษาลำดับเดิม
        $requestedColumns = array_values(
            array_unique($requestedColumns)
        );
    } else {
        // ไม่ส่ง Columns มา = Export ทุกคอลัมน์
        $requestedColumns = array_keys($exportColumns);
    }

    // 4. ตรวจสอบ Columns กับ Allowlist
    $selectedColumns = [];

    foreach ($requestedColumns as $column) {

        if (!array_key_exists($column, $exportColumns)) {
            jsonError(
                400,
                'Invalid export column: ' . $column
            );
        }

        $selectedColumns[$column] = $exportColumns[$column];
    }

    // 5. เชื่อมต่อฐานข้อมูล
    $db = Database::connect('kpattgroup_admin');

    // 6. สร้าง Driver Object
    $driver = new Driver($db);

    // 7. ดึงข้อมูลทั้งหมดตาม Keyword
    $drivers = $driver->getAll($keyword);

    // 8. ตั้งชื่อไฟล์
    $filename = 'driver_information_' . date('Ymd') . '.csv';

    // 9. ตั้งค่า HTTP Headers
    header('Content-Type: text/csv; charset=UTF-8');
    header(
        'Content-Disposition: attachment; filename="' .
            $filename . '"'
    );
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    // 10. เปิด Output Stream
    $output = fopen('php://output', 'w');

    if ($output === false) {
        throw new RuntimeException('Unable to create CSV output.');
    }

    // UTF-8 BOM สำหรับ Excel
    fwrite($output, "\xEF\xBB\xBF");

    // 11. สร้าง CSV Headers ตาม Columns ที่เลือก
    $headers = [];

    foreach ($selectedColumns as $column) {
        $headers[] = $column['header'];
    }

    fputcsv($output, $headers, ',', '"', '');

    // 12. เขียนข้อมูลพนักงาน
    foreach ($drivers as $driverData) {

        $row = [];

        foreach ($selectedColumns as $column) {

            $value = (string) (
                $driverData[$column['field']] ?? ''
            );

            // ป้องกัน CSV Formula Injection
            if (
                preg_match(
                    '/^[\s\x00-\x1F]*[=+\-@]/u',
                    $value
                )
            ) {
                $value = "'" . $value;
            }

            $row[] = $value;
        }

        fputcsv($output, $row, ',', '"', '');
    }

    // 13. ปิด Output Stream
    fclose($output);
    exit;
} catch (Throwable $e) {

    error_log(
        '[Driver Export API Error] ' . $e->getMessage()
    );

    if (!headers_sent()) {
        jsonError(
            500,
            'Unable to export driver information.'
        );
    }

    exit;
}
