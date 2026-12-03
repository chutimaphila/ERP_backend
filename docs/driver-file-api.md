# SAFE-OP — API รูปพนักงานและเอกสารตรวจสุขภาพ

> Criminal record and driving license retrieval are described in the `Employee Document Retrieval` section below. Their ERP paths and query parameter names were developer-provided; they have not been runtime-verified.

## ขอบเขตและสถานะ

รองรับรูปโปรไฟล์, PDF ตรวจสุขภาพ, Criminal Record และ Driving License ผ่าน fixed file routes โดย Backend อ่าน reference จาก `kpattgroup_admin.employee_mt` เมื่อมีคำขอเท่านั้น ไม่รองรับเอกสารบัตรประชาชน และไม่ส่ง reference หรือ upstream URL ผ่าน JSON, CSV, Driver Support หรือ log

| ประเภท | ERP File API ที่ IT ระบุ |
|---|---|
| ตรวจสุขภาพ | `GET {ERP_API_BASE_URL}/api/download/employee_healthcheckup?healthcheck_file={HEALTHCHECKUP_NAME}` |
| รูปพนักงาน | `GET {ERP_API_BASE_URL}/api/download/employee_profile?profile={PROFILEIMAGE_NAME}` |

Backend กำหนด path/parameter เองและ encode query ตาม RFC 3986 ผู้ใช้เลือก upstream URL หรือชื่อไฟล์เองไม่ได้ Automated tests ใช้ transport และไฟล์จำลองเท่านั้น การยืนยันการเปิดไฟล์จริงต้องทดสอบผ่าน Local ERP ที่ได้รับอนุญาต โดยตั้ง `ERP_API_BASE_URL` ให้ชี้ Local ERP ก่อน และห้ามใช้ Production จาก workstation

## วิธีเรียก API

```http
GET /api/download/employee_healthcheckup?healthcheck_file={CODE}
GET /api/download/employee_profile?profile={CODE}
```

The previous `/api/driver/health-check-document?code={CODE}` and `/api/driver/profile-image?code={CODE}` paths remain available for compatibility.

ใช้ `CODE` ของคนขับ ไม่ใช่ `EMPLOYEE_CODE` ระบบตรวจขอบเขตคนขับที่ยังทำงานอยู่และอ่านเฉพาะ reference ที่ต้องการด้วย prepared statement หากพบ CODE ซ้ำในขอบเขตจะปฏิเสธ ไม่เลือกแถวแรกเอง

เมื่อสำเร็จจะคืน binary โดยตรง:

- PDF: `Content-Type: application/pdf`, filename `employee-health-check.pdf`, disposition `attachment`
- รูป: `image/jpeg`, `image/png` หรือ `image/webp`, filename มี extension ตรงชนิดไฟล์, disposition `inline`
- ทั้งสองใช้ `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff` และ Content-Length หลังตรวจสอบไฟล์

## การอนุญาตใน Local

ต้องได้รับอนุมัติจาก IT และตั้งค่าต่อไปนี้ใน `.env` จริงที่ไม่อยู่ใน Git:

```dotenv
APP_ENV=local
ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true
DRIVER_FILE_INTEGRATION_ENABLED=true
DRIVER_FILE_LOCAL_M365_TENANT_ID=<IT-approved tenant GUID>
DRIVER_FILE_LOCAL_M365_OBJECT_ID=<IT-approved test account object GUID>
ERP_API_BASE_URL=<HTTPS origin of the authorized local ERP clone>
```

ต้องเรียกจาก loopback มี Local Microsoft Profile Session ที่ยังไม่หมดอายุ และ tenant/object ID ที่ตรวจสอบแล้วตรงกับ allowlist ทั้งคู่ หากค่าหาย ผิดรูปแบบ หรือขัดแย้งกันจะปฏิเสธ ห้ามใช้ email, domain, role หรือข้อมูลที่ frontend ส่งมาเป็นหลักฐานสิทธิ์ ดู [Account Profile API](account-profile-api.md)

