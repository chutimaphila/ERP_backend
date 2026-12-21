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

require_once __DIR__ . '/../config/core.php';
require_once __DIR__ . '/../middleware/require_driver_read_permission.php';
requireDriverPermission(Permission::DRIVER_EXPORT);
// Authorization is done: release the session lock so this user's other requests do not queue.
session_write_close();

require_once __DIR__ . '/../objects/DriverApiErrorLogger.php';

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
    require_once __DIR__ . '/../objects/DriverFieldPolicy.php';
    require_once __DIR__ . '/../objects/DriverRelatedData.php';

    // 1. รับ Keyword
    $keyword = $_GET['keyword'] ?? '';

    if (!is_string($keyword)) {
        jsonError(400, 'Invalid keyword.');
    }

    $keyword = trim($keyword);

    if (mb_strlen($keyword, 'UTF-8') > 100) {
        jsonError(400, 'Keyword must not exceed 100 characters.');
    }

    // 2. Use the canonical CSV request-key and source-field policy.
    $exportColumns = DriverFieldPolicy::csvColumns();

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
                'Invalid export column.'
            );
        }

        $selectedColumns[$column] = $exportColumns[$column];
    }

    // 5. เชื่อมต่อฐานข้อมูล
    $db = Database::connect('kpattgroup_admin');

    // 6. สร้าง Driver Object
    $driver = new Driver($db);

    // 7. ดึงข้อมูลทั้งหมดตาม Keyword
    $drivers = (new DriverRelatedData(
        Database::connect('kpattgroup_mk'),
        $db
    ))->enrich($driver->getAll($keyword));
    $drivers = array_map(
        [DriverFieldPolicy::class, 'toCsvRow'],
        $drivers
    );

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

            $value = DriverFieldPolicy::csvValue(
                $driverData[$column['field']] ?? null
            );

            // The policy returns formula-safe text and empty strings for null values.
            $row[] = $value;
        }

        fputcsv($output, $row, ',', '"', '');
    }

    // 13. ปิด Output Stream
    fclose($output);
    exit;
} catch (Throwable $e) {

    DriverApiErrorLogger::logFailure('export', $e);

    if (!headers_sent()) {
        jsonError(
            500,
            'Unable to export driver information.'
        );
    }

    exit;
}
