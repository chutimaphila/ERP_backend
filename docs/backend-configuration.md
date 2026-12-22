# SAFE-OP — การตั้งค่า Backend

คัดลอก `.env.example` เป็น `.env` สำหรับ Local เท่านั้น ห้าม commit ค่า secret จริง ระบบโหลด `.env` ผ่าน `config/bootstrap.php` และอ่านค่าจาก environment ของ PHP (`$_ENV`) โดยไม่ฝังค่าเฉพาะเครื่องใน SQL

## ตัวแปร Environment

| ตัวแปร | หน้าที่ | เงื่อนไข | ตัวอย่าง Local | Production |
|---|---|---|---|---|
| `APP_ENV` | เลือกโหมดการทำงาน | ไม่บังคับ; ค่าเริ่มต้น production | local | กำหนด `production` |
| `DB_HOST` | Host ฐาน MariaDB | บังคับ | 127.0.0.1 | Host/IP ที่ IT อนุมัติ |
| `DB_PORT` | Port ฐานข้อมูล | ไม่บังคับ; 3306 | 3307 | Port ที่ IT อนุมัติ |
| `DB_USERNAME` | บัญชีฐานข้อมูลเดิมที่ใช้ร่วมกับ `Database::connect()` | บังคับ | ใช้ local configuration ที่ได้รับอนุมัติ | ใช้ company-managed application account |
| `DB_PASSWORD` | รหัสผ่านฐานข้อมูลเดิม | บังคับนอก Local | ใช้ local configuration ที่ได้รับอนุมัติ | จัดการผ่านช่องทาง secrets ของบริษัท |
| `ERP_API_BASE_URL` | Origin ของ ERP API สำหรับ ErpApiClient | เมื่อใช้ ERP API client | https://erp.example.invalid | HTTPS origin ที่ IT อนุมัติ; ไม่มี path/query/user info/fragment |
| `ERP_API_TIMEOUT` | Timeout ERP (วินาที) | ไม่บังคับ; 15 (1–300) | 15 | ตามนโยบาย IT |
| `FRONTEND_URL` | Origin ที่อนุญาตสำหรับ CORS | Local default http://localhost:3000 | http://localhost:3000 | HTTPS origin ตรงตัว ไม่มี path/query/credentials/fragment |
| `SESSION_NAME` | ชื่อ session cookie | ไม่บังคับ; SAFEOP_SESSION | SAFEOP_SESSION | ตามระบบที่อนุมัติ |
| `AUTH_LOCAL_PROFILE_SESSION_NAME` | ชื่อ cookie แยกสำหรับ Local Profile | ไม่บังคับ; SAFEOP_PROFILE_SESSION | SAFEOP_PROFILE_SESSION | Local Profile ปิดใน Production; แยกจาก SESSION_NAME |
| `AUTH_SESSION_NAME` | ชื่อเดิมแทน SESSION_NAME | ไม่บังคับ; SAFEOP_SESSION | ไม่ใช้ | ใช้ SESSION_NAME แทน ไม่ตั้งทั้งคู่ |
| `AUTH_SESSION_IDLE_TIMEOUT` | Session idle timeout in seconds; `0` disables inactivity expiration | Optional; 0-86400 | 0 | 0 |
| `AUTH_SESSION_ABSOLUTE_TIMEOUT` | Maximum absolute session lifetime in seconds | Optional; 3600-604800 | 604800 | 43200 (IT approval required before deployment) |
| `AUTH_PREAUTH_TIMEOUT` | Pre-authentication challenge lifetime in seconds | Optional; 300-900 | 300 | 300 |
| `AUTH_COOKIE_PATH` | Path ของ cookie | ไม่บังคับ; / | / | จำกัดตาม deployment path |
| `AUTH_COOKIE_DOMAIN` | Domain ของ cookie | ไม่บังคับ; ว่าง = host-only | ว่าง | ตาม topology ที่อนุมัติ |
| `AUTH_COOKIE_SAMESITE` | SameSite ของ cookie | ไม่บังคับ; Lax | Lax | Lax/Strict เว้นแต่จำเป็นต้องใช้ None |
| `AUTH_COOKIE_SECURE` | Secure cookie (true/false/auto) | ไม่บังคับ; auto | auto | บังคับ Secure; false ถูกปฏิเสธ |
| `AUTH_CSRF_HEADER` | ชื่อ CSRF header | ไม่บังคับ; X-CSRF-Token | X-CSRF-Token | ตรงกับ client contract |

