Canonical URLs use /api/ without a .php suffix. Legacy .php paths remain supported during migration. See api-routing.md for the complete route map and production web-server requirements.

# Driver Support API

เอกสารนี้อธิบาย API แบบ read-only สำหรับเชื่อมต่อระบบ Driver Support กับ ERP backend ใช้ implementation ปัจจุบันเป็นแหล่งอ้างอิง API ทำงานผ่าน backend-to-backend เท่านั้น

## ภาพรวมและการตั้งค่าสำหรับ Local

มี 3 endpoints:

| Endpoint | วัตถุประสงค์ | รูปแบบ `data` |
|---|---|---|
| `GET /api/driver-support/driver` | อ่านข้อมูลพนักงานขับรถและชื่อลูกค้าที่จับคู่ได้ | Object |
| `GET /api/driver-support/vehicle` | อ่านข้อมูลรถจากทะเบียน | Object |
| `GET /api/driver-support/vehicles` | อ่านรถทั้งหมดที่กำหนดให้พนักงานขับรถ | Array |

Base URL สำหรับ local development บนเครื่องเดียวกัน: `http://127.0.0.1:8010`. ตัวอย่างเริ่ม PHP development server จาก repository root:

```sh
php -d display_errors=0 -d log_errors=1 -S 127.0.0.1:8010 -t . router.php
```

`127.0.0.1` รับการเชื่อมต่อจากเครื่องเดียวกันเท่านั้น จึงใช้ URL นี้จากคอมพิวเตอร์ของนักพัฒนาอีกคนไม่ได้

### Environment configuration

ตั้งค่าใน environment ของ PHP process ตาม `.env.example`:

```dotenv
APP_ENV=local
DRIVER_SUPPORT_ENABLED=true
DRIVER_SUPPORT_API_KEY=<64-lowercase-hex-characters>
```

ค่าเริ่มต้นใน template คือ `DRIVER_SUPPORT_ENABLED=false` และไม่มี API key ที่ใช้งานได้ ต้องสร้าง key แบบสุ่ม 64 ตัวอักษร hexadecimal ตัวพิมพ์เล็กและเก็บเป็น secret ใน environment ของ backend ห้ามใส่ key จริงในเอกสารหรือ source control

ระบบ fail closed: ปิดเมื่อ integration ถูก disable; คืน `503` เมื่อเปิดแต่ key หาย/รูปแบบไม่ถูกต้อง, `APP_ENV` ไม่ใช่ `local` หรือ `production`, หรือแหล่งค่า environment ขัดแย้งกัน ค่าที่ตั้งใน environment ต้องสอดคล้องกันระหว่าง `$_ENV`, `$_SERVER` และ `getenv()` เมื่อมีค่าจากหลายแหล่ง

## Service-to-service authentication และข้อกำหนดความปลอดภัย

ทุก request ต้องส่ง header:

```http
X-API-Key: <secret>
Accept: application/json
```

ใช้ `X-API-Key` เท่านั้น ระบบตรวจ key ด้วยการเปรียบเทียบแบบ constant-time และปฏิเสธ header ที่ขาด ไม่ถูกแบบ หรือกำกวม ห้ามส่ง key ใน query string, URL, browser code, mobile app หรือ frontend ใด ๆ เก็บ key ใน secret manager/environment ของ consuming backend และจำกัดผู้ที่อ่านได้ การยืนยันตัวตนนี้ระบุ service ที่เรียกเท่านั้น ไม่ได้แทนการตรวจสิทธิ์ของผู้ขับรถในระบบ consuming backend

Consuming backend ต้องตรวจ session/token และสิทธิ์ผู้ใช้ก่อนเรียก API และต้องได้ `EMPLOYEE_CODE` จากตัวตนผู้ขับรถที่ผ่านการยืนยันแล้ว ห้ามเชื่อรหัสพนักงานที่ frontend ส่งมาโดยตรงเพื่อเลือกอ่านข้อมูล

