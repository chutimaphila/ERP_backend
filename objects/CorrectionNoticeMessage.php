<?php

declare(strict_types=1);

/**
 * Builds the Driver Support message of a vehicle-inspection correction (docs/driver-notification-contract.md).
 * Pure: every fact comes in, so the text can be tested without a database.
 */
final class CorrectionNoticeMessage
{
    public const REQUIRED = 'CORRECTION_REQUIRED';
    public const DONE = 'CORRECTION_DONE';

    private const MAX_BODY_LINES = 20;
    private const MAX_LINE = 500;

    /** Same 32 labels as ERP_frontend/src/views/vehicleInspection/inspectionChecklist.js: keep both in step. */
    public const ITEM_LABELS = [
        1 => 'ระยะการเปลี่ยนถ่ายน้ำมันเครื่อง เกียร์ เฟืองท้าย', 2 => 'ของเหลวต่าง ๆ', 3 => 'ระบบแอร์',
        4 => 'สายพานหม้อน้ำ สั้น ยาว', 5 => 'สายพานเครื่อง', 6 => 'สายพานคอมแอร์', 7 => 'สายพานไดร์ 12V, 24V',
        8 => 'สภาพตัวถัง', 9 => 'สภาพเครื่องยนต์โดยรวม', 10 => 'ระบบส่งกำลัง', 11 => 'ไฟเตือนหน้าปัด',
        12 => 'ระบบไฟส่องสว่าง ไฟถอย ไฟเบรก ไฟเลี้ยว ไฟส่องป้าย', 13 => 'แตร', 14 => 'สภาพยาง', 15 => 'แรงดันลม',
        16 => 'ทางออกฉุกเฉิน', 17 => 'ประตูขึ้นลง', 18 => 'แบตเตอรี่', 19 => 'ระบบเบรก', 20 => 'ยางปัดน้ำฝน',
        21 => 'ที่นั่งผู้โดยสารมั่นคงแข็งแรง', 22 => 'เข็มขัดนิรภัย', 23 => 'กระจกรอบรถ มองข้าง',
        24 => 'กรวย 2 (Bus) / สามเหลี่ยม 2 (Van)', 25 => 'ค้อนทุบกระจก', 26 => 'ไฟทับทิม / แถบสะท้อนแสง',
        27 => 'ไฟกระพริบ', 28 => 'หมอนหนุนล้อ', 29 => 'ถังดับเพลิง', 30 => 'GPS เครื่องรูด',
        31 => 'กล้องหน้ารถ และกล้องส่องคนขับ', 32 => 'อายุรถไม่เกิน',
    ];

    private const THAI_MONTHS = [
        1 => 'มกราคม', 2 => 'กุมภาพันธ์', 3 => 'มีนาคม', 4 => 'เมษายน', 5 => 'พฤษภาคม', 6 => 'มิถุนายน',
        7 => 'กรกฎาคม', 8 => 'สิงหาคม', 9 => 'กันยายน', 10 => 'ตุลาคม', 11 => 'พฤศจิกายน', 12 => 'ธันวาคม',
    ];

