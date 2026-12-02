# Vehicle Inspection Vehicle Lookup API

`GET /api/vehicle-inspection/vehicle?plate={registrationPlate}` requires the trusted server-side `vehicle.read` permission. The current allowed roles are `Admin`, `AdminIT` and `Maintenance`.

The required `plate` value is trimmed, must be a scalar valid UTF-8 string without control characters, and may contain at most 50 Unicode characters (the verified `VH_REGIS_PLATE VARCHAR(50)` column length). Duplicate `plate` query keys are rejected. Matching uses the repository's exact, case-sensitive stored-byte comparison; the API does not uppercase or otherwise normalize registration plates.

The current frontend mock differs: `vehicleLookupMock.js` trims and uppercases the search input and compares mock plates without case sensitivity. Do not treat mock lookup behavior as the backend contract; case normalization requires a separately approved contract change.

On success the existing JSON envelope returns only `vehicleId` (string), `registrationPlate` (stored value), `driverName`, `customerFactory` and `drivingLicenseType`; relationship fields may be `null`. The endpoint reads `vehicles_data` and related employee information through `kpattgroup_admin`, and customer information through `kpattgroup_mk`. It does not access `kpattgroup_vehicles`.

Expected statuses: `200` found, `400` invalid query (after authorization), `401` authentication required/invalid, `403` forbidden or ineligible, `404` not found, `405` unsupported method (after authorization) and `500` unexpected internal failure. The shared core handles CORS preflight `OPTIONS` with `204` before the endpoint authorization check. Internal database details are not returned.