Driver Support ปิดโดยค่าเริ่มต้นและรองรับ `APP_ENV=local` และ `APP_ENV=production` เมื่อ integration เปิดโดยชัดแจ้งและกำหนดค่า valid ทุก query อ่านข้อมูล ERP แบบ read-only ก่อนเปิด production ต้องได้รับอนุมัติและกำหนด HTTPS enforcement, trusted reverse proxy (ห้ามเชื่อ forwarded headers ที่ไม่ trusted), network restrictions, rate limiting, secret provisioning/rotation/revocation, least-privilege database account, consumer-side driver authorization และ duplicate-header handling ที่ web server/proxy

## รูปแบบ request และ response ร่วม

- รองรับ `GET` เท่านั้น
- ส่งพารามิเตอร์ใน query string โดยใช้ชื่อและตัวพิมพ์ตามที่ระบุ
- พารามิเตอร์ต้องเป็น string, ไม่ว่างหรือมีแต่ whitespace, เป็น UTF-8 และไม่มี control characters; รหัสพนักงานต้องไม่มี whitespace หัว/ท้าย
- `EMPLOYEE_CODE` ยาวได้ไม่เกิน 6 ตัวอักษร Unicode; `LICENSE_PLATE` ไม่เกิน 50 ตัวอักษร Unicode
- การส่งพารามิเตอร์ซ้ำหรือรูปแบบ array เช่น `EMPLOYEE_CODE[]=...` ถูกปฏิเสธ
- รหัสเป็น string เพื่อรักษาเลขศูนย์นำหน้า
- Response เป็น JSON UTF-8 พร้อม `Content-Type: application/json; charset=utf-8` และ `Cache-Control: no-store`
- วันที่ serialize เป็น `YYYY-MM-DD`; ค่าว่าง/ไม่มีข้อมูลเป็น JSON `null`

รูปแบบ success:

```json
{
  "status": "success",
  "message": "Data retrieved successfully.",
  "data": {}
}
```

รูปแบบ error:

```json
{
  "status": "error",
  "message": "Driver not found."
}
```

## API 1 — Driver Information

`GET /api/driver-support/driver?EMPLOYEE_CODE=<code>`

อ่านได้เฉพาะพนักงานที่มีอยู่ เป็นผู้ขับรถตามตำแหน่งที่ระบบกำหนด และยังไม่ลาออก (`RESIGN IS NULL`) หากไม่พบหรือไม่เข้าเกณฑ์จะตอบ `404` ด้วยข้อความเดียวกัน `Driver not found.`

ระบบค้นหาลูกค้าจาก `employee_mt.M_CUSTOMER` ไปยัง `customer_data.CODE` หากไม่มีรหัสลูกค้าหรือไม่มี customer ที่ตรงกัน จะคืน `CUSTOMER_FULL_NAME` และ `CUSTOMER_SHORT_NAME` เป็น `null` หากพบ customer code ซ้ำที่มีชื่อคู่เดียวกัน จะใช้ค่านั้น; หากค่าชื่อของรหัสซ้ำขัดแย้งกัน จะคืนชื่อทั้งสองเป็น `null` แทนการเลือกข้อมูลโดยพลการ

`data` มี 10 fields ตามลำดับ:

| Field | ชนิด/ความหมาย |
|---|---|
| `EMPLOYEE_CODE` | string; รหัสพนักงาน คงเลขศูนย์นำหน้า |
| `TITLE_NAME` | string หรือ `null`; คำนำหน้า |
| `FNAME` | string หรือ `null`; ชื่อ |
| `LNAME` | string หรือ `null`; นามสกุล |
| `M_CUSTOMER` | string หรือ `null`; รหัสลูกค้าจาก employee record |
| `RESIGN` | `null` สำหรับผลลัพธ์ที่ผ่าน eligibility เนื่องจาก query กรอง `RESIGN IS NULL` |
| `DRIVER_LC_EXP` | string วันที่ `YYYY-MM-DD` หรือ `null`; วันหมดอายุใบขับขี่ |
| `HEALTHCHECKUP_DATE` | string วันที่ `YYYY-MM-DD` หรือ `null`; วันตรวจสุขภาพ |
| `CUSTOMER_FULL_NAME` | string หรือ `null`; ชื่อเต็มจาก customer mapping |
| `CUSTOMER_SHORT_NAME` | string หรือ `null`; ชื่อย่อจาก customer mapping |

