# GPS Admin Vehicle API

API สำหรับระบบ GPS Admin ใช้อ่านและแก้ไขข้อมูลยานพาหนะ (เบอร์รถ ทะเบียน จังหวัด พขร และเบอร์โทร พขร)

- Base URL: `https://kpattgroup.com/new-erp/api`
- รูปแบบข้อมูล: JSON (UTF-8)
- การยืนยันตัวตน: ส่ง header `X-API-Key: <key>` มากับทุก request (ขอ key จากทีม NEWERP)

> **สำคัญ:** ต้องเรียก API จากโค้ดฝั่ง server ของ GPS Admin เท่านั้น (เช่น PHP ใช้ cURL) ห้ามใส่ key ไว้ใน JavaScript หรือ HTML ที่ส่งไปให้เบราว์เซอร์ เพราะใครเปิดเว็บก็จะเห็น key และเอาไปแก้ข้อมูลรถได้ API นี้ไม่เปิด CORS เบราว์เซอร์จึงเรียกตรงไม่ได้อยู่แล้ว

## ฟิลด์

| ฟิลด์ | ความหมาย | แก้ได้ | ข้อจำกัด |
|---|---|---|---|
| `ID` | รหัสรถในระบบ (ใช้อ้างอิงตอนแก้ไข) | ไม่ได้ | |
| `VH_CODE` | เบอร์รถ | ได้ | ไม่เกิน 15 ตัวอักษร ส่งค่าว่างได้ |
| `VH_REGIS_PLATE` | ทะเบียน | ได้ | ไม่เกิน 50 ตัวอักษร ห้ามว่าง |
| `VH_REGIS_PROVINCE` | จังหวัดทะเบียน | ได้ | ไม่เกิน 50 ตัวอักษร ส่งค่าว่างได้ |
| `DRIVER_CODE` | รหัสพนักงาน พขร | **ไม่ได้ (แสดงอย่างเดียว)** | |
| `DRIVER_NAME` | ชื่อ พขร | ได้ | ไม่เกิน 100 ตัวอักษร ส่งค่าว่างจะเก็บเป็น `null` |
| `TEL` | เบอร์โทร พขร (จากข้อมูลพนักงาน) | ได้ | ไม่เกิน 11 ตัวอักษร |

- ทะเบียน + จังหวัด ต้องไม่ซ้ำกับรถคันอื่น
- `TEL` เป็นข้อมูลของพนักงานที่มี `EMPLOYEE_CODE` ตรงกับ `DRIVER_CODE` ของรถ (เฉพาะพนักงานที่ยังไม่ลาออก)
  - ถ้ารถไม่มี `DRIVER_CODE` หรือรหัสนั้นตรงกับพนักงานมากกว่าหนึ่งคน `TEL` จะเป็น `null` และแก้ไม่ได้
  - การแก้ `TEL` คือแก้เบอร์ในข้อมูลพนักงานคนนั้น ทุกระบบที่ใช้ข้อมูลพนักงานจะเห็นเบอร์ใหม่ด้วย
- ช่องว่างหน้าและหลังข้อความจะถูกตัดออก และห้ามมีอักขระควบคุม เช่น ขึ้นบรรทัดใหม่

## 1. รายการรถทั้งหมด

`GET /vehicle/gps-vehicles?page=1&per_page=100`

| พารามิเตอร์ | ค่าเริ่มต้น | หมายเหตุ |
|---|---|---|
| `page` | 1 | เริ่มที่ 1 |
| `per_page` | 100 | สูงสุด 500 |

เรียงตาม `ID` จากน้อยไปมาก

```json
{
  "status": "success",
  "data": {
    "items": [
      {
        "ID": 123,
        "VH_CODE": "635",
        "VH_REGIS_PLATE": "นค-635",
        "VH_REGIS_PROVINCE": "ตัวอย่าง",
        "DRIVER_CODE": "000001",
        "DRIVER_NAME": "ชื่อ ตัวอย่าง",
        "TEL": "080-0000000"
      }
    ],
    "page": 1,
    "per_page": 100,
    "total": 1
  }
}
```

ถ้าต้องการรถทุกคัน ให้วนเพิ่ม `page` ไปจนได้รถครบ `total` คัน

## 2. รถหนึ่งคัน

`GET /vehicle/gps-vehicle?id=123`

ตอบ `{"status":"success","data":{...}}` โดยฟิลด์ใน `data` เหมือนแต่ละรายการในข้อ 1 ถ้าไม่พบรถตอบ 404

## 3. แก้ไขรถ

`PATCH /vehicle/gps-vehicle` พร้อม header `Content-Type: application/json`

ส่ง `ID` (เป็นตัวเลข ไม่ใช่ข้อความ) และส่งเฉพาะฟิลด์ที่ต้องการแก้ อย่างน้อยหนึ่งฟิลด์ ฟิลด์ที่ไม่ได้ส่งจะไม่ถูกเปลี่ยน

