# Backend (PHP)

## Stack
- Production: PHP 7.4.33 (fpm-fcgi). Local CLI: 8.4.27 and 7.4.33 (E:\tools\php74\php.exe). Code must run on both.
- Do not claim production readiness: PHP-FPM, Linux rewrite, gd and fileinfo are unverified.

## Data and database
- ERP employee data is read through the SELECT-only retrieval account. Writes go only through the approved exceptions below.
- Approved exception: driver.create and driver.update for Admin, AdminHR and AdminIT (owner approved 2026-12-19), via the isolated write connection only.
- Approved exception (2026-12-19): employee.create / employee.update for Admin, AdminHR and AdminIT, and driver.delete / employee.delete (resign) for Admin, AdminHR and AdminIT (Admin added 2026-12-22, owner request). Resign moves the row to employee_mt_resign with DDATE and REASON (max 100 characters), only after migration 20261219_employee_resign_reason.sql runs. See docs/adminhr-driver-crud.md.
- Restore (2026-12-22, user request): archive.restore for Admin, AdminHR and AdminIT moves one row from employee_mt_resign or vehicles_data_bk back to the active table and deletes it from the archive (objects/ArchiveRepository.php). Needs DELETE on both archive tables: database/migrations/20261222_archive_restore_grants.sql.
- Approved exception (2026-12-23, owner approved): the GPS Admin system writes vehicles_data (VH_CODE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, DRIVER_NAME) and employee_mt.TEL server-to-server with X-API-Key (GPS_ADMIN_API_*), not a user session. DRIVER_CODE stays read-only; plate/province are editable here only. See docs/gps-admin-vehicle-api.md.
- Accounts (user decision 2026-12-22): ERP_WRITE_DB_USERNAME stays kpattgroup_vehicle on Production and local; do not switch to kpattgroup_admin (shared with the legacy ERP). DB_USERNAME is kpattgroup_read; despite the name it also writes kpattgroup_vehicles, kpattgroup_checkin and user_signatures.
- kpattgroup_account (ใบเบิกเงิน, งบ, ข้อมูลผู้รับเงิน; was kpattgroup_payment) is reached only through Database::connectAccount() with its own account ACCOUNT_DB_* (user decision 2026-12-28). No fallback to DB_USERNAME.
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
- arrange_status.read (สถานะจัดรถ, docs/arrange-status-api.md): AdminIT and Managing Director by role; in Operation only the highest position held there now (ArrangeStatus::withHeadPermission, user decision 2026-12-29). Read only, every factory. The handler is trip/arrange_status.php.
- trip_compare.read (ตารางเทียบจำนวนเที่ยว, docs/trip-compare-api.md): Account, Operation, Managing Director, AdminIT. Operation only its own factories (OpAccessScope), except its head (ArrangeStatus::isOperationHead). Read only; the counting rule is in objects/TripCompare.php.
- fuel.read / fuel.write (จัดการน้ำมัน, docs/fuel-api.md): Account, Admin, AdminHR, Managing Director, AdminIT. Writes need Origin + CSRF. Handlers live in trip/fuel_*.php. Never ask for or store the fuel card PIN.
- payment_request.use (ใบเบิกเงิน, docs/payment-request-api.md): every role; objects/PaymentRequestStore.php decides who sees and does what per request: only the owner, the department head while it waits for them, Account users with the review duty, Managing Director and the chosen accountant see it. The head follows from users.posit; stand-ins and the Managing Director in charge are chosen in pr_approvers (objects/PaymentApprovers.php). Writes need Origin + CSRF. AdminIT plays every part only where APP_ENV=local.
- Duties of Account users (review, pay, spending; docs/account-access-api.md) are data, set by the Managing Director with op_access.manage, not roles in config/authorization.php.
- Approved exception (user decision 2026-12-28): op_access.manage (Managing Director, AdminIT) changes role and posit in kpattgroup_user.users, deletes and restores accounts, only through objects/UserAccountStore.php. The legacy ERP signs in with the same table.
- payee.read / payee.write (ข้อมูลผู้รับเงิน, docs/vehicle-bank-account-api.md): Account writes, Managing Director and AdminIT read. Never writes vehicles_data.
- payee.document.read / payee.document.write (สำเนาบัตรประชาชน, หน้าสมุดบัญชี; same doc): Account and AdminIT only, not Managing Director (user decision 2026-12-29). One row per vehicle; a new file replaces the old one.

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
