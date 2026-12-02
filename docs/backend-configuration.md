# SAFE-OP — การตั้งค่า Backend

คัดลอก `.env.example` เป็น `.env` สำหรับ Local เท่านั้น ห้าม commit ค่า secret จริง ระบบโหลด `.env` ผ่าน `config/bootstrap.php` และอ่านค่าจาก environment ของ PHP (`$_ENV`) โดยไม่ฝังค่าเฉพาะเครื่องใน SQL

## ตัวแปร Environment

| ตัวแปร | หน้าที่ | เงื่อนไข | ตัวอย่าง Local | Production |
|---|---|---|---|---|
| `APP_ENV` | เลือกโหมดการทำงาน | ไม่บังคับ; ค่าเริ่มต้น production | local | กำหนด `production` |
| `DB_HOST` | Host ฐาน MariaDB | บังคับ | 127.0.0.1 | Host/IP ที่ IT อนุมัติ |
| `DB_PORT` | Port ฐานข้อมูล | ไม่บังคับ; 3306 | 3307 | Port ที่ IT อนุมัติ |
| `DB_USERNAME` | บัญชีฐานข้อมูล | บังคับ | กำหนดเอง | บัญชี SELECT-only |
| `DB_PASSWORD` | รหัสผ่านฐานข้อมูล | บังคับนอก Local | ว่างได้เฉพาะฐาน Local ที่อนุญาต | ใช้ deployment secret |
| `ERP_API_BASE_URL` | Origin ของ ERP API สำหรับ ErpApiClient | เมื่อใช้ ERP API client | https://erp.example.invalid | HTTPS origin ที่ IT อนุมัติ; ไม่มี path/query/user info/fragment |
| `ERP_API_TIMEOUT` | Timeout ERP (วินาที) | ไม่บังคับ; 15 (1–300) | 15 | ตามนโยบาย IT |
| `FRONTEND_URL` | Origin ที่อนุญาตสำหรับ CORS | Local default http://localhost:3000 | http://localhost:3000 | HTTPS origin ตรงตัว ไม่มี path/query/credentials/fragment |
| `SESSION_NAME` | ชื่อ session cookie | ไม่บังคับ; SAFEOP_SESSION | SAFEOP_SESSION | ตามระบบที่อนุมัติ |
| `AUTH_LOCAL_PROFILE_SESSION_NAME` | ชื่อ cookie แยกสำหรับ Local Profile | ไม่บังคับ; SAFEOP_PROFILE_SESSION | SAFEOP_PROFILE_SESSION | Local Profile ปิดใน Production; แยกจาก SESSION_NAME |
| `AUTH_SESSION_NAME` | ชื่อเดิมแทน SESSION_NAME | ไม่บังคับ; SAFEOP_SESSION | ไม่ใช้ | ใช้ SESSION_NAME แทน ไม่ตั้งทั้งคู่ |
| `AUTH_SESSION_IDLE_TIMEOUT` | อายุ session เมื่อไม่มีการใช้งาน (วินาที) | ไม่บังคับ; 1800 สูงสุด 86400 | 1800 | ตามนโยบาย session |
| `AUTH_SESSION_ABSOLUTE_TIMEOUT` | อายุ session สูงสุด (วินาที) | ไม่บังคับ; 3600 สูงสุด 604800 | 3600 | ตามนโยบาย session |
| `AUTH_PREAUTH_TIMEOUT` | อายุ challenge (วินาที) | ไม่บังคับ; 300 สูงสุด 900 | 300 | ตามนโยบาย |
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
| `DRIVER_SUPPORT_ENABLED` | เปิด Driver Support | ไม่บังคับ; false | false | ปิดจนได้รับอนุมัติ |
| `DRIVER_SUPPORT_API_KEY` | Service API key | บังคับเมื่อเปิด Driver Support | 64 ตัวอักษร hex พิมพ์เล็ก | เก็บใน secret manager ไม่ commit/log |
| `DRIVER_FILE_INTEGRATION_ENABLED` | เปิด Employee File API | ไม่บังคับ; false | false จนอนุมัติบัญชีทดสอบ | false จนอนุมัติ auth, eligibility และ upstream access |
| `DRIVER_FILE_LOCAL_M365_TENANT_ID` | Tenant GUID ที่อนุญาตอ่านไฟล์ | เมื่อทดสอบไฟล์ที่อนุมัติ | GUID ที่ IT อนุมัติ | ไม่ตั้งใน Production |
| `DRIVER_FILE_LOCAL_M365_OBJECT_ID` | Object GUID ของบัญชีทดสอบ | เมื่อทดสอบไฟล์ที่อนุมัติ | GUID ที่ IT อนุมัติ | ไม่ตั้งใน Production |