```json
{ "ID": 123, "VH_REGIS_PLATE": "นค-636", "DRIVER_NAME": "ชื่อ ใหม่", "TEL": "081-1111111" }
```

ถ้าสำเร็จจะตอบ 200 พร้อมข้อมูลรถหลังแก้ไข ทุกฟิลด์ในคำขอเดียวถูกบันทึกพร้อมกัน ถ้ามีฟิลด์ใดผิดพลาดจะไม่มีอะไรถูกบันทึกเลย

```json
{ "status": "success", "message": "Vehicle updated.", "data": { "ID": 123, "VH_REGIS_PLATE": "นค-636", "...": "..." } }
```

## รหัสตอบกลับ

ทุกกรณีที่ผิดพลาดจะตอบเป็น `{"status":"error","message":"..."}`

| HTTP | ความหมาย |
|---|---|
| 200 | สำเร็จ |
| 400 | พารามิเตอร์หรือ JSON ไม่ถูกรูปแบบ |
| 401 | ไม่มี `X-API-Key` หรือ key ผิด |
| 404 | ไม่พบรถ |
| 405 | method ไม่ถูกต้อง |
| 409 | ทะเบียน + จังหวัด ซ้ำกับรถคันอื่น |
| 413 | body ใหญ่เกิน 16 KB |
| 415 | ไม่ได้ส่ง `Content-Type: application/json` |
| 422 | ข้อมูลไม่ผ่านเงื่อนไข เช่น ส่ง `DRIVER_CODE` มา, ส่งฟิลด์ที่แก้ไม่ได้, ยาวเกินกำหนด, หรือแก้ `TEL` ของรถที่ไม่มีพนักงานตรงกับ `DRIVER_CODE` |
| 500 | ระบบขัดข้อง |
| 503 | API ยังไม่เปิดใช้งาน |

## ตัวอย่าง

cURL:

```bash
curl -H "X-API-Key: $GPS_KEY" "https://kpattgroup.com/new-erp/api/vehicle/gps-vehicles?page=1&per_page=100"

curl -X PATCH -H "X-API-Key: $GPS_KEY" -H "Content-Type: application/json" \
  -d '{"ID":123,"TEL":"081-1111111"}' \
  "https://kpattgroup.com/new-erp/api/vehicle/gps-vehicle"
```

PHP (ฝั่ง server ของ GPS Admin):

```php
function newerpVehicleApi(string $method, string $path, ?array $body = null): array
{
    $ch = curl_init('https://kpattgroup.com/new-erp/api' . $path);
    $headers = ['X-API-Key: ' . getenv('NEWERP_GPS_API_KEY'), 'Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode((string) $raw, true)];
}

$list = newerpVehicleApi('GET', '/vehicle/gps-vehicles?page=1&per_page=100');
$result = newerpVehicleApi('PATCH', '/vehicle/gps-vehicle', ['ID' => 123, 'DRIVER_NAME' => 'ชื่อ ใหม่']);
```

## สำหรับทีม NEWERP (ตั้งค่าและดูแล)

- `.env`: ตั้ง `GPS_ADMIN_API_ENABLED=true` และ `GPS_ADMIN_API_KEY` เป็น hex ตัวเล็ก 64 ตัว (สร้างด้วย `php -r "echo bin2hex(random_bytes(32));"`) ถ้าไม่ได้ตั้งหรือตั้งผิดรูปแบบ API จะตอบ 503
- ถ้า key รั่ว ให้เปลี่ยน key ใน `.env` แล้วส่ง key ใหม่ให้ GPS Admin
- การอ่านใช้ read connection (`kpattgroup_admin`) การแก้ไขใช้ `Database::connectVehicleWrite()` ซึ่งต้องมีสิทธิ์ SELECT และ UPDATE บน `vehicles_data` และ `employee_mt` (สิทธิ์เดียวกับที่ vehicle.update และ employee.update ใช้อยู่แล้ว)
- การแก้ไขจะตั้ง `UDATE` ของแถวที่ถูกแก้ และเขียน log `[GPS Admin API] Vehicle <ID> updated: <ชื่อฟิลด์>` โดยไม่บันทึกค่าที่แก้
- โค้ด: `objects/GpsVehicleApi.php`, `objects/GpsVehicleRepository.php`, `vehicle/gps-vehicle*.php`; tests: `tests/GpsVehicle*Test.php` (ส่วน repository ต้องตั้ง `NEWERP_SYNTHETIC_MARIADB_PORT`)
- ข้อยกเว้นที่ตั้งใจ: API นี้แก้ทะเบียนและจังหวัดได้ แม้ `PUT /api/vehicle/update` จะห้ามแก้สองฟิลด์นี้ (ผู้ใช้อนุมัติ 2026-12-23)