ตัวอย่าง fictional response:

```json
{
  "status": "success",
  "message": "Data retrieved successfully.",
  "data": {
    "EMPLOYEE_CODE": "001234",
    "TITLE_NAME": "คุณ",
    "FNAME": "สมมติ",
    "LNAME": "ตัวอย่าง",
    "M_CUSTOMER": "C0001",
    "RESIGN": null,
    "DRIVER_LC_EXP": "2030-12-31",
    "HEALTHCHECKUP_DATE": null,
    "CUSTOMER_FULL_NAME": "บริษัทตัวอย่าง จำกัด",
    "CUSTOMER_SHORT_NAME": "ลูกค้าตัวอย่าง"
  }
}
```

## API 2 — Vehicle Information

`GET /api/driver-support/vehicle?LICENSE_PLATE=<plate>`

ค้นหาด้วย `vehicles_data.VH_REGIS_PLATE` ไม่ใช่ `VH_CODE` ไม่มีการกรอง factory หรือสถานะรถ หากไม่พบทะเบียน ตอบ `404` พร้อม `Vehicle not found.` หากพบข้อมูลทะเบียนซ้ำ ระบบปฏิเสธผลลัพธ์และตอบข้อผิดพลาดทั่วไป `500` เพื่อไม่เลือก record โดยพลการ

`data` มี 9 fields:

| Field | ชนิด/ความหมาย |
|---|---|
| `VH_CODE` | string หรือ `null`; รหัสรถ |
| `DRIVER_CODE` | string หรือ `null`; รหัสผู้ขับที่กำหนดให้รถ |
| `INRC_NAME` | string หรือ `null`; บริษัทประกันภัย |
| `INRC_POLICY_NO` | string หรือ `null`; เลขกรมธรรม์ประกันภัย |
| `INRC_EXP_DATE` | string วันที่ `YYYY-MM-DD` หรือ `null`; วันหมดอายุประกันภัย |
| `ACT_POLICY_NO` | string หรือ `null`; เลขกรมธรรม์ประกันภัยภาคบังคับ |
| `ACT_EXP_DATE` | string วันที่ `YYYY-MM-DD` หรือ `null`; วันหมดอายุประกันภาคบังคับ |
| `TAX_EXP_DATE` | string วันที่ `YYYY-MM-DD` หรือ `null`; วันหมดภาษีรถ |
| `VH_CHECKUP_DATE` | string วันที่ `YYYY-MM-DD` หรือ `null`; วันตรวจสภาพรถ |

ตัวอย่าง fictional response:

```json
{
  "status": "success",
  "message": "Data retrieved successfully.",
  "data": {
    "VH_CODE": "VH0001",
    "DRIVER_CODE": "001234",
    "INRC_NAME": "บริษัทประกันตัวอย่าง",
    "INRC_POLICY_NO": "POLICY-EXAMPLE-01",
    "INRC_EXP_DATE": "2030-06-30",
    "ACT_POLICY_NO": null,
    "ACT_EXP_DATE": null,
    "TAX_EXP_DATE": "2030-09-30",
    "VH_CHECKUP_DATE": "2030-03-31"
  }
}
```

## API 3 — Assigned Vehicles

`GET /api/driver-support/vehicles?EMPLOYEE_CODE=<code>`