สิทธิ์นี้จำกัดเฉพาะสอง File API ไม่สร้าง ERP session และไม่ให้สิทธิ์ API อื่น Driver Support API key ก็ใช้แทนสิทธิ์นี้ไม่ได้

## HTTP Status และ Error Contract

| HTTP | `data.code` | ความหมาย |
|---|---|---|
| 400 | `INVALID_REQUEST` | Query parameter หรือ CODE ไม่ถูกต้อง/กำกวม |
| 401 | `AUTHENTICATION_REQUIRED` | ไม่มี Local Profile Session ที่ถูกต้อง หรือ Production standalone session/eligibility ไม่ผ่าน |
| 403 | `LOCAL_ACCESS_ONLY` / `PERMISSION_DENIED` | ไม่ใช่ loopback, Local identity ไม่ตรง allowlist หรือ Production role ไม่มี `driver.read` |
| 404 | `FILE_NOT_FOUND` | ไม่พบคนขับ/reference/ไฟล์ต้นทาง |
| 405 | `METHOD_NOT_ALLOWED` | ไม่ใช่ GET; มี `Allow: GET` |
| 409 | `DRIVER_REFERENCE_AMBIGUOUS` | พบ CODE ที่เข้าเกณฑ์มากกว่าหนึ่งแถว |
| 500 | `FILE_UNAVAILABLE` | Internal/reference/database failure; message `Requested file is unavailable.` |
| 502 | `FILE_UNAVAILABLE` | Upstream error, MIME/signature ไม่ตรง, format ไม่รองรับ หรือ transfer ล้มเหลว |
| 503 | `FILE_INTEGRATION_UNAVAILABLE` / `FILE_ACCESS_UNAVAILABLE` | Integration ปิด หรือ Production authentication/config/database dependency ไม่พร้อม |

```json
{"status":"error","message":"<safe message>","data":{"code":"<stable error code>"}}
```

Error ใช้ `Cache-Control: private, no-store` ไม่ส่ง body, headers, cookies, filename หรือรายละเอียด transport จาก ERP กลับให้ผู้เรียก

## ข้อจำกัดการรับไฟล์

| ไฟล์ | MIME ที่อนุญาต | ขนาดสูงสุด | Timeout |
|---|---|---:|---:|
| PDF | `application/pdf` | 20 MiB | 30 วินาที |
| รูป | `image/jpeg`, `image/png`, `image/webp` | 5 MiB | 15 วินาที |
| ทุกคำขอ | ตรวจ TLS; ไม่ follow redirect | — | Connect timeout 5 วินาที |

เป็นข้อจำกัดของ SAFE-OP ไม่ใช่ข้อจำกัด ERP ที่ยืนยันแล้ว ระบบจำกัด buffer และตรวจ MIME กับ file signature ปฏิเสธ HTML, JSON, SVG, executable และ format ที่ไม่รองรับ ไม่บันทึกไฟล์ลง storage ตรวจ marker ของ PDF active actions บางรูปแบบ แต่ไม่ใช่ structural PDF sanitizer และไม่รับประกันการตรวจ compressed/obfuscated content

## Production — งานที่ IT ต้องดำเนินการ

`DRIVER_FILE_INTEGRATION_ENABLED` มีค่าเริ่มต้น false สำหรับทั้ง Local และ Production เมื่อตั้ง true ใน Production จะผ่าน feature gate แล้วต้องผ่าน standalone ERP session, การ refresh identity/eligibility/role และ `driver.read` ก่อนอ่าน reference หรือเรียก upstream; config authentication ไม่พร้อมตอบ 503, ไม่มี/หมดอายุ session ตอบ 401, และ role ไม่ได้รับอนุญาตตอบ 403

สิทธิ์ `driver.read` ตรงกับ role `Admin`, `AdminIT` และ `Safety` เท่านั้น โดยใช้ exact role name; role อื่นถูกปฏิเสธ การ login เองยังไม่จำกัด role