| `MICROSOFT_TENANT_ID` | Tenant สำหรับตรวจ ID token | เมื่อใช้ Microsoft auth | กำหนดจาก Local app | IT กำหนดเมื่อใช้งาน |
| `MICROSOFT_CLIENT_ID` | Audience สำหรับตรวจ ID token | เมื่อใช้ Microsoft auth | Local app client ID | IT กำหนด อาจต่างจาก Local |
| `MICROSOFT_JWKS_CACHE_DIR` | Directory เก็บ JWKS cache | Local ไม่บังคับ | OS temp หรือ absolute path | Absolute path นอก webroot จำกัดสิทธิ์ |
| `MICROSOFT_JWKS_CACHE_TTL` | อายุ JWKS cache (วินาที) | ไม่บังคับ; 21600 | 21600 | 1–2592000 และไม่น้อยกว่า refresh interval |
| `MICROSOFT_JWKS_REFRESH_INTERVAL` | ช่วงขั้นต่ำระหว่าง refresh JWKS (วินาที) | ไม่บังคับ; 60 | 60 | 1–86400 |
| `MICROSOFT_JWKS_TIMEOUT` | JWKS network timeout (วินาที) | ไม่บังคับ; 5 | 5 | 1–30 |
| `MICROSOFT_JWKS_MAX_RESPONSE_BYTES` | ขนาด JWKS response สูงสุด (bytes) | ไม่บังคับ; 1048576 | 1048576 | 1024–10485760 |
| `MICROSOFT_CLOCK_SKEW` | Clock skew ของ token (วินาที) | ไม่บังคับ; 60 | 60 | 0–300 |
| `MICROSOFT_MAX_TOKEN_BYTES` | ขนาด ID token สูงสุด (bytes) | ไม่บังคับ; 16384 | 16384 | 1024–65536 |
| `ACCOUNT_PROFILE_LOCAL_M365_ENABLED` | เปิด Local Microsoft Profile | ไม่บังคับ; false | false | ต้อง false |
| `STANDALONE_ERP_AUTH_ENABLED` | เปิด standalone ERP authentication บน Production | ไม่บังคับ; false | false | คง false จน IT อนุมัติ |
| `ERP_ACCOUNT_ELIGIBILITY_POLICY` | เลือก Production account eligibility | ไม่บังคับ; `deny_all` | `deny_all` | รับเฉพาะ `deny_all` หรือ `mapped_user`; `mapped_user` ต้องได้รับ IT approval |
| `DRIVER_SUPPORT_ENABLED` | เปิด Driver Support | ไม่บังคับ; false | false | ปิดจนได้รับอนุมัติ |
| `DRIVER_SUPPORT_API_KEY` | Service API key | บังคับเมื่อเปิด Driver Support | 64 ตัวอักษร hex พิมพ์เล็ก | เก็บใน secret manager ไม่ commit/log |
| `DRIVER_SUPPORT_NOTIFY_ENABLED` | ส่งแจ้งเตือนรายการแก้ไขรถไป Driver Support | ไม่บังคับ; false | false | ปิดจนทีม Driver Support มี endpoint และได้รับอนุมัติ |
| `DRIVER_SUPPORT_NOTIFY_URL` | URL เต็มของ endpoint รับแจ้งเตือนฝั่ง Driver Support | บังคับเมื่อเปิด | HTTPS, ไม่มี query, ส่วนท้ายของ path เป็น a-z และ - | ได้จากทีม Driver Support |
| `DRIVER_SUPPORT_NOTIFY_TOKEN` | Bearer token สำหรับส่งแจ้งเตือน (คนละค่ากับ `DRIVER_SUPPORT_API_KEY`) | บังคับเมื่อเปิด | 32–512 ตัวอักษรที่พิมพ์ได้ | เก็บใน secret manager ไม่ commit/log |
| `DRIVER_SUPPORT_NOTIFY_TIMEOUT` | วินาทีที่รอ Driver Support ตอบ (ส่งระหว่างบันทึกผลตรวจ) | ไม่บังคับ; 5 | 5 | 1–99 |
| `DRIVER_FILE_INTEGRATION_ENABLED` | เปิด Employee File API | ไม่บังคับ; false | false จนอนุมัติบัญชีทดสอบ | false จนอนุมัติ auth, eligibility และ upstream access |
| `DRIVER_FILE_LOCAL_M365_TENANT_ID` | Tenant GUID ที่อนุญาตอ่านไฟล์ | เมื่อทดสอบไฟล์ที่อนุมัติ | GUID ที่ IT อนุมัติ | ไม่ตั้งใน Production |
| `DRIVER_FILE_LOCAL_M365_OBJECT_ID` | Object GUID ของบัญชีทดสอบ | เมื่อทดสอบไฟล์ที่อนุมัติ | GUID ที่ IT อนุมัติ | ไม่ตั้งใน Production |

