# SAFE-OP Employee File API

## Scope and current availability

SAFE-OP proxies only the employee health-check document and profile image. Criminal records, identity cards, and driving-license documents are not supported.

The application reads the reference from `kpattgroup_admin.employee_mt` only when a dedicated file endpoint is requested. References and upstream URLs are never returned to the browser, added to Driver Search/Detail/CSV, included in Driver Support responses, or written to application logs.

The upstream contract supplied by IT is:

| SAFE-OP file | Upstream request |
| --- | --- |
| Health check | `GET https://www.kpattgroup.com/api/download/employee_healthcheckup?healthcheck_file={HEALTHCHECKUP_NAME}` |
| Profile image | `GET https://www.kpattgroup.com/api/download/employee_profile?profile={PROFILEIMAGE_NAME}` |

SAFE-OP builds these fixed requests using RFC 3986 query encoding. Frontend input cannot select an upstream host, path, parameter name, or filename. Automated tests use a mocked transport and synthetic files; they never contact the ERP File API. A live upstream request occurs only after a local request passes the integration, loopback, and applicable user authorization checks.

## SAFE-OP endpoints

```http
GET /api/driver/health-check-document?code={CODE}
GET /api/driver/profile-image?code={CODE}
```

`CODE` is the existing driver identifier. The endpoint checks the active driver scope, then selects only the requested reference column with a prepared statement. Duplicate eligible `CODE` rows are rejected; the endpoint never chooses the first reference arbitrarily.

Successful responses contain the validated binary file directly:

- Health check: `Content-Type: application/pdf`, generated filename `employee-health-check.pdf`, attachment disposition.
- Profile image: `Content-Type` is one of `image/jpeg`, `image/png`, or `image/webp`; the generated filename extension matches the validated format and disposition is inline.
- Both set `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, and a content length measured after bounded buffering and validation.

Errors use the existing JSON response envelope and are not forwarded from upstream:

| HTTP | Meaning |
| --- | --- |
| 400 | Invalid or ambiguous query parameters or invalid `CODE` |
| 401 | No valid, unexpired local Microsoft Profile Session (local M365 file policy) |
| 403 | Request is not loopback, or the verified local tenant/object ID is not allowlisted; the production ERP policy also denies `driver.read` |
| 404 | Driver/reference or upstream file not found |
| 405 | Method other than GET |
| 409 | More than one eligible driver row matches the `CODE` |
| 502 | Upstream error, unsupported content, MIME/signature mismatch, or transfer failure |
| 503 | Integration disabled/unavailable or local allowlist configuration is missing or invalid |

Errors use `Cache-Control: no-store` (endpoint-generated errors add `private`). Upstream response bodies, headers, cookies, filenames, and detailed transport errors are not passed to the caller.

## Transfer constraints

The following are provisional application limits, not verified ERP constraints:

| File | MIME allowlist | Maximum response | Request timeout |
| --- | --- | ---: | ---: |
| Health check | `application/pdf` | 20 MiB | 30 seconds |
| Profile image | `image/jpeg`, `image/png`, `image/webp` | 5 MiB | 15 seconds |
| All requests | TLS verification on; redirects disabled | — | 5-second connect timeout |

The client buffers no more than the applicable limit and validates the upstream MIME header against file signatures before sending a successful response. HTML, JSON, SVG, executable and unsupported formats are rejected. Obvious PDF active-action markers are rejected, but the proxy is not a structural PDF sanitizer and cannot guarantee detection of compressed or obfuscated active content. Documents are not persisted. Health-check PDFs are delivered as attachments; IT must confirm upstream PDF production controls before release.

## Authentication and authorization status

`DRIVER_FILE_INTEGRATION_ENABLED` defaults to `false`. Production is always unavailable in this implementation, including when the setting is mistakenly set to `true`; its existing ERP session and `driver.read` authorization path remains unchanged. Local activation requires `APP_ENV=local`, `ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true`, an explicit file integration flag, a loopback request, a valid unexpired Local Microsoft Profile Session, and an exact match to the locally configured verified Microsoft tenant ID and object ID. This permission is limited to these two file endpoints and does not create an ERP session or grant any other permission. Missing, malformed, or conflicting allowlist configuration denies access. Email, domain, role, and frontend-supplied claims are not used for authorization.

For approved local testing, configure the following in the backend's local environment after IT has confirmed that the Microsoft account is company-authorized:

```dotenv
APP_ENV=local
ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true
DRIVER_FILE_INTEGRATION_ENABLED=true
DRIVER_FILE_LOCAL_M365_TENANT_ID=<IT-approved tenant GUID>
DRIVER_FILE_LOCAL_M365_OBJECT_ID=<IT-approved test account object GUID>
```

Obtain the GUIDs through the approved Microsoft/IT administration process and set them only in the developer's untracked local environment. Do not copy them from browser query parameters or hardcode them in tracked source. Keep the feature disabled until approval is confirmed. The upstream file host and endpoint paths are fixed in the backend; do not add the host or document references to frontend configuration.

No roles or user override are configured here. IT must confirm the canonical case-sensitive ERP values for Safety and AdminIT, production authentication/session context, and an immutable trusted identity for the designated IT Support user. The email address alone is not an authorization credential. The future AdminIT override must come from a verified tenant/object ID or an IT-approved immutable ERP subject, not frontend claims.

Driver Support service API-key authorization is a separate machine-to-machine contract and does not authorize these user file endpoints.

## IT and production blockers

Before production activation, IT must confirm:

- Upstream method, access-control behavior, expected response statuses and content types, supported formats, file-size distributions, and rate limits.
- Whether the reference behaves as a bearer capability and how the upstream prevents unauthorized reference access.
- Production ERP authentication/session integration and trusted role/identity claims.
- Canonical Safety/AdminIT role values and the trusted IT Support tenant/object ID or equivalent immutable subject.
- Approved audit, privacy, and retention requirements for health-check documents.

Production deployment must also provide HTTPS, restricted backend-to-ERP network access, secret management if upstream access control changes, rate limiting, and production log review. Do not expose the `tests/` tree or its synthetic HTTP router through the web server. Do not enable the production flag until authentication and authorization are integrated and reviewed.
