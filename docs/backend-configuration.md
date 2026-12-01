# SAFE-OP Backend Configuration

Copy `.env.example` to `.env` for local development. Never commit `.env` or put real credentials in this document. The application loads `.env` through `config/bootstrap.php`. Ensure deployment-provided values are exposed to PHP through `$_ENV`; config classes consume them without putting environment-specific values into driver business queries.

## Environment variables

| Variable | Purpose | Required | Local example | Production requirements |
| --- | --- | --- | --- | --- |
| `APP_ENV` | Selects local-only behavior and security defaults | Optional; defaults to `production` | `local` | Set exactly `production`; any other value is rejected |
| `DB_HOST` | MariaDB host | Yes | `127.0.0.1` | IT-approved database hostname or IP |
| `DB_PORT` | MariaDB TCP port | Optional; defaults to `3306` | `3307` | Set the approved port if not `3306` |
| `DB_USERNAME` | MariaDB account | Yes | Empty until configured | Least-privilege account supplied by IT |
| `DB_PASSWORD` | MariaDB password | Required outside local development | Empty only for a local DB that permits it | Required; provide through deployment secrets |
| `ERP_API_BASE_URL` | ERP API origin used by `ErpApiClient` | Yes when ERP API client is used | `https://erp.example.invalid` placeholder | Approved HTTPS origin from IT; host only, no path, query, user info or fragment |
| `ERP_API_TIMEOUT` | ERP request timeout in seconds | Optional; defaults to `15`, range `1–300` | `15` | Set to an approved operational limit |
| `FRONTEND_URL` | Single allowed browser origin for CORS and same-origin checks | Optional locally; defaults to `http://localhost:3000` | `http://localhost:3000` | Exact HTTPS origin; no path, query, credentials or fragment |
| `SESSION_NAME` | PHP session cookie name | Optional; defaults to `SAFEOP_SESSION` | `SAFEOP_SESSION` | Use an application-specific name if required |
| `AUTH_LOCAL_PROFILE_SESSION_NAME` | Isolated cookie name for local Microsoft profile-only state | Optional; defaults to `SAFEOP_PROFILE_SESSION` | `SAFEOP_PROFILE_SESSION` | Local profile flow is disabled in production; keep distinct from `SESSION_NAME` |
| `AUTH_SESSION_NAME` | Legacy alias for `SESSION_NAME` when the latter is absent | Optional; defaults to `SAFEOP_SESSION` | Not used | Prefer `SESSION_NAME`; do not set both |
| `AUTH_SESSION_IDLE_TIMEOUT` | Idle session timeout in seconds | Optional; defaults to `1800`, maximum `86400` | `1800` | Set to the approved session policy |
| `AUTH_SESSION_ABSOLUTE_TIMEOUT` | Absolute session lifetime in seconds | Optional; defaults to `3600`, maximum `604800` | `3600` | Set to the approved session policy |
| `AUTH_PREAUTH_TIMEOUT` | Pre-authentication challenge lifetime in seconds | Optional; defaults to `300`, maximum `900` | `300` | Set to the approved policy |
| `AUTH_COOKIE_PATH` | Session cookie path | Optional; defaults to `/` | `/` | Narrow to the deployment path if applicable |
| `AUTH_COOKIE_DOMAIN` | Session cookie domain; empty means host-only | Optional | Empty | Set only when approved for the deployment topology |
| `AUTH_COOKIE_SAMESITE` | Cookie SameSite mode | Optional; defaults to `Lax` | `Lax` | Use `Lax` or `Strict` unless the approved topology requires `None` |
| `AUTH_COOKIE_SECURE` | Local cookie Secure behavior (`true`, `false`, `auto`) | Optional; defaults to `auto` | `auto` | `false` is rejected; production cookies are Secure |
| `AUTH_CSRF_HEADER` | CSRF request header name | Optional; defaults to `X-CSRF-Token` | `X-CSRF-Token` | Keep aligned with the approved client contract |
| `MICROSOFT_TENANT_ID` | Microsoft tenant used for ID token validation | Required when Microsoft auth is invoked | Empty until the local app registration is selected | IT supplies the production tenant ID |
| `MICROSOFT_CLIENT_ID` | Application audience for ID token validation | Required when Microsoft auth is invoked | Empty until the local app registration is selected | IT supplies the production app registration client ID; it may differ from local |
| `MICROSOFT_JWKS_CACHE_DIR` | Runtime JWKS cache directory | Optional locally; uses OS temp directory | Omit to use the OS temp directory; if set, use an absolute path | Required absolute path outside the public web root with restricted filesystem permissions |
| `MICROSOFT_JWKS_CACHE_TTL` | JWKS cache lifetime in seconds | Optional; defaults to `21600` | `21600` | `1–2592000`, and at least the refresh interval |
| `MICROSOFT_JWKS_REFRESH_INTERVAL` | Minimum interval between JWKS refreshes in seconds | Optional; defaults to `60` | `60` | `1–86400` |
| `MICROSOFT_JWKS_TIMEOUT` | JWKS network timeout in seconds | Optional; defaults to `5` | `5` | `1–30` |
| `MICROSOFT_JWKS_MAX_RESPONSE_BYTES` | Maximum JWKS response size | Optional; defaults to `1048576` | `1048576` | `1024–10485760` |
| `MICROSOFT_CLOCK_SKEW` | Allowed token clock skew in seconds | Optional; defaults to `60` | `60` | `0–300`, subject to identity policy |
| `MICROSOFT_MAX_TOKEN_BYTES` | Maximum accepted ID token size | Optional; defaults to `16384` | `16384` | `1024–65536` |
| `ACCOUNT_PROFILE_LOCAL_M365_ENABLED` | Enables local Microsoft profile-only endpoints | Optional; defaults to disabled | `false` | Must remain `false`; it is effective only with `APP_ENV=local` |
| `DRIVER_SUPPORT_ENABLED` | Enables the Driver Support service endpoint | Optional; defaults to disabled | `false` | Keep `false` until production integration is approved |
| `DRIVER_SUPPORT_API_KEY` | Driver Support service credential | Required only when that local service is enabled | Provision a 64-character lowercase hex key locally | Provision through an approved secret manager; do not commit or log |
| `DRIVER_FILE_INTEGRATION_ENABLED` | Enables local on-demand employee health-check/profile-image endpoints | Optional; defaults to `false` | Keep `false` unless testing with an ERP-authenticated session and an approved role policy | Must remain `false`; file endpoints are unavailable in production until trusted ERP authentication and authorization are integrated |

