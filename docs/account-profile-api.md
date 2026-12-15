# SAFE-OP — API เข้าสู่ระบบ Microsoft 365 และข้อมูลบัญชี (Local)

เอกสารนี้อธิบาย Local Microsoft Account Profile API สำหรับ local development; แยกจาก Production standalone ERP Authentication API ซึ่งอธิบายไว้ในหัวข้อท้ายเอกสาร และไม่ใช่ role/authorization policy โดยตัวมันเอง

## เปิดใช้งานในเครื่อง

ตั้งค่าใน local `.env`:

```dotenv
APP_ENV=local
ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true
FRONTEND_URL=http://localhost:3000
MICROSOFT_TENANT_ID=<tenant-guid>
MICROSOFT_CLIENT_ID=<local-frontend-app-client-guid>
DB_HOST=127.0.0.1
DB_PORT=3307
DB_USERNAME=<read-only-account>
DB_PASSWORD=<local-secret>
```

`ACCOUNT_PROFILE_LOCAL_M365_ENABLED` ใน `.env.example` เป็น `false` โดยค่าเริ่มต้น Endpoint สำหรับ exchange, profile และ logout จะตอบ 404 ถ้า `APP_ENV` ไม่ใช่ `local` หรือ flag ไม่ใช่ `true` Production ใช้ standalone ERP authentication ที่ระบุในหัวข้อท้ายเอกสาร ไม่ใช้ Local profile session

`FRONTEND_URL` ต้องเป็น frontend origin ตรงตัว เช่น `http://localhost:3000` ไม่มี path หรือ slash ต่อท้าย เพราะ CORS ใช้ string นี้แบบ exact match

แอป Microsoft Entra ของ local frontend ต้องออก ID token ที่มี optional `email` claim ใน ID token และใช้ tenant/client ID ตรงกับ backend การจับคู่ใช้เฉพาะ signed `email` claim; backend ไม่ fallback ไปใช้ `preferred_username` เพราะสองค่านี้อาจต่างกัน สมมติฐานทางธุรกิจคือ email claim ที่ Entra tenant ออกให้เป็นอีเมลบริษัทที่อนุมัติให้ใช้แสดง profile เท่านั้น ไม่ใช่หลักฐานสำหรับให้สิทธิ์

Backend ตรวจ `m365_oid` เพิ่มเมื่อค่าในแถวนั้นไม่เป็น null/empty โดยเทียบกับ signed `oid` แบบไม่สนตัวพิมพ์เล็กใหญ่ หากไม่ตรงจะปฏิเสธ profile การ query ใช้ PDO connection ของ `kpattgroup_user` และ prepared statement; response มีเฉพาะ `fullname`, `role`, `posit`

## Login และ exchange

### 1. ขอ nonce challenge

```http
POST /api/auth/challenge
Origin: http://localhost:3000
Cookie: SAFEOP_PROFILE_SESSION=<browser-session>
```

ไม่มี request body ใช้ `credentials: "include"` เมื่อเรียกผ่าน browser

ตัวอย่าง Response ตาม Contract:

```json
{
  "status": "success",
  "message": "Authentication challenge created.",
  "data": {
    "nonce": "<synthetic-64-character-hex-nonce>",
    "expiresIn": 300
  }
}
```

Nonce path คือ `data.nonce`; อายุคือ `data.expiresIn` วินาที (`AUTH_PREAUTH_TIMEOUT`, default 300, สูงสุด 900) Server เก็บ hash ของ nonce ใน session และรับได้ครั้งเดียว การส่ง nonce ผิดไม่ consume nonce ที่ถูกต้อง แต่ challenge หมดอายุและ nonce ที่ consume แล้วจะใช้ซ้ำไม่ได้ การขอ challenge ใหม่จะล้าง local profile session เดิมก่อนเริ่ม sign-in

### 2. Sign in ด้วย Microsoft

