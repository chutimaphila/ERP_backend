# Backend (PHP)

## Stack
- Production: PHP 7.4.33 (fpm-fcgi). Local CLI: 8.4.27 and 7.4.33 (E:\tools\php74\php.exe). Code must run on both.
- Do not claim production readiness: PHP-FPM, Linux rewrite, gd and fileinfo are unverified.

## Data and database
- ERP employee data is read through the SELECT-only retrieval account. Writes go only through the approved exceptions below.
- Approved exception: driver.create and driver.update for Admin, AdminHR and AdminIT (owner approved 2026-12-19), via the isolated write connection only.
- Approved exception (2026-12-19): employee.create / employee.update for Admin, AdminHR and AdminIT, and driver.delete / employee.delete (resign) for Admin, AdminHR and AdminIT (Admin added 2026-12-22, owner request). Resign moves the row to employee_mt_resign with DDATE and REASON (max 100 characters), only after migration 20261219_employee_resign_reason.sql runs. See docs/adminhr-driver-crud.md.
- Use prepared statements. Inspect the real schema before writing queries.

## Auth
- Validate the Microsoft ID token server-side. Never trust identity or roles from the frontend.
- Enforce authentication, authorization, Origin and CSRF on the server.
- ERP tokens stay server-side. POST /api/user/365login is an unverified contract: do not rely on it.
- Production auth is enabled in the Production .env (owner confirmed 2026-12-15). .env.example keeps the safe defaults (STANDALONE_ERP_AUTH_ENABLED=false, deny_all) for new machines; see docs/deployment.md.
- Roles: config/authorization.php is the source to check.
- trip.read / trip.unlock / trip.confirm / trip.cut: AdminIT, Operation, Managing Director only (unlock, confirm and cut need Origin + CSRF).
- ลิงก์รถเสริม (extra vehicles, docs/trip-management-api.md): the list needs trip.read; making / showing / cancelling a link + code needs trip.confirm, Origin + CSRF and the factory scope (the code lets its holder confirm the vehicle's rounds).
- conduct.read / conduct.write (คะแนนความประพฤติ, docs/conduct-score-api.md): AdminIT, Operation, Managing Director only (record and cancel need Origin + CSRF). Handlers live in trip/conduct_*.php.

## Feature flags: keep off
- Signature storage stays in blob mode; dual-write and file-only disabled. No application migration.
  Read docs/user-signature-api.md before touching signatures.
- Driver file integration stays disabled.
- KPN DRIVER is enabled in Production (confirmed 2026-12-18: the conduct score page works live). Trip Management and conduct score use it.
- Do not change Driver Support contracts. Accident Report is out of backend scope.

## Test
- `powershell -File scripts/run-tests.ps1` รัน `tests/*Test.php` ทุกไฟล์บน PHP 7.4 และ 8.4 (exit 0 = ผ่าน) ใช้ `-Filter 'Driver*'` เพื่อรันบางส่วน
- สคริปต์ `*Acceptance.php`/`*Integration.php` ที่ไม่ลงท้าย `Test.php` เป็น opt-in ห้ามรันโดยไม่ได้รับอนุมัติ
- สคริปต์ตั้ง gd/fileinfo และ OPENSSL_CONF ให้เฉพาะ process (ไม่แก้ php.ini) ข้าม `UserSignatureProductionEndpointTest` เพราะต้องมี MariaDB ชั่วคราวที่ 127.0.0.1:3307 ตั้งเอง ใช้ `-IncludeDatabase` เมื่อเตรียมแล้ว (ดู docs/user-signature-local-acceptance-runbook.md)
