# Phase 3C — Production API entrypoint

## Application design

`production_api.php` is the fixed PHP-FPM entrypoint for the approved same-origin API deployment. It reads the original request URI and passes it to `ApiRouteDispatcher`, which resolves requests through `config/api_routes.php` and includes only a fixed, allowlisted endpoint file inside the Backend release root.

The route boundary maps `/new-erp/api/...` to the existing internal `/api/...` route key. A direct `/api/...` request also resolves to the internal contract for local compatibility. Production dispatch accepts canonical `/api/...` keys only; legacy direct PHP paths and non-API routes are not exposed by this entrypoint. The public web-server mapping must send only `/new-erp/api/...` to this script.

The dispatcher does not rewrite method, query, body, headers, or endpoint response data. Endpoint files retain their current CORS, OPTIONS, method, authentication, authorization, JSON, and binary response behavior. Unknown paths, traversal attempts, and invalid route targets receive a generic JSON 404. Dispatch failures are logged without exposing exception details to clients.

`router.php` remains restricted to PHP's built-in development server. It now uses the same dispatcher without a production prefix and retains the existing local route allowlist, including legacy local paths.

## Proposed directory separation

```text
<DirectAdmin public web root>/
  existing ERP files and route handling   # preserve
  new-erp/                                 # Frontend build only

<IT-approved private application root>/
  backend-release/
    production_api.php
    config/
    objects/
    middleware/
    account/
    auth/
    driver/
    driver-support/
    vendor/
    .env                                   # protected, never web-accessible

<IT-approved private runtime root>/
  PHP sessions
  JWKS cache
  restricted application/PHP logs
```

The actual private paths, ownership, permissions, `open_basedir`, PHP-FPM pool, and runtime storage are deployment decisions for IT. Do not set the Backend repository root as a public document root.

## Web-server mapping proposal — not production-ready configuration

The environment is confirmed as DirectAdmin 1.715 with Apache 2.4.63, Nginx 1.27.1.2, and PHP 8.4 `fpm-fcgi`. The active request flow between Nginx, Apache, and PHP-FPM still needs inspection. The following behavior is required regardless of the selected DirectAdmin integration:

| Public request | Intended handler | Required routing behavior |
|---|---|---|
| `/new-erp/api/<endpoint>` | Fixed private `production_api.php` through PHP-FPM | Keep the original URI and query so the dispatcher removes only `/new-erp` before allowlist lookup. |
| Unknown `/new-erp/api/<endpoint>` | `production_api.php` | Return the generic API JSON 404; never return Frontend `index.html`. |
| `/new-erp/<frontend-route>` | Frontend `new-erp/index.html` fallback | Apply only when no API route, static asset, or real file matches. |
| `/new-erp/static/<asset>` | Frontend static file | Serve the exact asset; do not rewrite to the SPA. |
| Existing `/api/...` | Existing ERP handler | Preserve current mapping and precedence. |
| Existing `/api_kpatt/...` | Existing KPATT handler | Preserve current mapping and precedence. |

The intended API flow is: request `/new-erp/api/driver/read?keyword=...` → verified web-server rule → fixed private PHP-FPM script → internal allowlist key `/api/driver/read` → existing `driver/read.php` handler. This is a routing proposal, not an instruction to install a generic server snippet.

- Match `/new-erp/api/` before Frontend SPA fallback rules.
- Pass the fixed private `production_api.php` as the PHP script; never derive `SCRIPT_FILENAME` from the request path.
- Preserve the original `REQUEST_URI` (including `/new-erp/api/...`), query string, request method, request body, cookies, `Authorization`, and other required headers.
- Send `/new-erp/` Frontend document routes to the SPA fallback only after API, existing ERP, existing `/api/`, `/api_kpatt/`, static asset, and real file handling are excluded.
- Keep the existing ERP and its `/api/` and `/api_kpatt/` routes unchanged.
- Disable PHP error display in Production and direct error logs to an IT-approved private destination.

For Nginx, IT should implement an exact-prefix location and a fixed FastCGI script target only after verifying whether this DirectAdmin installation uses Nginx-to-Apache proxying or direct Nginx-to-FPM handling. For Apache, IT should implement an exact-prefix rule using the configured PHP-FPM handler after verifying `AllowOverride`, rewrite, and proxy/FastCGI settings. Do not copy generic socket paths or assume `.htaccess` is active.

Before enabling the mapping, verify that the route does not shadow the existing ERP's `/api/` or `/api_kpatt/`, and test API failure responses with the Frontend SPA fallback enabled.

## Session and security checks

- Preserve endpoint authentication and authorization. Production auth and employee-file integration remain disabled until their existing approvals/configuration are completed.
- Confirm that `SESSION_NAME` is unique from the existing ERP session cookie and set `AUTH_COOKIE_PATH` to the approved `/new-erp` scope. Confirm `Secure`, `HttpOnly`, `SameSite`, CSRF, and cookie-domain behavior with IT and the ERP owner.
- Confirm PHP-FPM receives the `Authorization` header required by authentication and Driver Support integrations.
- Keep `.env`, source internals, Composer metadata, `vendor`, sessions, logs, and JWKS cache outside public HTTP access.
- No database or production-server access is part of this phase.

## Verification limits and Phase 3D

Local verification uses PHP CLI 8.4.27 and the built-in server integration harness. This verifies shared dispatch logic and endpoint compatibility but does not prove the target PHP-FPM SAPI, DirectAdmin route configuration, `open_basedir`, file permissions, or production cookie/header propagation.

Phase 3D coordinates the Frontend API base path with the Backend `/new-erp/api/` public mapping while preserving the internal `/api/...` contract. The Frontend API configuration must not be changed in Phase 3C. The real DirectAdmin request flow remains unverified and must be confirmed before deployment.

## Production artifact and branch policy

Use feature branches for deployment work. Complete review, regression testing, and Production compatibility checks before an approved merge into `main`. Generate final Production artifacts exclusively from approved `main` revisions in both repositories. Preserve `v1.0.0-rc.2`; do not merge unrelated or unfinished modules. Explicit project-owner approval is required before merge, commit, push, or deployment.
