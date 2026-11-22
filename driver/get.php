<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

/**
 * ส่ง JSON Response
 */
function sendJsonResponse(
    int $statusCode,
    array $response
): void {
    http_response_code($statusCode);

    echo json_encode(
        $response,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// รับเฉพาะ GET Request
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJsonResponse(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

try {
    // โหลด Database และ Driver Class
    require_once __DIR__ . '/../config/erp_database.php';
    require_once __DIR__ . '/../objects/Driver.php';

    // 1. รับ EMPLOYEE_CODE
    $employeeCode = $_GET['employee_code'] ?? '';

    // ตรวจสอบชนิดข้อมูล
    if (!is_string($employeeCode)) {
        sendJsonResponse(400, [
            'success' => false,
            'message' => 'Invalid employee_code.'
        ]);
    }

    $employeeCode = trim($employeeCode);

    // ตรวจสอบค่าว่าง
    if ($employeeCode === '') {
        sendJsonResponse(400, [
            'success' => false,
            'message' => 'Employee code is required.'
        ]);
    }

    // ตรวจสอบความยาวตาม Schema EMPLOYEE_CODE varchar(6)
    if (strlen($employeeCode) > 6) {
        sendJsonResponse(400, [
            'success' => false,
            'message' => 'Employee code must not exceed 6 characters.'
        ]);
    }

    // 2. เชื่อมต่อฐานข้อมูล ERP
    $db = Database::connect('kpattgroup_admin');

    // 3. สร้าง Driver Object
    $driver = new Driver($db);

    // 4. ค้นหาคนขับด้วยรหัสพนักงาน
    $result = $driver->getByCode($employeeCode);

    // 5. กรณีไม่พบข้อมูล
    if ($result === false) {
        sendJsonResponse(404, [
            'success' => false,
            'message' => 'Driver not found.'
        ]);
    }

    // 6. ส่งข้อมูลกลับ
    sendJsonResponse(200, [
        'success' => true,
        'message' => 'Driver retrieved successfully.',
        'data' => $result
    ]);
} catch (Throwable $e) {

    // บันทึก Error ไว้ใน Server Log
    error_log(
        '[Driver Get API Error] ' . $e->getMessage()
    );

    sendJsonResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve driver information.'
    ]);
}
