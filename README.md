# ERP Backend — SAFE-OP Driver Information

Backend สำหรับระบบข้อมูลพนักงานขับรถของเจ้าหน้าที่ความปลอดภัย (จป.) เชื่อมข้อมูล ERP แบบอ่านอย่างเดียว (Read-only) และให้บริการ API สำหรับระบบ Driver Support แยกจาก API ของผู้ใช้งานทั่วไป

> สถานะ: พร้อมส่งมอบให้ IT เพื่อ Integration แต่ยังไม่พร้อมเปิด Production ให้ผู้ใช้งานจริง

## 1. ขอบเขตระบบ

- ค้นหาและดูรายละเอียดคนขับ ข้อมูลใบขับขี่ ลูกค้า และรถที่สัมพันธ์กัน
- ส่งออก CSV สำหรับ Driver Information; Excel และ PDF รายบุคคลจัดการใน Frontend
- ดึงรูปพนักงานและ PDF ตรวจสุขภาพผ่าน Backend (Local ที่ได้รับอนุมัติเท่านั้น)
- Microsoft 365 Login และ Account Profile สำหรับ Local Development
- Driver Support API แบบ server-to-server จำนวน 3 endpoints

ไม่เขียนข้อมูลกลับ ERP และไม่รวมระบบรายงานอุบัติเหตุในขอบเขตปัจจุบัน

## 2. Technology Stack

| รายการ | ข้อกำหนด |
|---|---|
| PHP | Composer กำหนด `^8.1`; ทดสอบจริงบน Windows PHP 8.4.27 |
| Database | MariaDB / ERP, PDO prepared statements |
| Dependencies | Composer, ใช้ `composer.lock` |
| PHP extensions | `pdo_mysql`, `mbstring`, `curl`, `openssl`, `json`, `iconv`, `pcre` |

ยังไม่ได้ยืนยัน runtime บน Linux หรือ PHP 8.1 จริง ให้ IT ตรวจบนเครื่องเป้าหมายก่อน Deploy

## 3. เริ่มต้นใช้งาน Local

เปิด PowerShell ที่ root ของ Backend แล้วตรวจ runtime และติดตั้ง dependencies:

```powershell
php -v
composer --version
composer install
composer check-platform-reqs
```

หากยังไม่มี `.env` ให้สร้างจากแม่แบบโดยไม่ทับไฟล์เดิม:

```powershell
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
```

ใช้ local database configuration เดิมที่ชี้ไปยัง authorized local ERP clones ตาม [คู่มือ Configuration](docs/backend-configuration.md) ห้ามเชื่อมต่อ production จาก workstation ห้ามแก้ ERP master data แม้เป็น local clone และห้ามใส่ secret หรือข้อมูลบริษัทใน Git

```dotenv
APP_ENV=local
DB_HOST=127.0.0.1
DB_PORT=3307
DB_USERNAME=<existing-local-account>
DB_PASSWORD=<local-secret>
FRONTEND_URL=http://localhost:3000
```

คง `DB_HOST`, `DB_PORT`, `DB_USERNAME` และ `DB_PASSWORD` ใน local configuration เดิม ใช้ `Database::connect()` สำหรับ Vehicle Inspection และระบบเดิมร่วมกัน โดย application จะอ่าน ERP และเขียนเฉพาะฐาน `kpattgroup_vehicles` ตาม business policy

ตัวอย่าง port เป็นค่าของ Local baseline ไม่ใช่ข้อกำหนด Production เปิดบริการ:

```powershell
php -S 127.0.0.1:8000 -t . router.php
```

Backend รับเฉพาะ loopback; Frontend ใช้ `http://localhost:3000` และ development proxy ไป Backend ไม่เปิด PHP built-in server สู่ LAN หรือ Internet หากต้องทดสอบ Microsoft Login หรือ File API ให้ตั้งค่าตามคู่มือเฉพาะด้านก่อน

## 4. โครงสร้างและการไหลของข้อมูล

```text
Frontend / Driver Support Backend
             |
          API routes
             |
      PHP endpoint / policy
             |
      Objects / data access
         |           |
     ERP MariaDB   ERP File API
```

แผนภาพแสดงองค์ประกอบ ไม่ได้หมายความว่าทุก endpoint มี authorization guard แล้ว

