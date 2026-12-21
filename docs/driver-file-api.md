# SAFE-OP — API รูปพนักงานและเอกสารตรวจสุขภาพ

> Criminal record, driving license, and ID card retrieval are described below. Their ERP paths and query parameter names were supplied for integration, but have not been runtime-verified against Production.

## ขอบเขตและสถานะ

รองรับรูปโปรไฟล์, PDF ตรวจสุขภาพ, Criminal Record, Driving License และ ID card ผ่าน fixed file routes โดย Backend ตรวจ reference ที่ client ส่งมาเทียบกับ `kpattgroup_admin.employee_mt` ก่อนเรียก upstream และไม่รับ reference ที่ไม่ตรงกับข้อมูลพนักงานขับรถที่ยัง active ไม่ส่ง upstream URL ผ่าน JSON, CSV หรือ log. คอลัมน์ document-reference ใน Driver Search/Detail ที่อยู่หลัง `driver.read` เป็นไปตาม contract ใน `driver-api.md`; CSV และ Driver Support ไม่ส่งคอลัมน์เหล่านี้

| ประเภท | ERP File API ที่ IT ระบุ |
|---|---|
| ตรวจสุขภาพ | `GET {ERP_API_BASE_URL}/api/download/employee_healthcheckup?healthcheck_file={HEALTHCHECKUP_NAME}` |
| รูปพนักงาน | `GET {ERP_API_BASE_URL}/api/download/employee_profile?profile={PROFILEIMAGE_NAME}` |
| บัตรประชาชน | `GET {ERP_API_BASE_URL}/api/download/employee_idcard?idcard={IDCARD_NAME}` |

Backend กำหนด path/parameter เองและ encode query ตาม RFC 3986 ผู้ใช้เลือก upstream URL หรือชื่อไฟล์เองไม่ได้ Automated tests ใช้ transport และไฟล์จำลองเท่านั้น การยืนยันการเปิดไฟล์จริงต้องทดสอบผ่าน Local ERP ที่ได้รับอนุญาต โดยตั้ง `ERP_API_BASE_URL` ให้ชี้ Local ERP ก่อน และห้ามใช้ Production จาก workstation

## วิธีเรียก API