Production eligibility ตั้งค่าเริ่มต้นเป็น `deny_all`; IT อาจกำหนด `mapped_user` ได้หลังอนุมัติว่า unique verified ERP identity mapping เพียงพอต่อ eligibility โดยต้องรับทราบว่า schema ไม่มี account-status field การเปิด `DRIVER_FILE_INTEGRATION_ENABLED` เพียงค่าเดียวไม่เปิดการเข้าถึงโดยสมบูรณ์: ต้องเปิด standalone authentication ตาม approval และผ่าน session, eligibility, mapping, `driver.read` และ file feature gate ก่อน ตัว `ErpFileClient` คง transport/endpoint/TLS behavior เดิมและไม่เพิ่ม upstream credential; ต้องยืนยันกับ IT ว่า ERP file endpoints มี authentication/authorization ที่เหมาะกับ deployment model ก่อนเปิด Production file access

ก่อนเปิดใช้งานต้องตรวจ upstream method/status/MIME/ขนาด/rate limits, การป้องกันการเข้าถึง reference โดยไม่ได้รับอนุญาต, PDF production controls, privacy/audit/retention ของเอกสารสุขภาพ รวมถึง HTTPS, network restrictions, secret management, rate limiting และ log review ห้ามเปิด tests/ ผ่าน HTTP

## Criminal Record and Driving License Documents

The developer supplied these ERP path and query-name mappings. The backend prefixes them with the configured `ERP_API_BASE_URL` origin:

| Document | ERP path | Query parameter | Database reference |
|---|---|---|---|
| Criminal record | `/api/download/employee_criminalrecord` | `criminalrecord_file` | `employee_mt.CRIMINALRECORD_NAME` |
| Driving license | `/api/download/employee_drivinglicense` | `drivinglicense` | `employee_mt.DRIVINGLICENSE_NAME` |

All employee file methods use the configured `ERP_API_BASE_URL` origin and the existing TLS, response-size, signature-validation and no-redirect protections. The configuration must point to the authorized local ERP clone during Local development. Automated tests use synthetic loopback fixtures; they do not verify actual ERP file retrieval. The developer-provided endpoint paths and query parameter names have not been called against Production. Upstream HTTP method, authentication, response headers, MIME types and error behavior remain unverified.

The backend route is `GET /api/driver/document?employeeCode={EMPLOYEE_CODE}&type={criminalrecord|drivinglicense}`. It resolves the reference from the database; the caller cannot supply a filename, database column or upstream URL. It returns a binary attachment with a generated filename and private no-store caching when authorized and enabled.

The fixed Frontend-compatible routes are also available:

| Document | Backend request | Server-side reference |
|---|---|---|
| Driving license | `GET /api/download/employee_drivinglicense?drivinglicense={EMPLOYEE_CODE}` | `employee_mt.DRIVINGLICENSE_NAME` |
| Criminal record | `GET /api/download/employee_criminalrecord?criminalrecord_file={EMPLOYEE_CODE}` | `employee_mt.CRIMINALRECORD_NAME` |

`EMPLOYEE_CODE` is validated as a string (up to 6 UTF-8 characters), so leading zeroes such as `000123` are preserved. Each fixed route accepts only its documented query parameter exactly once. The query value is used only to look up the active driver's document reference with a prepared statement; it is never treated as a filename, path, database column, or upstream URL. Missing references return `404 FILE_NOT_FOUND`. Both routes use the same authentication, authorization, Local loopback and identity restrictions, file validation, response headers, and error contract as the existing employee file routes. The generic `/api/driver/document` route remains available.

Criminal Record and Driving License routes reuse `requireDriverFileAccess()` and the existing `DRIVER_FILE_INTEGRATION_ENABLED` gate. In Local, the configured Microsoft profile session and identity allowlist are required; in Production, the existing standalone ERP session and `driver.read` role policy apply. The shared file gate defaults to false. No new role, document permission or document-only gate is introduced. Production upstream access remains unverified and was not attempted.