| Path | หน้าที่ |
|---|---|
| `driver/` | Driver Search, Detail, CSV และ File API |
| `driver-support/` | API สำหรับระบบ Driver Support |
| `auth/`, `account/` | Local Microsoft authentication/profile |
| `config/` | Environment, DB, session และ policy |
| `objects/`, `middleware/` | Business logic, data access และ access control |
| `router.php` | Router สำหรับ Local development |
| `tests/` | Regression และ integration tests |
| `docs/` | คู่มือเทคนิคและ Postman references |

## 5. ฐานข้อมูลและ Business Rules

| แหล่งข้อมูล | การใช้งาน |
|---|---|
| `kpattgroup_admin.employee_mt` | ข้อมูลคนขับและ reference ไฟล์ |
| `kpattgroup_mk.customer_data` | จับคู่ `M_CUSTOMER` กับ `CODE` |
| `vehicles_data` | จับคู่ `DRIVER_CODE` กับ `EMPLOYEE_CODE` |
| `kpattgroup_user.users` | ข้อมูลชื่อ Role และ Posit สำหรับ Local Profile |

ขอบเขตคนขับคือ `RESIGN IS NULL` และ `TRIM(POSIT)` อยู่ใน `Driver`, `Driver Subcontract`, `Driver Addon`, `Driver Standy` (สะกดตามข้อมูล ERP) ไม่กำหนดจำนวนคนขับตายตัว `CODE` ใช้ระบุคนขับใน Driver Detail/File API ส่วน `EMPLOYEE_CODE` เป็นรหัสธุรกิจและใช้เชื่อม Driver Support ต้องรักษาเลขศูนย์นำหน้า การจับคู่รถไม่ได้ยืนยันว่าคนขับกำลังใช้รถจริงในขณะนั้น

## 6. คู่มือ API และ Configuration

| เอกสาร | รายละเอียด |
|---|---|
| [API Routing](docs/api-routing.md) | URL หลัก `/api/...` และ legacy paths |
| [Backend Configuration](docs/backend-configuration.md) | Environment variables และ security defaults |
| [Account Profile API](docs/account-profile-api.md) | Microsoft Login, nonce, session และ errors |
| [Employee File API](docs/driver-file-api.md) | รูปและ PDF, local allowlist, binary response |
| [Driver Support API](docs/driver-support-api.md) | API key, request/response และตัวอย่างเรียกใช้ |

Driver Information ใช้ `GET /api/driver/read`, `GET /api/driver/get` และ `GET /api/driver/export` โดย `/api/driver/search` ยังคงเป็น compatibility alias ชั่วคราว ส่วนรายละเอียด contract ให้ตรวจ implementation ก่อนเปลี่ยน consumer; ไม่มีการสร้าง contract ใหม่ใน README นี้

## 7. ผลตรวจสอบ Release

ผลอ้างอิงจากรายงานวันที่ 1 ธันวาคม 2026 (ไม่ได้รันใหม่ในงานเอกสาร):

| รายการ | ผล |
|---|---|
| Backend regression (2 Dec 2026) | 41/41 `*Test.php` scripts ผ่าน, exit 0 |
| Backend regression (15 Dec 2026, รันใหม่) | 74/74 `*Test.php` ผ่านทั้ง PHP 7.4.33 และ 8.4.27 ด้วย `scripts/run-tests.ps1` (มี 75 ไฟล์ ข้าม `UserSignatureProductionEndpointTest` ที่ต้องใช้ MariaDB ชั่วคราว) |
| PHP lint | 109/109 ไฟล์ผ่านบน PHP 8.4.27, exit 0 |
| Composer platform check | ผ่านบน PHP 8.4.27, exit 0 |
| Composer audit | ไม่พบ security vulnerability advisories, exit 0 |
| Frontend regression/build | 18 suites / 145 tests ผ่าน; synthetic build verification ถูกบันทึกใน Frontend handover |
| Production runtime | PHP 8.1/Linux และ Production authentication ยังไม่ผ่าน runtime/UAT verification |

Backend source checkpoint ก่อนเอกสาร Phase 6: `f948a7bdb54d7a6cb535499dd9122f9a6cfeedd2` (working tree สะอาดก่อนเริ่มเอกสาร) Frontend audit วันที่ 2 ธันวาคม 2026 รายงาน 246 findings (9 low, 129 moderate, 87 high, 21 critical); `--omit=dev` รายงาน 239 (9 low, 129 moderate, 80 high, 21 critical) ต้อง triage ก่อน Go-live ไม่ใช่หลักฐานว่า findings อยู่ใน shipped bundle หรือ exploit ได้ ไม่มีการรัน audit fix

