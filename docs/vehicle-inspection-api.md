# Vehicle Inspection Vehicle Lookup API

`GET /api/vehicle-inspection/vehicle?plate={registrationPlate}` requires the trusted server-side `vehicle.read` permission. The current allowed roles are `Admin`, `AdminIT` and `Maintenance`.

For local development, access additionally requires `APP_ENV=local`, `ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true`, a loopback client connection, and a valid, non-expired backend-established Local Microsoft Profile session. The backend verifies the session tenant, resolves email/object ID through the existing ERP account mapping, and checks the current role for each request. Forwarding headers and frontend role/permission values are not trusted. Production continues to require the existing ERP-authenticated session and eligibility checks; a Local Profile session is never accepted as Production authentication.

The current development topology keeps the React dev server bound to `127.0.0.1` and proxies `/api` to `127.0.0.1:8000`; the documented PHP server is also bound to loopback. Keep both bindings loopback-only. The backend uses the direct `REMOTE_ADDR` and does not infer client locality from proxy headers.

The required `plate` value is trimmed, must be a scalar valid UTF-8 string without control characters, and may contain at most 50 Unicode characters (the verified `VH_REGIS_PLATE VARCHAR(50)` column length). Duplicate `plate` query keys are rejected. Matching uses the repository's exact, case-sensitive stored-byte comparison; the API does not uppercase or otherwise normalize registration plates.

The current frontend mock differs: `vehicleLookupMock.js` trims and uppercases the search input and compares mock plates without case sensitivity. Do not treat mock lookup behavior as the backend contract; case normalization requires a separately approved contract change.

On success the JSON envelope contains six data fields: vehicleId (string), registrationPlate, driverName, customerFactory, customerShortName and drivingLicenseType. Relationship fields may be null. customerFactory is resolved from customer_data.FULL_NAME and customerShortName from customer_data.SHORT_NAME using the existing customer code relationship in one prepared query. When duplicate rows for a customer code disagree on a name, that name field is null; a conflicting SHORT_NAME does not discard an unambiguous FULL_NAME. The endpoint reads vehicles_data and related employee information through kpattgroup_admin, and customer information through kpattgroup_mk. It does not access kpattgroup_vehicles.

Expected statuses: `200` found, `400` invalid query (after authorization), `401` authentication required/invalid, `403` forbidden or ineligible, `404` not found, `405` unsupported method (after authorization), `500` unexpected lookup failure and `503` authorization configuration/dependency unavailable. The shared core handles CORS preflight `OPTIONS` with `204` before the endpoint authorization check. Internal database details are not returned.