ใช้ eligibility เดียวกับ API 1 ก่อนค้นรถจาก `vehicles_data.DRIVER_CODE` หากพนักงานไม่พบ/ไม่ใช่ผู้ขับ/ลาออก จะตอบ `404 Driver not found.` ผู้ขับที่ผ่าน eligibility แต่ไม่มีรถจะได้ `200` และ `data: []` รถหนึ่งคันจะได้ array หนึ่งรายการ และหลายคันจะได้หลายรายการ เรียงตาม `VH_CODE` แล้ว `VH_REGIS_PLATE` จากน้อยไปมาก

แต่ละรายการมี 10 fields: 9 fields ของ API 2 ตามลำดับเดิม แล้วตามด้วย `LICENSE_PLATE` (string หรือ `null`) จาก `VH_REGIS_PLATE`.

ตัวอย่าง fictional response ที่มีรถสองคัน:

```json
{
  "status": "success",
  "message": "Data retrieved successfully.",
  "data": [
    {
      "VH_CODE": "VH0001",
      "DRIVER_CODE": "001234",
      "INRC_NAME": null,
      "INRC_POLICY_NO": null,
      "INRC_EXP_DATE": null,
      "ACT_POLICY_NO": "ACT-EXAMPLE-01",
      "ACT_EXP_DATE": "2030-05-31",
      "TAX_EXP_DATE": null,
      "VH_CHECKUP_DATE": "2030-03-31",
      "LICENSE_PLATE": "กข-0001"
    },
    {
      "VH_CODE": "VH0002",
      "DRIVER_CODE": "001234",
      "INRC_NAME": "บริษัทประกันตัวอย่าง",
      "INRC_POLICY_NO": "POLICY-EXAMPLE-02",
      "INRC_EXP_DATE": "2030-08-31",
      "ACT_POLICY_NO": null,
      "ACT_EXP_DATE": null,
      "TAX_EXP_DATE": "2030-10-31",
      "VH_CHECKUP_DATE": null,
      "LICENSE_PLATE": "คง-0002"
    }
  ]
}
```

กรณีไม่มีรถ `data` เป็น array ว่าง ไม่ใช่ `404`:

```json
{
  "status": "success",
  "message": "Data retrieved successfully.",
  "data": []
}
```

## HTTP status และ error messages

| Status | Message | เงื่อนไข |
|---|---|---|
| `200` | `Data retrieved successfully.` | อ่านข้อมูลสำเร็จ; API 3 อาจได้ array ว่าง |
| `400` | `Invalid or missing EMPLOYEE_CODE.` | รหัสพนักงานขาด/ไม่ผ่าน validation หรือเกินความยาว |
| `400` | `Invalid or missing LICENSE_PLATE.` | ทะเบียนขาด/ไม่ผ่าน validation หรือเกินความยาว |
| `400` | `Invalid or duplicate request parameter.` | มี query parameter ซ้ำหรือใช้ array syntax |
| `401` | `Service authentication failed.` | API key ขาด ผิดรูปแบบ ไม่ตรง หรือ header กำกวม |
| `403` | `Service permission denied.` | service identity ไม่มี permission สำหรับ route; permission ของ service ไม่ครอบคลุม route |
| `404` | `Driver not found.` | ไม่พบพนักงาน หรือพนักงานไม่ผ่าน eligibility |
| `404` | `Vehicle not found.` | ไม่พบทะเบียนรถ |
| `405` | `Method not allowed.` | ใช้ method อื่นที่ไม่ใช่ GET; response ระบุ `Allow: GET` |
| `500` | `Unable to retrieve Driver Support data.` | query/database failure หรือข้อมูลซ้ำ/ผิดรูปแบบที่ระบบไม่สามารถตอบได้อย่างปลอดภัย |
| `503` | `Driver Support integration is unavailable.` | integration ปิด, configuration/key ไม่พร้อมหรือผิดรูปแบบ, environment ไม่ใช่ local/production หรือ environment sources ขัดแย้งกัน |

## ตัวอย่างเรียกใช้งาน

### Postman

สร้าง environment เฉพาะ backend integration:

