# Backend (PHP)

## Stack
- Production: PHP 7.4.33 (fpm-fcgi). Local CLI: 8.4.27 and 7.4.33 (E:\tools\php74\php.exe). Code must run on both.
- Do not claim production readiness: PHP-FPM, Linux rewrite, gd and fileinfo are unverified.

## Data and database
- ERP employee data is read-only, using the SELECT-only retrieval account.
- Approved exception: driver.create (AdminIT) and driver.update (AdminHR), via the isolated write connection only.
- Driver resign is disabled: no route, no driver.delete grant.
- Use prepared statements. Inspect the real schema before writing queries.

## Auth
- Validate the Microsoft ID token server-side. Never trust identity or roles from the frontend.
- Enforce authentication, authorization, Origin and CSRF on the server.
- ERP tokens stay server-side. POST /api/user/365login is an unverified contract: do not rely on it.
- Production auth stays disabled by default (STANDALONE_ERP_AUTH_ENABLED=false, deny_all). mapped_user needs IT approval.
- Roles: config/authorization.php is the source to check.
- trip.read / trip.unlock: AdminIT, Operation, Managing Director only.

## Feature flags: keep off
- Signature storage stays in blob mode; dual-write and file-only disabled. No application migration.
  Read docs/user-signature-api.md before touching signatures.
- Driver file integration and KPN DRIVER stay disabled.
- Do not change Driver Support contracts. Accident Report is out of backend scope.