Frontend ต้องเริ่ม Microsoft sign-in ด้วย nonce จาก challenge และใช้ interactive/account-selection flow เมื่อผู้ใช้เปลี่ยนบัญชี MSAL Browser request รองรับ `nonce` ใน request options และ `prompt: "select_account"` ([nonce](https://learn.microsoft.com/en-us/javascript/api/%40azure/msal-browser/redirectrequest?view=msal-js-latest), [prompt](https://learn.microsoft.com/en-us/javascript/api/%40azure/msal-common/commonauthorizationurlrequest?view=msal-js-latest)) ห้ามใช้ ID token เก่าหรือส่ง email/username ที่อ่านจาก UI ไปยืนยันตัวตน ต้องส่ง ID token ที่ได้จากการ sign-in ครั้งนี้และมี nonce ตรงกับ challenge

### 3. แลก ID token หนึ่งครั้ง

```http
`POST /api/auth/microsoft-profile-exchange` and `GET /api/account/profile` return Backend-calculated permissions from one role policy. The nine approved roles receive `driver.read`, `driver.export`, and `vehicle.read`; only `Admin` and `AdminHR` also receive `driver.sensitive.read`. Unlisted roles receive no permission. Client permissions only control menu/route presentation; server-side authorization remains authoritative.
Origin: http://localhost:3000
Content-Type: application/json
Cookie: SAFEOP_PROFILE_SESSION=<browser-session>

{"id_token":"<Microsoft ID token>"}
```

เรียกด้วย `credentials: "include"` ไม่มี `Authorization: Bearer` header Backend ตรวจ signature/JWKS, issuer, audience (`MICROSOFT_CLIENT_ID`), tenant (`MICROSOFT_TENANT_ID`), timestamps และ nonce; จากนั้น consume nonce ก่อน lookup ใช้ ID token เป็น assertion สำหรับ exchange ครั้งเดียว ไม่รับ token เดิมเป็น API credential ซ้ำ

เมื่อพบ profile หนึ่งรายการ ตัวอย่าง Response ตาม Contract:

```json
{
  "status": "success",
  "message": "Account profile retrieved successfully.",
  "data": {
    "fullname": "Example User",
    "role": "Admin",
    "posit": "Staff"
  }
}
```

Profile session มีเฉพาะ email, oid, tenant และเวลาหมดอายุ ไม่เก็บ ID token หรือ ERP access token ค่า role/posit เป็นค่าจากฐานข้อมูลและใช้เพื่อแสดงผลเท่านั้น

## อ่าน profile หลัง refresh

```http
GET /api/account/profile
Cookie: SAFEOP_PROFILE_SESSION=<profile-session>
```

ส่ง `credentials: "include"` ไม่มี body หรือ token header Backend ตรวจ profile session, tenant ที่ตั้งไว้ และ lookup บัญชีอีกครั้ง จึงตอบด้วย envelope และ `data` รูปแบบเดียวกับ exchange

## เปลี่ยนบัญชี

ก่อนเริ่ม sign-in บัญชีใหม่ ให้ล้าง profile state ใน frontend แล้วเรียก challenge ใหม่ จากนั้นเปิด Microsoft account-selection/sign-in flow ด้วย nonce ใหม่ Challenge endpoint ล้าง profile session เก่าก่อนออก nonce; ถ้า sign-in ใหม่ถูกยกเลิก GET profile จะตอบ 401 แทนการคืนข้อมูลบัญชีเก่า

อย่า restore profile ที่เก็บใน frontend ข้ามบัญชี ให้ถือ response จาก exchange หรือ GET profile ปัจจุบันเป็นข้อมูลแสดงผล และล้างข้อมูลใน memory/state เมื่อเริ่ม account switch หรือได้รับ 401

## Logout

```http
POST /api/account/logout
Origin: http://localhost:3000
Content-Type: application/json
Cookie: SAFEOP_PROFILE_SESSION=<browser-session>

{}
```

ส่ง `credentials: "include"` และ `Content-Type: application/json` ซึ่งทำให้ browser ใช้ CORS preflight ตามปกติ Endpoint ตรวจ Origin ให้ตรง `FRONTEND_URL` และลบเฉพาะ local profile state หากมี session data อื่นจะหมุน session ID และคง data นั้นไว้; ถ้า profile session เป็น state เดียวจะลบ session และ expire cookie การ logout ซ้ำหรือไม่มี profile session แล้วถือว่าสำเร็จ

ตัวอย่าง Response ตาม Contract (ไม่มี `data`):

```json
{"status":"success","message":"Profile session logged out."}
```

หลัง logout ให้ล้าง profile จาก frontend ทันที; GET profile ถัดไปตอบ 401 ถ้ายังไม่มี profile session ใหม่

## Cookie, CORS และอายุ session

- `config/core.php` อนุญาต CORS เฉพาะ Origin ที่ตรงกับ `FRONTEND_URL`, เปิด credentials และรองรับ methods `GET, POST, OPTIONS` กับ headers `Content-Type, Authorization, X-Requested-With` และ `AUTH_CSRF_HEADER` คำขอ preflight ตอบ 204
- ใช้ PHP session cookie ไม่ใช่ LocalStorage: HttpOnly, path จาก `AUTH_COOKIE_PATH` (default `/`), domain จาก `AUTH_COOKIE_DOMAIN` (default ว่าง), SameSite จาก `AUTH_COOKIE_SAMESITE` (default `Lax`), Secure เมื่อ HTTPS/`AUTH_COOKIE_SECURE=true`/SameSite=None
- ให้ frontend และ backend ใช้ hostname และ scheme เดียวกัน (เช่นทั้งคู่ใช้ `localhost` และ `http`) แม้ port ต่างกันได้ เพื่อให้ browser ส่ง session cookie กับ credentialed request ภายใต้ SameSite=Lax
- Local Profile ใช้ `AUTH_LOCAL_PROFILE_SESSION_NAME` ค่าเริ่มต้น `SAFEOP_PROFILE_SESSION` แยกจาก session ERP (`SESSION_NAME` หรือ `AUTH_SESSION_NAME`); เป็น browser-session cookie (`lifetime=0`)
- Pre-authentication challenge: 300 seconds. Approved Local profile and ERP sessions disable idle expiration and use a 604800-second absolute lifetime. Proposed Production values are idle expiration disabled and a 43200-second absolute lifetime, pending company IT approval. Configure with `AUTH_SESSION_IDLE_TIMEOUT`, `AUTH_SESSION_ABSOLUTE_TIMEOUT`, and `AUTH_PREAUTH_TIMEOUT`.
- PHP session ID หมุนเมื่อสร้าง challenge และเมื่อสร้าง profile sessionสำเร็จ; logout หมุน ID หากต้องรักษา session data อื่นไว้ หรือทำลาย session เมื่อไม่มี data อื่น
- Local profile session ไม่ทำให้ `AuthSession::authenticatedUser()` สำเร็จ จึงไม่ใช่ Production ERP session; Local File API สองรายการยังใช้ allowlist แยกตาม [คู่มือ File API](driver-file-api.md)

`POST /api/auth/microsoft-profile-exchange` and `GET /api/account/profile` return Backend-calculated permissions from one role policy. The nine approved roles receive `driver.read`, `driver.export`, and `vehicle.read`; only `Admin` and `AdminHR` also receive `driver.sensitive.read`. Unlisted roles receive no permission. Client permissions only control menu/route presentation; server-side authorization remains authoritative. In Local, this field does not make a profile session ERP-authenticated and does not change the file identity allowlist.

Production Search/Detail ใช้ `driver.read`; Export ใช้ `driver.export`; Profile Image ใช้ `driver.read`; ส่วน Health Check, Criminal Record, Driving License และ ID Card ใช้ `driver.sensitive.read` หลังยืนยัน standalone session และ revalidate ERP mapping/eligibility/role ทุกครั้ง การตรวจสิทธิ์เอกสารเกิดก่อนอ่าน file reference หรือเรียก upstream ส่วน Local Search/Detail/Export คง development bypass เฉพาะ `APP_ENV=local` และ loopback; Local file access ยังคงใช้ identity allowlist แยก

## Error contract จริง

ข้อผิดพลาดใช้รูปแบบจาก `sendResponse()` และไม่มี `data` เว้นแต่ระบุไว้:

```json
{"status":"error","message":"<ข้อความตาม endpoint>"}
```

| Status | Endpoint/เงื่อนไข | `message` |
|---|---|---|
| 204 | OPTIONS preflight ทุก endpoint | ไม่มี body |
| 400 | Exchange JSON ผิดรูปแบบ | `Invalid request body.` |
| 400 | Exchange ไม่มี `id_token` แบบ string | `id_token is required.` |
| 401 | Exchange token หรือ nonce ไม่ผ่าน | `Microsoft authentication failed.` |
| 401 | Profile ไม่มี session หรือ tenant ไม่ตรง | `Authentication required.` |
| 403 | Exchange/logout Origin ไม่ตรง | `Origin not allowed.` |
| 403 | Exchange/profile `m365_oid` ขัดแย้ง | `Account profile identity does not match.` |
| 404 | Exchange/profile/logout ถูกปิดนอก local mode | `Endpoint not available.` |
| 404 | Exchange/profile ไม่พบบัญชี | `Account profile not found.` |
| 405 | Method ไม่ตรงกับ endpoint | `Method not allowed.` (มี `Allow`) |
| 409 | Challenge พบ ERP authenticated session | `An authenticated session already exists.` |
| 409 | Exchange พบ ERP session ที่แทนที่ไม่ได้ | `Profile authentication cannot replace an ERP-authenticated session.` |
| 409 | Exchange/profile พบ email mapping ซ้ำ | `Account profile mapping is ambiguous.` |
| 413 | Exchange body เกิน 65,536 bytes | `Request body is too large.` |
| 415 | Exchange/logout ไม่ใช่ JSON | `Content-Type must be application/json.` |
| 401 | Token มี `email` claim ที่รูปแบบไม่ผ่าน validator | `Microsoft authentication failed.` |
| 422 | Signed identity ไม่มี optional `email` claim | `Verified Microsoft account has no usable email claim.` |
| 500 | Challenge สร้าง nonce ไม่สำเร็จ | `Unable to create authentication challenge.` |
| 500 | Exchange lookup query/data ผิดพลาด | `Unable to retrieve account profile.` |
| 500 | Exchange DB connection/config/session/other internal failure | `Unable to complete Microsoft profile exchange.` |
| 500 | Profile lookup/internal failure | `Unable to retrieve account profile.` |
| 500 | Logout invalidation ล้มเหลว | `Unable to log out of account profile.` |

สำหรับ `POST /api/account/logout`, logout ซ้ำ/ไม่มี profile session ตอบ 200 success ตาม contract ด้านบน

ข้อผิดพลาดก่อน endpoint ทำงาน เช่น PHP session bootstrap ล้มเหลว อาจเกิดก่อน `sendResponse()` และอยู่นอก error envelope ของ endpoint

## ข้อจำกัด

- API นี้ใช้เฉพาะ local development; production role/permission ยังคงต้องมาจาก ERP authentication ที่อนุมัติ
- ต้องตั้งค่า Entra ID token optional claim `email` ใน app registration ที่ใช้ local login มิฉะนั้น exchange ตอบ 422 ไม่มี fallback เป็น `preferred_username`
- Frontend ต้องส่ง nonce ใน Microsoft sign-in request และคง cookie credentials ให้ตรง host/scheme; หาก MSAL flow ที่ใช้อยู่ไม่สามารถส่ง nonce แล้วได้ ID token ที่มี nonce กลับมา ต้องปรับ frontend exchange flow ก่อน
- ห้ามบันทึก request body ของ exchange endpoint ใน reverse proxy/application logs เพราะมี ID token สำหรับ exchange ครั้งเดียว
- PHP SAPI ที่ให้บริการ endpoints ต้องมี `session.save_path` ที่เขียนได้และจำกัดสิทธิ์; ในการตรวจ HTTP ภายในงานนี้ต้องกำหนด path ไปยัง temp directory เพราะ path ปริยายของ Laragon ใน sandbox เขียนไม่ได้
- Automated tests ใช้ข้อมูลจำลอง ส่วนการเข้าสู่ระบบจริงผ่าน Browser ใน Local ได้รับการยืนยันจากผู้ทดสอบแล้ว แต่ยังไม่ได้ยืนยันสิทธิ์ SELECT บน Production

## Standalone ERP Authentication API (Production, disabled by default)

`STANDALONE_ERP_AUTH_ENABLED` และ `ERP_ACCOUNT_ELIGIBILITY_POLICY` มีค่าเริ่มต้น `false` และ `deny_all` ตามลำดับ เมื่อต้องการเปิดใช้งาน Backend ต้องทำงานด้วย `APP_ENV=production`, กำหนด `FRONTEND_URL` แบบ HTTPS, ตั้ง `MICROSOFT_TENANT_ID`, `MICROSOFT_CLIENT_ID`, `MICROSOFT_JWKS_CACHE_DIR` เป็น absolute path ที่เหมาะสม และใช้ Secure session cookies ค่าจริงของ Production ต้องมาจาก deployment environment; Local App Registration แยกจาก Production policy รับเฉพาะ `deny_all` กับ `mapped_user`; ค่าอื่นทำให้ Production authentication/protected-request configuration unavailable แบบ fail-closed

| Request | Contract |
|---|---|
| `POST /api/auth/challenge` | ใช้ cookie session และ exact configured Origin; ออก nonce ใช้ครั้งเดียวพร้อม expiry |
| `POST /api/auth/microsoft-login` | รับ cookie session, exact Origin และ JSON `{ "id_token": "..." }`; validate Microsoft token, consume nonce, lookup mapping ด้วย tenant/object ID แล้วสร้าง standalone application session |
| `GET /api/account/profile` | Restore standalone session, ตรวจ ERP mapping ใหม่ และคืน `id`, `fullname`, `role`, `posit`, `csrfToken`, `permissions` ที่ Backend คำนวณ |
| `POST /api/account/logout` | ต้องมี standalone session, exact Origin, JSON Content-Type และ CSRF header; invalidate application session และ expire cookie |

เมื่อ policy ที่เลือกอนุญาต ERP mapping สำเร็จ login จะคืน `{ "user": { "id", "fullname", "role", "posit" }, "csrfToken" }` ใน standard `data` envelope เมื่อใช้ค่าเริ่มต้น `deny_all` login ตอบ `401 Authentication failed.` แบบทั่วไปสำหรับทุก identity response จะไม่คืน Microsoft/ERP access token, email claim หรือ session identifier Local profile exchange/profile/logout ยังคงแยกและใช้ได้เฉพาะเมื่อ Local flag เปิดใน Local environment

`deny_all` ปฏิเสธทุก Production account และเป็นค่าเริ่มต้น `mapped_user` อนุญาตบัญชีที่ผ่าน Microsoft tenant/object validation และ map กับ ERP user ได้เพียงหนึ่งแถว โดยไม่กรอง role schema `users` ไม่มี account-status field จึงยืนยัน active status หรือ eligibility อื่นไม่ได้ IT ต้องอนุมัติให้ unique identity mapping เป็นหลักฐาน eligibility ก่อนเลือกค่านี้ Policy factory เดียวกันใช้ใน login, profile restoration และ protected Driver Information requests (รวม Employee File middleware); หากเปลี่ยนเป็น `deny_all` session เดิมถูก invalidate เมื่อ profile/protected request ครั้งถัดไป จนกว่า IT อนุมัติและ deploy ข้อกำหนด Production ให้คง `STANDALONE_ERP_AUTH_ENABLED=false` ไว้ Local profile authentication แยกจาก Production

Application logout invalidates the ERP application cookie only; it does not sign the user out of Microsoft Entra or clear an upstream ERP session. Microsoft logout is a separate frontend MSAL action. ERP role/profile fields are refreshed from the current identity mapping on profile restoration and before each protected Driver Information request. A deleted or ambiguous mapping invalidates the session.