```http
GET /api/download/employee_healthcheckup?healthcheck_file={HEALTHCHECKUP_NAME}
GET /api/download/employee_profile?profile={PROFILEIMAGE_NAME}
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

สิทธิ์นี้จำกัดเฉพาะemployee file APIs ไม่สร้าง ERP session และไม่ให้สิทธิ์ API อื่น Driver Support API key ก็ใช้แทนสิทธิ์นี้ไม่ได้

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
| รูป | `image/jpeg`, `image/png`, `image/webp` | 10 MiB (เท่ากับที่ฟอร์มอัปโหลดรับ) | 15 วินาที |
| ทุกคำขอ | ตรวจ TLS; ไม่ follow redirect | — | Connect timeout 5 วินาที |

เฉพาะ `APP_ENV=local`: ไฟล์ที่อัปโหลดจากเครื่องนี้ (เก็บใน `ERP_DOCUMENT_ROOT`) จะอ่านจากดิสก์ก่อน เพราะ ERP ระยะไกลไม่มีไฟล์นั้น ถ้าไม่พบจึงเรียก ERP ตามเดิม ใช้ร่วมกันทั้งเอกสารพนักงานและเอกสารยานพาหนะ; Production เรียก ERP เสมอ

เป็นข้อจำกัดของ SAFE-OP ไม่ใช่ข้อจำกัด ERP ที่ยืนยันแล้ว ระบบจำกัด buffer และตรวจ MIME กับ file signature ปฏิเสธ HTML, JSON, SVG, executable และ format ที่ไม่รองรับ ไม่บันทึกไฟล์ลง storage ตรวจ marker ของ PDF active actions บางรูปแบบ แต่ไม่ใช่ structural PDF sanitizer และไม่รับประกันการตรวจ compressed/obfuscated content

## Production — งานที่ IT ต้องดำเนินการ

`DRIVER_FILE_INTEGRATION_ENABLED` มีค่าเริ่มต้น false สำหรับทั้ง Local และ Production เมื่อตั้ง true ใน Production จะผ่าน feature gate แล้วต้องผ่าน standalone ERP session, การ refresh identity/eligibility/role และ `driver.read` ก่อนอ่าน reference หรือเรียก upstream; config authentication ไม่พร้อมตอบ 503, ไม่มี/หมดอายุ session ตอบ 401, และ role ไม่ได้รับอนุญาตตอบ 403

The `driver.read` permission is granted to the nine exact roles in `kpattgroup_user.user_role`: `Account`, `Operation`, `Marketing`, `Maintenance`, `Admin`, `AdminHR`, `Managing Director`, `Safety` and `AdminIT`. Other and unknown roles remain denied. Authentication is still required.

Production eligibility ตั้งค่าเริ่มต้นเป็น `deny_all`; IT อาจกำหนด `mapped_user` ได้หลังอนุมัติว่า unique verified ERP identity mapping เพียงพอต่อ eligibility โดยต้องรับทราบว่า schema ไม่มี account-status field การเปิด `DRIVER_FILE_INTEGRATION_ENABLED` เพียงค่าเดียวไม่เปิดการเข้าถึงโดยสมบูรณ์: ต้องเปิด standalone authentication ตาม approval และผ่าน session, eligibility, mapping, `driver.read` และ file feature gate ก่อน ตัว `ErpFileClient` คง transport/endpoint/TLS behavior เดิมและไม่เพิ่ม upstream credential; ต้องยืนยันกับ IT ว่า ERP file endpoints มี authentication/authorization ที่เหมาะกับ deployment model ก่อนเปิด Production file access

ก่อนเปิดใช้งานต้องตรวจ upstream method/status/MIME/ขนาด/rate limits, การป้องกันการเข้าถึง reference โดยไม่ได้รับอนุญาต, PDF production controls, privacy/audit/retention ของเอกสารสุขภาพ รวมถึง HTTPS, network restrictions, secret management, rate limiting และ log review ห้ามเปิด tests/ ผ่าน HTTP

## Fixed Employee File Routes

The developer supplied these ERP path and query-name mappings. The backend prefixes them with the configured `ERP_API_BASE_URL` origin:

| Document | ERP path | Query parameter | Database reference |
|---|---|---|---|
| Health check | `/api/download/employee_healthcheckup` | `healthcheck_file` | `employee_mt.HEALTHCHECKUP_NAME` |
| Employee profile image | `/api/download/employee_profile` | `profile` | `employee_mt.PROFILEIMAGE_NAME` |
| Criminal record | `/api/download/employee_criminalrecord` | `criminalrecord_file` | `employee_mt.CRIMINALRECORD_NAME` |
| Driving license | `/api/download/employee_drivinglicense` | `drivinglicense` | `employee_mt.DRIVINGLICENSE_NAME` |
| ID card | `/api/download/employee_idcard` | `idcard` | `employee_mt.IDCARD_NAME` |

All employee file methods use the configured `ERP_API_BASE_URL` origin and the existing TLS, response-size, signature-validation and no-redirect protections. The configuration must point to the authorized local ERP clone during Local development. Automated tests use synthetic loopback fixtures; they do not verify actual ERP file retrieval. Manual Production requests have returned HTTP 200 for profile and criminal-record files, but this is not a production acceptance or security verification. Upstream authentication requirements, behavior for other references/routes, response headers, MIME types and error cases remain unverified.

**Upstream security boundary:** NEWERP authentication, role checks and file-reference controls apply only to requests that pass through the NEWERP proxy. They do not secure direct requests to Legacy ERP file URLs; direct access depends on Legacy ERP's own authentication and authorization controls. Those upstream controls were not verified or changed in this release. Treat this as a separate Legacy ERP security item before relying on NEWERP to protect direct upstream access.

The backend route is `GET /api/driver/document?employeeCode={EMPLOYEE_CODE}&type={criminalrecord|drivinglicense}`. It resolves the reference from the database; the caller cannot supply a filename, database column or upstream URL. It returns a binary attachment with a generated filename and private no-store caching when authorized and enabled.

The fixed Frontend-compatible routes are also available:

| Document | Backend request | Server-side reference |
|---|---|---|
| Health check | `GET /api/download/employee_healthcheckup?healthcheck_file={HEALTHCHECKUP_NAME}` | `employee_mt.HEALTHCHECKUP_NAME` |
| Profile image | `GET /api/download/employee_profile?profile={PROFILEIMAGE_NAME}` | `employee_mt.PROFILEIMAGE_NAME` |
| Driving license | `GET /api/download/employee_drivinglicense?drivinglicense={DRIVINGLICENSE_NAME}` | `employee_mt.DRIVINGLICENSE_NAME` |
| Criminal record | `GET /api/download/employee_criminalrecord?criminalrecord_file={CRIMINALRECORD_NAME}` | `employee_mt.CRIMINALRECORD_NAME` |
| ID card | `GET /api/download/employee_idcard?idcard={IDCARD_NAME}` | `employee_mt.IDCARD_NAME` |

Each fixed route accepts only its documented query parameter exactly once. Its value must be the corresponding reference from Driver Search/Detail (`HEALTHCHECKUP_NAME`, `PROFILEIMAGE_NAME`, `DRIVINGLICENSE_NAME`, `CRIMINALRECORD_NAME`, or `IDCARD_NAME`). The Backend validates the reference and verifies it against the matching column for an active driver using a prepared statement before sending the database-returned value upstream. The query value is never treated as a client-selected filename, path, database column, or URL. Missing/unmatched references return `404 FILE_NOT_FOUND`. The legacy `/api/driver/health-check-document?code={CODE}` and `/api/driver/profile-image?code={CODE}` aliases retain their existing CODE lookup behavior. All fixed routes use the same authentication, authorization, Local loopback and identity restrictions, file validation, response headers, and error contract as the existing employee file routes. The generic `/api/driver/document?employeeCode={EMPLOYEE_CODE}&type=...` route remains available for criminal record, driving license, and ID card.

Criminal Record, Driving License, ID Card and Health Check routes reuse `requireDriverFileAccess($fileKind)` and the existing `DRIVER_FILE_INTEGRATION_ENABLED` gate. In Local, the configured Microsoft profile session and identity allowlist remain required. In Production, the standalone ERP session is refreshed before authorization: profile images require `driver.read`; Health Check, Criminal Record, Driving License and ID Card require `driver.sensitive.read`, granted only to `Admin` and `AdminHR`. Authorization happens before reference lookup and upstream retrieval. The shared file gate defaults to false. This does not protect direct Legacy ERP file URLs; upstream authorization remains unverified. Previously reported manual Production requests are not a Production acceptance or verification of these new role controls.
