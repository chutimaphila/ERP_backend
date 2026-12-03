# Vehicle Inspection Vehicle Master APIs

Both endpoints require the trusted server-side `vehicle.read` permission. The current allowed roles are `Admin`, `AdminIT` and `Maintenance`.

For local development, access additionally requires `APP_ENV=local`, `ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true`, a loopback client connection, and a valid, non-expired backend-established Local Microsoft Profile session. The backend verifies the session tenant, resolves email/object ID through the existing ERP account mapping, and checks the current role for each request. Forwarding headers and frontend role/permission values are not trusted. Production continues to require the existing ERP-authenticated session and eligibility checks; a Local Profile session is never accepted as Production authentication.

The current development topology keeps the React dev server bound to `127.0.0.1` and proxies `/api` to `127.0.0.1:8000`; the documented PHP server is also bound to loopback. Keep both bindings loopback-only. The backend uses the direct `REMOTE_ADDR` and does not infer client locality from proxy headers.

## Exact vehicle lookup

`GET /api/vehicle-inspection/vehicle?plate={registrationPlate}` performs an exact lookup. The required `plate` value is trimmed, must be a scalar valid UTF-8 string without control characters, and may contain at most 50 Unicode characters (the verified `VH_REGIS_PLATE VARCHAR(50)` column length). Duplicate `plate` query keys are rejected. Matching uses the repository's exact, case-sensitive stored-byte comparison; the API does not uppercase or otherwise normalize registration plates.

Success (`200`) returns these seven `data` fields:

```json
{
  "status": "success",
  "message": "Vehicle retrieved successfully.",
  "data": {
    "vehicleId": "123",
    "registrationPlate": "TEST-001",
    "vehicleType": "BUS",
    "driverName": "Example Driver",
    "customerFactory": "Example Factory",
    "customerShortName": "EXAMPLE",
    "drivingLicenseType": "Type 1"
  }
}
```

`vehicleType` is the raw `vehicles_data.VH_TYPE` value. Known values include `BUS`, `MINIBUS`, `VAN`, `PICKUP` and `VEHICLE_ADDON`; null and unexpected values are returned as stored, without mapping. Relationship fields may be null. `customerFactory` is resolved from `customer_data.FULL_NAME` and `customerShortName` from `customer_data.SHORT_NAME`. When duplicate customer rows disagree, only the ambiguous name field is null; a conflict in `SHORT_NAME` does not discard an unambiguous `FULL_NAME`.

## Partial vehicle search

`GET /api/vehicle-inspection/search?keyword={plateSubstring}` searches `vehicles_data.VH_REGIS_PLATE` for a partial plate match. `keyword` is required, trimmed, valid UTF-8 without control characters, and limited to 50 Unicode characters. Duplicate `keyword`, `page` or `limit` parameters are rejected.

Optional pagination follows Driver Search conventions: `page` is a positive integer, default `1`; `limit` is a positive integer, default `1000`, capped at `1000`. Results have deterministic ordering by `VH_REGIS_PLATE ASC, ID ASC`. The response includes the total match count and total pages. An empty result is a successful `200` response with `data: []` and `totalPages: 0`.

Matching uses MariaDB's column collation (`utf8mb3_unicode_ci` in the verified local schema): substring matching follows its case- and accent-insensitive comparison rules. User-provided `%`, `_` and the escape character `!` are escaped, so they are treated as literal characters rather than LIKE wildcards. SQL parameters are prepared and bound. Customer short names are resolved in one batched query per result page; missing or ambiguous short names are null. Search does not filter vehicle types or employee eligibility.

Example:

```http
GET /api/vehicle-inspection/search?keyword=TEST&page=1&limit=20
```

```json
{
  "status": "success",
  "success": true,
  "message": "Vehicles retrieved successfully.",
  "data": [
    {
      "vehicleId": "123",
      "registrationPlate": "TEST-001",
      "vehicleType": "BUS",
      "customerShortName": "TEST"
    }
  ],
  "pagination": {
    "total": 1,
    "page": 1,
    "limit": 20,
    "totalPages": 1
  }
}
```

## Errors and data access

Expected statuses for both endpoints: `400` invalid query parameters (after authorization), `401` authentication required/invalid, `403` forbidden or ineligible, `405` unsupported method (after authorization), `500` unexpected lookup failure and `503` authorization configuration/dependency unavailable. Exact lookup returns `404` when no plate matches. Search returns `200` with an empty list when no keyword matches. Internal database details are not returned. The shared core handles CORS preflight `OPTIONS` with `204` before endpoint authorization.

Vehicle and employee master data are read through `kpattgroup_admin`; customer data is read through `kpattgroup_mk`. Both are ERP master databases and are SELECT-only within this module. Neither endpoint accesses `kpattgroup_vehicles`.