    /**
     * @param array{event:string, messageId:string, createdAt:string, inspectionId:int, plate:string, vehicleCode:?string,
     *   customer:array{code:?string, shortName:?string, fullName:?string}, driver:array{employeeCode:?string, name:?string},
     *   round:array{year:int, roundNo:int, month:int}, correctionNo:?int, inspectionDate:string, reinspectionDate:?string,
     *   items:list<array{itemNo:int, problemType:?string, description:?string}>, additions:list<array{name:string, description:?string}>,
     *   inspector:string} $facts
     * @return array<string, mixed> the message of the contract
     */
    public static function build(array $facts): array
    {
        $required = $facts['event'] === self::REQUIRED;
        $vehicle = 'รถทะเบียน ' . $facts['plate'] . ($facts['vehicleCode'] !== null ? ' · ' . $facts['vehicleCode'] : '');
        $issues = [];
        foreach ($facts['items'] as $item) {
            $issues[] = [
                'itemNo' => $item['itemNo'],
                'label' => self::ITEM_LABELS[$item['itemNo']] ?? ('ข้อ ' . $item['itemNo']),
                'problemType' => $item['problemType'],
                'description' => $item['description'],
            ];
        }
        foreach ($facts['additions'] as $addition) {
            $issues[] = ['itemNo' => null, 'label' => $addition['name'], 'problemType' => null, 'description' => $addition['description']];
        }

        if ($required) {
            $body = [
                $vehicle . ' ตรวจไม่ผ่าน รอแก้ไขครั้งที่ ' . (int) $facts['correctionNo'],
                $facts['reinspectionDate'] !== null ? 'นัดตรวจซ้ำ ' . self::thaiDate($facts['reinspectionDate']) : 'ยังไม่กำหนดวันนัดตรวจซ้ำ',
            ];
            $room = self::MAX_BODY_LINES - count($body);
            foreach ($issues as $index => $issue) {
                if ($index === $room - 1 && count($issues) > $room) {
                    $body[] = 'และอีก ' . (count($issues) - $index) . ' รายการ';
                    break;
                }
                $description = trim((string) $issue['description']);
                $body[] = $issue['label'] . ($description !== '' ? ' (' . $description . ')' : '');
            }
        } else {
            $body = [$vehicle . ' ตรวจซ้ำผ่านแล้ว รายการแก้ไขเรียบร้อย', 'วันที่ตรวจ ' . self::thaiDate($facts['inspectionDate'])];
        }

        $round = $facts['round'];
        return [
            'id' => $facts['messageId'],
            'category' => 'MAINTENANCE',
            'title' => 'ซ่อมบำรุง',
            'body' => array_map([self::class, 'clip'], $body),
            'audience' => ['type' => 'EMPLOYEE', 'codes' => $facts['driver']['employeeCode'] === null ? [] : [$facts['driver']['employeeCode']]],
            'sender' => [
                'department' => 'ซ่อมบำรุง',
                'fullName' => self::clip($facts['inspector'], 200),
                'nickname' => self::nickname($facts['inspector']),
                'employeeCode' => null,
            ],
            'createdAt' => $facts['createdAt'],
            'expiresAt' => null,
            'ref' => ['type' => 'vehicle-inspection', 'id' => (string) $facts['inspectionId']],
            'vehicleInspection' => [
                'event' => $facts['event'],
                'registrationPlate' => $facts['plate'],
                'vehicleCode' => $facts['vehicleCode'],
                'company' => $facts['customer'],
                'driver' => $facts['driver'],
                'round' => [
                    'year' => $round['year'],
                    'roundNo' => $round['roundNo'],
                    'month' => $round['month'],
                    'label' => 'รอบการตรวจรถครั้งที่ ' . $round['roundNo'] . ' เดือน' . self::THAI_MONTHS[$round['month']] . ' ' . $round['year'],
                ],
                'correctionNo' => $required ? (int) $facts['correctionNo'] : null,
                'inspectionDate' => $facts['inspectionDate'],
                'reinspectionDate' => $required ? $facts['reinspectionDate'] : null,
                'issues' => $required ? $issues : [],
            ],
        ];
    }

    /** "Somsri Tuayang (Guy)" → "Guy"; no trailing parentheses → null. Never translated. */
    public static function nickname(string $fullName): ?string
    {
        return preg_match('/\(([^()]+)\)\s*\z/u', $fullName, $match) === 1 && trim($match[1]) !== '' ? trim($match[1]) : null;
    }

    /** 2027-01-18 → "18 มกราคม 2027" (Gregorian year, as the inspection pages show it). */
    public static function thaiDate(string $date): string
    {
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        return $day . ' ' . self::THAI_MONTHS[$month] . ' ' . $year;
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function clip(string $text, int $max = self::MAX_LINE): string
    {
        return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max - 1, 'UTF-8') . '…' : $text;
    }
}