The approved local policy is idle timeout disabled, 604800 seconds absolute, and 300 seconds pre-authentication. Proposed Production values are idle timeout disabled, 43200 seconds absolute, and 300 seconds pre-authentication; company IT approval remains required. PHP `session.gc_maxlifetime` follows the longest configured session/pre-authentication lifetime. Session cookies remain browser-session cookies (`lifetime=0`).

## ข้อกำหนดสำคัญ

### Shared database infrastructure

- ใช้ `Database::connect($database)` และ environment contract เดิม `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` ร่วมกับระบบปัจจุบัน ไม่เพิ่ม connection profiles หรือ database accounts สำหรับ Vehicle Inspection เว้นแต่มี business requirement และ approval ใหม่
- Vehicle Inspection อ่านรถ/พนักงานจาก `kpattgroup_admin`, อ่านลูกค้าจาก `kpattgroup_mk` และเก็บธุรกรรมตรวจสภาพใน `kpattgroup_vehicles`; ชื่อฐานข้อมูลถูกเลือกใน trusted server-side code เท่านั้น
- นโยบายของบริษัทระบุว่า application account บน Production อ่าน ERP master databases ได้แบบ SELECT-only และมี full database-scoped access ต่อ `kpattgroup_vehicles`; นี่เป็น developer-confirmed requirement ที่ IT ต้องตรวจสอบก่อน deployment ไม่ใช่สิทธิ์ที่ตรวจจาก Production แล้ว
- Local Development ใช้ authorized local clones ที่ endpoint `127.0.0.1:3307` โดยคง configuration ปัจจุบัน Local root access ไม่ใช่หลักฐานว่า Production least privilege ถูกบังคับใช้
- ห้ามแก้ข้อมูลหรือ schema ของ ERP master databases รวมถึง local clones ข้อมูล clones เป็นข้อมูลบริษัท ห้าม commit database dumps หรือ sensitive records
- Application code ต้องไม่เขียนลง ERP master databases; การแบ่งสิทธิ์ Production บังคับผ่าน company-managed MariaDB grants ไม่ใช่ผ่าน `Database::connect()` เพียงอย่างเดียว

### Local schema and Production deployment

- พัฒนาและทดสอบ Vehicle Inspection schemas ใน local; ตารางใหม่ของโมดูลต้องอยู่ใน `kpattgroup_vehicles` เท่านั้น
- จัดเก็บ approved SQL migration scripts ใน version control พร้อม rollback instructions เมื่อทำได้; destructive changes ต้องได้รับ explicit approval
- ห้าม migrate local ERP master data ขึ้น Production, ห้าม overwrite ERP master data และห้ามนำ synthetic/temporary inspection records ขึ้น Production
- ห้ามรัน Production migrations จาก developer workstation บริษัท IT รับผิดชอบตรวจและรัน approved migrations หลังเตรียม Production backup รวมถึง application deployment
- Deployment flow: วิเคราะห์ requirement → พัฒนา frontend/backend local → ออกแบบ/ทดสอบ schema local → functional, integration, security และ regression tests → เตรียม migrations และ deployment instructions → commit/push approved code → handoff ให้ IT → IT backup/migrate/deploy → production smoke test และ UAT

### Application authorization

- Local Vehicle Inspection requests also require `APP_ENV=local`, `ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true`, loopback `REMOTE_ADDR`, and a valid, non-expired backend-established Local Microsoft Profile session. The backend verifies the session tenant, maps its email/object ID through the existing ERP account mapping, and resolves the current role on every request. It ignores forwarding headers and frontend-supplied roles/permissions. This local profile session never satisfies Production authentication; Production continues using the existing ERP session and eligibility policy.
- Vehicle Inspection อนุญาต roles `Admin`, `AdminIT` และ `Maintenance`; ทุก endpoint ต้อง enforce backend authorization ทุก request โดย frontend menu visibility ใช้ทดแทนไม่ได้
- `vehicle.read` ให้เฉพาะ `Admin`, `AdminIT` และ `Maintenance`; `driver.read` คงเดิมเฉพาะ `Admin`, `AdminIT` และ `Safety`. Permission lists ใน account profile คำนวณจาก backend policy เดียวกันและไม่ใช่ตัว enforce สิทธิ์
- Database/table selection ต้องมาจาก trusted server-side code; ห้ามรับ arbitrary database หรือ table identifiers จาก frontend
- Microsoft 365 ยืนยัน identity, backend RBAC ควบคุม module/API access และ MariaDB grants ควบคุม database operations; shared database account ไม่ได้แยก database permissions ระหว่าง modules
- อนาคตพิจารณาแยก database accounts ได้เมื่อมี requirement และ approval ชัดเจนเท่านั้น