## 8. การส่งมอบและเงื่อนไข Production

IT ต้องดำเนินการก่อนเปิดใช้งานจริง:

- Production standalone ERP authentication มี implementation แล้วแต่ `STANDALONE_ERP_AUTH_ENABLED=false` เป็นค่าเริ่มต้น; ต้องยืนยัน TEAMKPNSYSTEM registration, HTTPS origin/redirect URI, cookie/session/CORS/CSRF topology และอนุมัติเปิดด้วย change record
- `ERP_ACCOUNT_ELIGIBILITY_POLICY=deny_all` เป็นค่าเริ่มต้น; IT ต้องอนุมัติ `mapped_user` โดยยอมรับว่าฐานข้อมูลไม่มี account active/status field หรือจัดทำ authoritative eligibility requirement ในงานแยก
- Backend ตรวจ role แบบ exact: `Admin`, `AdminIT` และ `Safety` ได้ `driver.read`; role อื่นถูกปฏิเสธ ทุก protected Driver request refresh mapping/role จาก ERP
- Vehicle Inspection ใช้ guard `requireVehicleReadPermission()` และ permission `vehicle.read` ตาม `config/authorization.php` (Production ต้องมี standalone ERP session และ revalidate principal/eligibility ทุกครั้ง; Local อนุญาต GET จาก loopback เท่านั้น)
- อนุมัติ Production File Access แยกต่างหาก; upstream ERP file authentication/authorization ยังรอคำยืนยัน แม้ Backend จะ enforce session, eligibility, role, reference, MIME และ size checks
- ตั้ง HTTPS, domain, CORS, routing และ document root ที่จำกัดเฉพาะ API ที่อนุมัติ ปิดการเข้าถึง internal files
- ยืนยันกับ IT ว่า production application account มี SELECT-only บน ERP master databases และสิทธิ์เต็มเฉพาะ `kpattgroup_vehicles`; Production grants เป็น company-managed และยังไม่ถือว่า verified จน IT ยืนยัน จัดการ secrets และ writable session/JWKS directories นอก webroot
- เปิด Driver Support เฉพาะเมื่ออนุมัติ API key, network restrictions, rate limits และ consumer authorization
- ประเมิน dependency risks และทดสอบบน target runtime

สำหรับ Production ใช้ `.env.production.example` เป็นรายการอ้างอิง ไม่ใช้ placeholder เป็นค่าจริง ติดตั้ง dependencies ด้วย `composer install --no-dev --optimize-autoloader` จาก lockfile ห้ามใช้ `router.php` เป็นตัวแทน Production web server

ก่อน Go-live ให้ทดสอบผู้ใช้ที่ได้รับสิทธิ์และไม่ได้รับสิทธิ์, API routing, session expiry/revocation, file access ตาม policy ที่อนุมัติ, Driver Support authentication และการเข้าถึง internal paths เก็บ release artifact และ configuration ที่อนุมัติไว้เพื่อ rollback โดยคง auth/file flags ปิดไว้จนผ่าน approval

### Vehicle Inspection development and deployment

พัฒนาและทดสอบกับ authorized local clones เท่านั้น โดยคง local DB configuration เดิมและไม่แก้ ERP master data ข้อมูล clone เป็นข้อมูลบริษัท ต้องป้องกันไม่ให้เผยแพร่หรือ commit dumps/records ลง Git

พัฒนา schema ของ inspection ใน `kpattgroup_vehicles` และเก็บ approved SQL migrations พร้อม rollback instructions ใน source control ห้าม migration จาก local ERP clones กลับไป production, ห้ามนำ synthetic/test records ไป production และห้าม workstation เชื่อมต่อ production เพื่อรัน migration บริษัท IT ต้องเตรียม production backup และเป็นผู้ตรวจ/รัน approved migration กับ deploy application; destructive change ต้องได้รับ explicit approval

Workflow: วิเคราะห์ requirement → พัฒนา frontend/backend ใน local → ออกแบบและทดสอบ schema ใน local → functional/integration/security/regression tests → เตรียม migrations และ deployment instructions → commit/push approved source → handoff code และ migrations ให้ IT → IT backup, migrate และ deploy → production smoke test และ UAT

Production domain, server type, deployment path และ trusted ERP identity contract ยังรอ IT ยืนยัน คู่มือ Handover กลางอยู่ที่ `docs/it-handover.md` ใน Frontend repository
