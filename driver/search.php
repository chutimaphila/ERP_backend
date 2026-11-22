<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// รับเฉพาะ GET Request
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);

    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed.'
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

// โหลด Database และ Driver Class
require_once __DIR__ . '/../config/erp_database.php';
require_once __DIR__ . '/../objects/Driver.php';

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

try {
    // 1. รับค่า Keyword
    $keyword = trim($_GET['keyword'] ?? '');

    // จำกัดความยาว Keyword
    if (mb_strlen($keyword, 'UTF-8') > 100) {
        sendJsonResponse(400, [
            'success' => false,
            'message' => 'Keyword must not exceed 100 characters.'
        ]);
    }

    // 2. รับค่า Pagination
    $pageInput = $_GET['page'] ?? '1';
    $limitInput = $_GET['limit'] ?? '20';

    // ตรวจสอบ Page
    if (
        !is_string($pageInput) ||
        !ctype_digit($pageInput) ||
        (int) $pageInput < 1
    ) {
        sendJsonResponse(400, [
            'success' => false,
            'message' => 'Page must be a positive integer.'
        ]);
    }

    // ตรวจสอบ Limit
    if (
        !is_string($limitInput) ||
        !ctype_digit($limitInput) ||
        (int) $limitInput < 1
    ) {
        sendJsonResponse(400, [
            'success' => false,
            'message' => 'Limit must be a positive integer.'
        ]);
    }

    $page = (int) $pageInput;
    $limit = (int) $limitInput;

    // จำกัดจำนวนข้อมูลต่อหน้าไม่เกิน 100
    $limit = min($limit, 100);

    // คำนวณ Offset
    $offset = ($page - 1) * $limit;

    // ป้องกันค่าตัวเลขใหญ่เกินไป
    if ($offset < 0 || $offset > PHP_INT_MAX - $limit) {
        sendJsonResponse(400, [
            'success' => false,
            'message' => 'Pagination value is too large.'
        ]);
    }

    // 3. เชื่อมต่อ ERP Database
    $db = Database::connect('kpattgroup_admin');

    // 4. สร้าง Driver Object
    $driver = new Driver($db);

    // 5. นับจำนวนข้อมูลทั้งหมดตาม Keyword
    $total = $driver->count($keyword);

    // 6. ดึงข้อมูลตามหน้าและจำนวนที่กำหนด
    $drivers = $driver->search(
        $keyword,
        $limit,
        $offset
    );

    // 7. คำนวณจำนวนหน้าทั้งหมด
    $totalPages = (int) ceil($total / $limit);

    // 8. ส่ง JSON Response
    sendJsonResponse(200, [
        'success' => true,
        'message' => 'Drivers retrieved successfully.',
        'data' => $drivers,
        'pagination' => [
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'totalPages' => $totalPages
        ]
    ]);
} catch (Throwable $e) {

    // เก็บรายละเอียด Error ไว้ใน Server Log
    error_log(
        '[Driver Search API Error] ' . $e->getMessage()
    );

    // ไม่เปิดเผยรายละเอียดภายในระบบให้ API Client
    sendJsonResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve driver information.'
    ]);
}