- `ACCOUNT_PROFILE_LOCAL_M365_ENABLED` เปิดได้ด้วยค่า `true` ตรงตัวเท่านั้น ส่วน `DRIVER_SUPPORT_ENABLED` รองรับ true แบบไม่สนตัวพิมพ์หลัง trim; ค่าที่หายหรือผิดรูปแบบไม่อนุญาตให้เปิดบริการ
- Driver Support รองรับ local/production เมื่อเปิดและตั้ง key ถูกต้องเท่านั้น ค่าใน `$_ENV`, `$_SERVER` และ `getenv()` ต้องไม่ขัดแย้งกัน
- Local File API ต้องใช้ `APP_ENV=local`, เปิด Local Profile และ File Integration, เรียกจาก loopback, มี profile session ที่ยังไม่หมดอายุ และ tenant/object ID ตรง allowlist ที่ IT อนุมัติ ดู [File API](driver-file-api.md) สิทธิ์นี้ไม่ใช่ ERP session และไม่ให้สิทธิ์ API อื่น
- `config/authorization.php` grants `driver.read` to the nine exact system roles `Account`, `Operation`, `Marketing`, `Maintenance`, `Admin`, `AdminHR`, `Managing Director`, `Safety` and `AdminIT`; Search/Get/Export and Production File APIs still use server-side middleware to refresh mapping, eligibility and role.
- `.env` จริง, vendor, cache และ logs ไม่ควรอยู่ใน Git; ใช้ `.env.example` และ `.env.production.example` เป็นแม่แบบเท่านั้น
- แยก Microsoft app registration และ ERP API origin ตาม environment; จำกัดสิทธิ์ directory ของ JWKS และ PHP session นอก webroot
- ชื่อฐานข้อมูล ตาราง SQL และขอบเขตคนขับเป็น business rules ไม่ใช่ environment variables
- Production domain, CORS, account eligibility, role provisioning in ERP, session topology และ upstream file-access security ยังรอ IT ยืนยัน

### Standalone ERP Authentication

ตัวอย่าง environment ทั้งสองชุดตั้ง `STANDALONE_ERP_AUTH_ENABLED=false` และ `ERP_ACCOUNT_ELIGIBILITY_POLICY=deny_all` เป็นค่าเริ่มต้น ให้คง authentication ปิดจน IT ยืนยัน Production origin, session/cookie topology, read-only database access และอนุมัติ eligibility policy

`ERP_ACCOUNT_ELIGIBILITY_POLICY` รับเฉพาะ `deny_all` หรือ `mapped_user`; หากไม่กำหนดจะใช้ `deny_all` และค่าที่ไม่รองรับจะทำให้ authentication/protected request configuration ใช้งานไม่ได้แบบ fail-closed `mapped_user` อนุญาตผู้ใช้ที่ Microsoft tenant/object validation ผ่านและ map กับ ERP user ได้เพียงหนึ่ง record โดยไม่กรอง role แต่ schema `users` ที่ตรวจแล้วไม่มี account-status field จึงยืนยันสถานะ active ไม่ได้ IT ต้องอนุมัติข้อจำกัดนี้ก่อนเลือก `mapped_user`

การกำหนด `STANDALONE_ERP_AUTH_ENABLED=false` จะปิด Production authentication; protected requests ใช้ policy ปัจจุบันทุกครั้ง การเปลี่ยนเป็น `deny_all` จะ invalidate standalone session เดิมเมื่อมี profile/protected request ถัดไป การเปิดใช้งานยังต้องตั้ง Production-only mode, HTTPS frontend origin, Microsoft tenant/client IDs, absolute JWKS cache นอก webroot, Secure cookies และ session topology ที่ IT อนุมัติ ส่วน `DRIVER_FILE_INTEGRATION_ENABLED` เป็น feature gate แยกและต้องมีการยืนยัน upstream file access security ก่อนเปิด
