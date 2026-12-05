# ERP Shared User Signature API

Signature data is private to the verified Microsoft account. Ownership uses the verified `m365_oid`; email is stored as account reference only and is refreshed on every successful PUT. The API does not use `users.ID` or `driver.read` for ownership or authorization.

## Endpoints

All responses use JSON and `Cache-Control: no-store`. GET returns the image as a data URI inside JSON.

### `GET /api/user/signature`

Requires an authenticated session. Production requires the existing standalone ERP session, identity refresh and configured eligibility policy. Local requires the verified Microsoft profile session, Local profile feature enabled, and loopback request. Development bypass is not accepted.

Saved signature:

```json
{
  "status": "success",
  "message": "Signature request completed.",
  "data": {
    "has_signature": true,
    "signature_name": "Example Name",
    "signature_image": "data:image/png;base64,iVBORw0KGgo...",
    "mime_type": "image/png",
    "updated_at": "2026-12-06 10:30:00"
  }
}
```

Without a saved signature, the API returns HTTP 200, `has_signature: false`, `signature_image: null`, `mime_type: null`, and defaults `signature_name` to the authenticated account's `users.fullname` (empty string only if that field is null).

### `PUT /api/user/signature`

Requires JSON, same-origin `Origin`, authenticated session, and `X-CSRF-Token` matching the token returned by the existing account profile/authentication response. Identity fields are never accepted from the body.

```http
PUT /api/user/signature
Content-Type: application/json
Origin: https://<configured-frontend-origin>
X-CSRF-Token: <csrfToken from authenticated profile>
Cookie: <authenticated session cookie>
```

```json
{
  "signature_name": "Example Name",
  "signature_image": "data:image/png;base64,<base64 image bytes>"
}
```

Success returns HTTP 200 with `data.saved: true`. Atomic `INSERT ... ON DUPLICATE KEY UPDATE` uses unique `m365_oid`; it updates email/name/image/MIME and `UDATE`, preserving `CDATE`.

### `DELETE /api/user/signature`

Requires same-origin `Origin`, authenticated session, and valid `X-CSRF-Token`. It deletes only `WHERE m365_oid = :oid`; repeated deletion is idempotent and returns HTTP 200 with `data.deleted: true`.

## Validation and errors

- Name: trimmed, non-empty UTF-8, at most 300 characters, no control characters.
- Image: PNG/JPEG data URI only; strict Base64; maximum decoded size 1 MiB; actual MIME checked by Fileinfo and image inspection; GD decode must succeed; maximum 8,000,000 pixels.
- Request body limit: 1,450,000 bytes. SVG, executable content, corrupted images and MIME mismatches are rejected.
- Email, tenant and OID come only from verified server-side sessions. The configured Microsoft tenant is checked per request. `m365_oid` is the sole owner key; a changed verified email updates the row for that OID.
- No role or `driver.read` permission is required. Authentication, Production eligibility, and CSRF remain enforced.

| HTTP | Error codes |
|---|---|
| 400 | `INVALID_REQUEST` |
| 401 | `AUTHENTICATION_REQUIRED` |
| 403 | `CSRF_REJECTED` |
| 405 | `METHOD_NOT_ALLOWED` |
| 413 | `REQUEST_TOO_LARGE`, `IMAGE_TOO_LARGE` |
| 415 | `UNSUPPORTED_MEDIA_TYPE`, `UNSUPPORTED_IMAGE_TYPE` |
| 422 | `INVALID_SIGNATURE_NAME`, `INVALID_SIGNATURE_IMAGE` |
| 500 | `SIGNATURE_OPERATION_FAILED`, `SIGNATURE_SERVICE_UNAVAILABLE` |
| 503 | `SIGNATURE_SERVICE_UNAVAILABLE`, `VERIFIED_EMAIL_UNAVAILABLE` |

Errors do not reveal whether another account has a signature or expose database details.

## Database and manual migration

Final table: `kpattgroup_user.user_signatures` with `ID`, `email`, unique `m365_oid`, `signature_name`, `signature_image MEDIUMBLOB`, `mime_type`, `CDATE`, `UDATE`. No `user_id`, `m365_tid`, or foreign key is used.

Required production table grants are `SELECT`, `INSERT`, `UPDATE`, `DELETE` on `kpattgroup_user.user_signatures` only. Existing authentication/eligibility code retains its current `users` read access. Do not grant global privileges. The developer manually migrated the Local table and the final schema was rechecked before synthetic CRUD integration testing. That test used a transaction and rolled back; the table remained empty afterward. Production grant verification and acceptance testing remain pending.

Read-only migration preflight:

```sql
SELECT COUNT(*) AS signature_count FROM kpattgroup_user.user_signatures;
SELECT COUNT(*) AS invalid_oid_count
FROM kpattgroup_user.user_signatures
WHERE m365_oid IS NULL OR TRIM(m365_oid) = ''
   OR m365_oid NOT REGEXP '^[A-Fa-f0-9]{8}-([A-Fa-f0-9]{4}-){3}[A-Fa-f0-9]{12}$';
SELECT COUNT(*) AS duplicate_oid_groups FROM (
  SELECT m365_oid FROM kpattgroup_user.user_signatures
  GROUP BY m365_oid HAVING COUNT(*) > 1
) AS duplicates;
```

An earlier Local inspection found the intermediate composite `(m365_tid, m365_oid)` unique key and zero signature rows. A later schema recheck confirmed the developer completed migration to unique `m365_oid`, with zero signature rows. For environments still using that intermediate schema, after backup and confirming zero invalid/duplicate OIDs, manually migrate in phpMyAdmin:

```sql
ALTER TABLE kpattgroup_user.user_signatures
  DROP INDEX uq_m365_identity,
  DROP COLUMN m365_tid,
  ADD UNIQUE KEY uq_m365_oid (m365_oid);
```

This SQL is documentation only; the Backend never executes DDL. If the table differs, do not apply this statement without adapting it.

## Local Postman guide

1. Sign in through the existing verified Microsoft Local profile flow. Do not use a development bypass.
2. Call `GET {{baseUrl}}/api/account/profile` with the Local session cookie; save `csrfToken` as a Postman variable.
3. Set `baseUrl` to the Local Frontend/API origin and preserve the authenticated session cookie.
4. Call `GET {{baseUrl}}/api/user/signature`; expect 200 and either the saved data URI or `has_signature: false`.
5. Call PUT with the JSON example, configured `Origin`, `Content-Type: application/json`, `X-CSRF-Token: {{csrfToken}}`, and session cookie.
6. Repeat GET to verify; call DELETE with Origin, CSRF header and cookie; GET should then return `has_signature: false`.
7. Verify missing/invalid CSRF returns 403, unauthenticated requests return 401, invalid images return documented errors, and no identity values are sent in JSON.

Use synthetic test signatures only. Never paste cookies, CSRF values, base64 images, or real signatures into logs or tickets. Production activation is outside this implementation.