`ACCOUNT_PROFILE_LOCAL_M365_ENABLED` accepts only exact `true` to enable. `DRIVER_SUPPORT_ENABLED` accepts case-insensitive `true` after trimming. Missing or invalid values fail closed. Driver Support supports only `local` or `production` when explicitly enabled; keep the production template disabled by default. The Microsoft and Driver Support configuration classes validate their bounded numeric settings and identifiers.

## Security and deployment notes

- Actual `.env` files, runtime cache, logs and vendor dependencies are ignored by Git. `.env.example` and `.env.production.example` are the only intentionally tracked environment templates.
- `ERP_API_BASE_URL` and Microsoft identifiers are environment-specific. Production and local Microsoft application registrations must be configured independently.
- The JWKS cache contains runtime key data. Configure a production absolute directory outside the document root; the provider restricts directory and file permissions where the platform supports them.
- `config/authorization.php` intentionally remains empty until IT approves role mappings. Code paths that invoke `RoleAuthorizationPolicy` therefore deny access by default. The existing Driver Search, Detail and CSV endpoints do not yet invoke the session/role middleware; production authentication integration for those endpoints remains pending IT confirmation.
- `DRIVER_FILE_INTEGRATION_ENABLED` is a local-only development switch. Local file endpoints additionally require a loopback request, an ERP-authenticated session, and the existing `driver.read` role permission. The empty authorization map denies every role. Production endpoints fail closed even if the flag is set to `true`.
- Production ERP authentication/session integration, ERP role mapping and the production CORS origin still require IT confirmation. This configuration document does not define those contracts.
- Database names, table names, SQL and driver scope remain application business rules and are not environment variables.