- `driverSupportBaseUrl`: `http://127.0.0.1:8010`
- `driverSupportApiKey`: ตั้งเป็น secret value ใน Postman และห้าม export/share ค่านั้น

เลือก method `GET`, ใช้ URL endpoint ข้างต้น, ใส่ query parameter ที่ตรงกับ endpoint และตั้ง `X-API-Key` เป็น `{{driverSupportApiKey}}`; เพิ่ม `Accept: application/json` เพื่อระบุรูปแบบที่ต้องการ

### cURL

ใช้ placeholder แล้วแทนค่าจาก secret store ใน backend environment; อย่าวาง key จริงลง shell history หรือแชร์ command ที่มี key:

```sh
curl --get 'http://127.0.0.1:8010/api/driver-support/driver' \
  --data-urlencode 'EMPLOYEE_CODE=<authenticated-driver-code>' \
  --header 'X-API-Key: <secret-from-backend-environment>' \
  --header 'Accept: application/json'
```

```sh
curl --get 'http://127.0.0.1:8010/api/driver-support/vehicle' \
  --data-urlencode 'LICENSE_PLATE=<plate>' \
  --header 'X-API-Key: <secret-from-backend-environment>' \
  --header 'Accept: application/json'
```

```sh
curl --get 'http://127.0.0.1:8010/api/driver-support/vehicles' \
  --data-urlencode 'EMPLOYEE_CODE=<authenticated-driver-code>' \
  --header 'X-API-Key: <secret-from-backend-environment>' \
  --header 'Accept: application/json'
```

## แนวทางการเชื่อมต่อ

1. ผู้ใช้ยืนยันตัวตนกับ consuming application และ backend ตรวจสิทธิ์การเข้าถึงข้อมูลของผู้ใช้นั้น
2. Backend ใช้ driver identity ที่ผ่านการยืนยันเพื่อหา `EMPLOYEE_CODE`; ไม่รับรหัสเป้าหมายจาก frontend เป็นแหล่งสิทธิ์
3. Backend เรียก endpoint ด้วย `GET`, `X-API-Key` จาก secret storage และ timeout ที่เหมาะสม
4. ตรวจ HTTP status และ JSON `status` ก่อนใช้ `data`; handle `404`, `503` และ transient `500` ตามนโยบายของระบบ consuming
5. คงรหัสเป็น string และจัดการ JSON `null` โดยไม่แปลงเป็นข้อความ `"null"`; แสดง/จัดรูปแบบวันที่ตาม `YYYY-MM-DD`
6. หลีกเลี่ยงการบันทึก API key, response ส่วนบุคคล หรือเลขกรมธรรม์ใน application logs

## ข้อจำกัดและเงื่อนไขก่อน Production

- โค้ดปัจจุบันเปิดให้ใช้เฉพาะ `APP_ENV=local`; การตั้ง environment อื่นตอบ `503` โดยตั้งใจ
- PHP development server ที่ bind `127.0.0.1` ใช้ได้เฉพาะเครื่องเดียวกัน ไม่ใช่ URL สำหรับทดสอบข้ามเครื่อง
- API key เป็น service-level credential และ API key เป็น service credential ไม่ใช่ driver credential; consuming backend ต้องตรวจ driver-level authorization และผูก EMPLOYEE_CODE กับ identity ที่ยืนยันแล้ว; consuming backend ต้องบังคับ driver-level authorization เอง
- API 2 ค้นตามทะเบียนโดยไม่มี factory หรือ vehicle status filter; API 3 คืนรายการตาม `DRIVER_CODE` โดยไม่มี factory/status filter
- ก่อน production ต้องอนุมัติ deployment architecture และ network exposure, TLS, secret provisioning/rotation, database grants, monitoring/log redaction, authorization policy และ duplicate-header enforcement ของ web server/reverse proxy
- เอกสารนี้ไม่อนุมัติ production deployment และไม่กำหนด hostname, key หรือ production environment values

