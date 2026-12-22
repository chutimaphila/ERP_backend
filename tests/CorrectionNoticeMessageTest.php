<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/CorrectionNoticeMessage.php';

function cnAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$facts = [
    'event' => CorrectionNoticeMessage::REQUIRED,
    'messageId' => '0b7e5f2a-9c41-4e6d-8a3b-2f1d0c9e8b7a',
    'createdAt' => '2026-12-22T13:21:00+07:00',
    'inspectionId' => 1042,
    'plate' => 'กข 1234',
    'vehicleCode' => 'V001',
    'customer' => ['code' => 'C01', 'shortName' => 'ABC', 'fullName' => 'บริษัทตัวอย่าง จำกัด'],
    'driver' => ['employeeCode' => '001234', 'name' => 'สมมติ ตัวอย่าง'],
    'round' => ['year' => 2026, 'roundNo' => 2, 'month' => 12],
    'correctionNo' => 1,
    'inspectionDate' => '2026-12-22',
    'reinspectionDate' => '2027-01-18',
    'items' => [
        ['itemNo' => 12, 'problemType' => 'ชำรุด', 'description' => 'ไฟหรี่หน้าขวา'],
        ['itemNo' => 14, 'problemType' => 'หมดอายุ', 'description' => '  '],
    ],
    'additions' => [['name' => 'กระจกร้าว', 'description' => null]],
    'inspector' => 'Somsri Tuayang (Guy)',
];

$message = CorrectionNoticeMessage::build($facts);
cnAssert($message['id'] === $facts['messageId'] && $message['category'] === 'MAINTENANCE' && $message['title'] === 'ซ่อมบำรุง', 'Header fields are wrong.');
cnAssert($message['audience'] === ['type' => 'EMPLOYEE', 'codes' => ['001234']], 'Audience must be the regular driver.');
cnAssert($message['body'] === [
    'รถทะเบียน กข 1234 · V001 ตรวจไม่ผ่าน รอแก้ไขครั้งที่ 1',
    'นัดตรวจซ้ำ 18 มกราคม 2027',
    'ระบบไฟส่องสว่าง ไฟถอย ไฟเบรก ไฟเลี้ยว ไฟส่องป้าย (ไฟหรี่หน้าขวา)',
    'สภาพยาง',
    'กระจกร้าว',
], 'Required body is wrong: ' . json_encode($message['body'], JSON_UNESCAPED_UNICODE));
cnAssert($message['sender'] === ['department' => 'ซ่อมบำรุง', 'fullName' => 'Somsri Tuayang (Guy)', 'nickname' => 'Guy', 'employeeCode' => null], 'Sender is wrong.');
cnAssert($message['ref'] === ['type' => 'vehicle-inspection', 'id' => '1042'] && $message['expiresAt'] === null, 'ref/expiresAt is wrong.');
$detail = $message['vehicleInspection'];
cnAssert($detail['round']['label'] === 'รอบการตรวจรถครั้งที่ 2 เดือนธันวาคม 2026', 'Round label is wrong.');
cnAssert($detail['correctionNo'] === 1 && $detail['reinspectionDate'] === '2027-01-18' && count($detail['issues']) === 3, 'Required details are wrong.');
cnAssert($detail['issues'][2] === ['itemNo' => null, 'label' => 'กระจกร้าว', 'problemType' => null, 'description' => null], 'Addition issue is wrong.');
cnAssert(json_encode($message, JSON_UNESCAPED_UNICODE) !== false, 'Message must encode as JSON.');

// passed correction: short body, no issues, no appointment
$done = CorrectionNoticeMessage::build(['event' => CorrectionNoticeMessage::DONE, 'correctionNo' => 2, 'vehicleCode' => null] + $facts);
cnAssert($done['body'] === ['รถทะเบียน กข 1234 ตรวจซ้ำผ่านแล้ว รายการแก้ไขเรียบร้อย', 'วันที่ตรวจ 22 ธันวาคม 2026'], 'Done body is wrong.');
cnAssert($done['vehicleInspection']['issues'] === [] && $done['vehicleInspection']['correctionNo'] === null && $done['vehicleInspection']['reinspectionDate'] === null, 'Done details are wrong.');

// no regular driver: empty audience (the notifier turns it into NO_DRIVER); no appointment yet
$noDriver = CorrectionNoticeMessage::build(['driver' => ['employeeCode' => null, 'name' => null], 'reinspectionDate' => null] + $facts);
cnAssert($noDriver['audience']['codes'] === [] && $noDriver['body'][1] === 'ยังไม่กำหนดวันนัดตรวจซ้ำ', 'No-driver message is wrong.');

// at most 20 body lines, the last one counts the rest; long lines are clipped to 500
$many = [];
for ($i = 1; $i <= 30; $i++) {
    $many[] = ['itemNo' => $i, 'problemType' => 'x', 'description' => str_repeat('ก', 600)];
}
$big = CorrectionNoticeMessage::build(['items' => $many, 'additions' => []] + $facts);
cnAssert(count($big['body']) === 20 && $big['body'][19] === 'และอีก 13 รายการ', 'Body must be capped at 20 lines: ' . end($big['body']));
cnAssert(mb_strlen($big['body'][2], 'UTF-8') === 500, 'Long lines must be clipped to 500 characters.');
cnAssert(count($big['vehicleInspection']['issues']) === 30, 'Structured issues keep every item.');
$exact = CorrectionNoticeMessage::build(['items' => array_slice($many, 0, 18), 'additions' => []] + $facts);
cnAssert(count($exact['body']) === 20 && strpos($exact['body'][19], 'และอีก') !== 0, '18 issues fit without a summary line.');

// helpers
cnAssert(CorrectionNoticeMessage::nickname('Kanokwan Example (Guy)') === 'Guy', 'Nickname not parsed.');
cnAssert(CorrectionNoticeMessage::nickname('IT SUPPORT KHUNGPATTANA') === null && CorrectionNoticeMessage::nickname('A ( )') === null, 'No nickname must give null.');
cnAssert(CorrectionNoticeMessage::thaiDate('2027-01-08') === '8 มกราคม 2027', 'Thai date is wrong.');
cnAssert(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', CorrectionNoticeMessage::uuid()) === 1, 'UUID v4 format is wrong.');
cnAssert(count(CorrectionNoticeMessage::ITEM_LABELS) === 32, 'There must be 32 item labels.');

echo "CorrectionNoticeMessageTest: ok\n";