## ข้อกำหนดสำคัญ

- `ACCOUNT_PROFILE_LOCAL_M365_ENABLED` เปิดได้ด้วยค่า `true` ตรงตัวเท่านั้น ส่วน `DRIVER_SUPPORT_ENABLED` รองรับ true แบบไม่สนตัวพิมพ์หลัง trim; ค่าที่หายหรือผิดรูปแบบไม่อนุญาตให้เปิดบริการ
- Driver Support รองรับ local/production เมื่อเปิดและตั้ง key ถูกต้องเท่านั้น ค่าใน `$_ENV`, `$_SERVER` และ `getenv()` ต้องไม่ขัดแย้งกัน
- Local File API ต้องใช้ `APP_ENV=local`, เปิด Local Profile และ File Integration, เรียกจาก loopback, มี profile session ที่ยังไม่หมดอายุ และ tenant/object ID ตรง allowlist ที่ IT อนุมัติ ดู [File API](driver-file-api.md) สิทธิ์นี้ไม่ใช่ ERP session และไม่ให้สิทธิ์ API อื่น
- `config/authorization.php` ให้ `driver.read` เฉพาะ `Admin`, `AdminIT` และ `Safety`; Search/Get/Export กับ Production File APIs เรียก server-side middleware ซึ่ง refresh mapping, eligibility และ role ก่อนเข้าถึงข้อมูล
- `.env` จริง, vendor, cache และ logs ไม่ควรอยู่ใน Git; ใช้ `.env.example` และ `.env.production.example` เป็นแม่แบบเท่านั้น
- แยก Microsoft app registration และ ERP API origin ตาม environment; จำกัดสิทธิ์ directory ของ JWKS และ PHP session นอก webroot
- ชื่อฐานข้อมูล ตาราง SQL และขอบเขตคนขับเป็น business rules ไม่ใช่ environment variables
- Production domain, CORS, account eligibility, role provisioning in ERP, session topology และ upstream file-access security ยังรอ IT ยืนยัน

### Standalone ERP Authentication

`STANDALONE_ERP_AUTH_ENABLED=false` and `ERP_ACCOUNT_ELIGIBILITY_POLICY=deny_all` are present in both environment templates. Leave standalone authentication disabled until IT confirms the Production origin, session/cookie topology, read-only database access, and policy approval. `ERP_ACCOUNT_ELIGIBILITY_POLICY` accepts only `deny_all` or `mapped_user`; a missing value defaults to `deny_all`, and an unsupported value makes the Production authentication/protected-request configuration unavailable. `mapped_user` permits any unique ERP identity mapping established by the validated Microsoft tenant/object ID lookup; the verified `users` schema has no account-status field, so this option does not independently establish that an account is active. IT must approve this limitation before setting `mapped_user`. Set `STANDALONE_ERP_AUTH_ENABLED=false` to disable Production authentication; protected requests also re-evaluate the selected policy, so switching to `deny_all` invalidates existing standalone sessions on their next protected request. Enabling still requires Production-only mode, explicit frontend origin, valid Microsoft tenant/client configuration, restricted absolute JWKS cache location, Secure cookies and approved session topology. `DRIVER_FILE_INTEGRATION_ENABLED` must be enabled separately after IT confirms the upstream file access model.
