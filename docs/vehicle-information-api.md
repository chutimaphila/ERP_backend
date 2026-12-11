# Vehicle Information Search API

Internal Vehicle Information API for the ERP web application. This API is separate from the external Driver Support service. It does not provide export or document upload/download routes. Vehicle detail and partial update are available; Create and Delete are not implemented.

## Routes and authorization

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/api/vehicle/read` | Search and filter vehicles |
| GET | `/api/vehicle/search` | Alias of `/api/vehicle/read`; same handler |
| GET | `/api/vehicle/filters` | Dynamic customer and GPS options plus fixed approved status categories |
| GET | `/api/vehicle/get?id=123` | Retrieve one vehicle by ID, including customer display names and document presence flags |
| GET | `/api/vehicle/customers` | Unique customer CODE, SHORT_NAME, and FULL_NAME values for forms |
| PUT/PATCH | `/api/vehicle/update` | Admin-only partial update |

All routes require the existing standalone ERP server session and a current identity resolved through `StandalonePrincipalResolver`. Read routes use `vehicle.read`, which is granted to Account, Operation, Marketing, Maintenance, Admin, AdminHR, Managing Director, Safety, and AdminIT. Update additionally requires the exact backend role `Admin` and `vehicle.update`; AdminHR and AdminIT do not receive it. Update requires the trusted Origin, JSON content type, and current CSRF token. Client role/permission values are ignored. Local development does not bypass this authorization; with standalone auth disabled by default, the routes fail closed.

## Vehicle detail

`GET /api/vehicle/get?id=123` accepts one positive integer ID. It returns 404 when that ID does not exist. The response includes vehicle detail fields, customer CODE, `CUSTOMER_SHORT_NAME`, `CUSTOMER_FULL_NAME`, normalized tax expiry, and boolean document-presence flags. Raw document references and filenames are never returned. If the customer code is missing, unknown, or ambiguous, both customer display names are `null`.

## Customer lookup

`GET /api/vehicle/customers` returns only `CODE`, `SHORT_NAME`, and `FULL_NAME` for nonblank customer codes that resolve to exactly one `customer_data` row. Ambiguous duplicate codes are omitted. Vehicle rows continue storing the customer CODE; the table uses SHORT_NAME and detail uses FULL_NAME. This endpoint is read-only and uses the existing `kpattgroup_mk` connection.

## Vehicle update

`PUT` and `PATCH /api/vehicle/update` accept a JSON object with exactly `id` and `fields`:

```json
{
  "id": 123,
  "fields": {
    "VH_GPS": "GPS-X",
    "DRIVER_CODE_OLD": "OLD-001"
  }
}
```

`id` is only the record locator. `fields` must contain at least one approved editable field. The update is partial: omitted fields and all existing document references remain unchanged. The server sets `UDATE` in the `Asia/Bangkok` timezone. `CDATE` and `INPUT_BY` are never changed by this endpoint.

Editable fields:

- `VH_CODE`, `VH_TYPE`, `VH_REGIS_DATE`, `VH_GPS`, `VH_CHECKUP_DATE`, `VH_MIDYEAR_CHECKUP_DATE`
- `INRC_NAME`, `INRC_POLICY_NO`, `INRC_EXP_DATE`, `ACT_NAME`, `ACT_POLICY_NO`, `ACT_EXP_DATE`
- `TAX_NUMBER`, `TAX_PAY_DATE`, `TAX_EXP_DATE`, `TAX_REF_NO`
- `DRIVER_CODE_OLD`, `DRIVER_NAME`
- `OWNER_NAME`, `OWNER_ADDRESS`, `OWNER_DISTRICTS`, `OWNER_AMPHURES`, `OWNER_PROVINCES`, `OWNER_ZIPCODE`, `OWNER_TEL`
- `M_CUSTOMER`

String lengths and nullability follow the Local `vehicles_data` schema. Date values must be valid `YYYY-MM-DD` SQL dates; valid Buddhist Era dates are accepted and stored as submitted. `M_CUSTOMER` must be a nonblank CODE of at most five characters that resolves to exactly one customer row. Customer names cannot be submitted in place of CODE. Customer master is never modified.

The endpoint rejects update fields `ID`, `VH_REGIS_PLATE`, `VH_REGIS_PROVINCE`, and `DRIVER_CODE`, as well as `UDATE`, `CDATE`, `INPUT_BY`, and document references `VH_REGIS_FILENAME`, `VH_CHECKUP_FILENAME`, `INRC_FILENAME`, `ACT_FILENAME`, and `TAX_FILENAME`. Registration plate/province are immutable after creation; Driver CODE is system-managed. Document upload, replacement, and deletion are disabled.

Updates use `Database::connectVehicleWrite()` for the vehicle transaction and the existing read-only `kpattgroup_mk` connection for customer validation. The write account must have only `SELECT, INSERT, UPDATE, DELETE` on `vehicles_data` and `SELECT, INSERT` on `vehicles_data_bk`; Update itself only reads and updates `vehicles_data`. The connection uses `VEHICLE_WRITE_DB_HOST`, `VEHICLE_WRITE_DB_PORT`, `VEHICLE_WRITE_DB_NAME`, `VEHICLE_WRITE_DB_USERNAME`, and `VEHICLE_WRITE_DB_PASSWORD`. Credentials must be provisioned through the runtime environment and must not be committed.

The repository begins a transaction, locks the target ID, verifies any submitted customer CODE, performs one allowlisted partial `UPDATE`, sets the server timestamp, and commits. Missing IDs return 404. Database constraint conflicts return 409. Invalid request JSON or ID returns 400; invalid/forbidden fields return 422; unauthenticated requests return 401; non-Admin requests return 403; database/configuration failures return a generic 500.

## Search request

Example using synthetic values:

```http
GET /api/vehicle/read?keyword=VAN&customer=C001&gps=GPS-X&tax_status=30_DAYS&owner=COMPANY&page=1&limit=50
```

| Parameter | Default | Accepted values |
| --- | --- | --- |
| `keyword` | empty | Up to 100 characters; searches VH_CODE, VH_REGIS_PLATE, DRIVER_NAME and OWNER_NAME. `%`, `_` and `!` are treated literally. |
| `customer` | `ALL` | `ALL` or a customer code (up to 5 characters) |
| `gps` | `ALL` | `ALL`, `__MISSING__`, or an exact provider value (up to 50 characters) |
| `tax_status` | `ALL` | `ALL`, `MISSING`, `EXPIRED`, `1_WEEK`, `30_DAYS`, `VALID` |
| `owner` | `ALL` | `ALL`, `COMPANY`, `OTHER` |
| `page` | `1` | Positive integer |
| `limit` | `50` | Positive integer; capped at 1000, matching Driver read maximum |

All filters combine with AND and apply in SQL before count and pagination. Results sort by unique `ID ASC`. Duplicate or blank VH_CODE rows remain separate. There is no active/inactive filter.

## Response

Successful search response (synthetic values):

```json
{
  "status": "success",
  "success": true,
  "message": "Vehicles retrieved successfully.",
  "data": [
    {
      "ID": 123,
      "VH_CODE": "VAN-01",
      "VH_TYPE": "VAN",
      "VH_REGIS_PLATE": "AB-1234",
      "VH_REGIS_PROVINCE": "Province X",
      "TAX_EXP_DATE": "2026-12-31",
      "TAX_EXPIRY_STATUS": {"code": "EXPIRING_SOON", "alertLevel": "30_DAYS", "daysLeft": 22},
      "VH_GPS": "GPS-X",
      "OWNER_NAME": "Example Company Ltd.",
      "OWNER_CATEGORY": "OTHER",
      "DRIVER_NAME": "Example Driver",
      "CUSTOMER_SHORT_NAME": "Example Customer",
      "UDATE": "2026-12-01 09:30:00",
      "DOCUMENTS": {"registration": true, "insurance": false, "act": true, "tax": true}
    }
  ],
  "pagination": {"total": 1, "page": 1, "limit": 50, "totalPages": 1}
}
```

Nullable vehicle and customer values are JSON `null`. Display placeholders belong to the frontend. Customer code is not returned in vehicle rows; customer short names come from batch lookup. Missing or conflicting customer mappings produce `CUSTOMER_SHORT_NAME: null`. `DRIVER_NAME` is the stored Vehicle Master name; employee master and historical driver codes are not used. No document reference, decoded filename, storage path, or URL is returned. `DOCUMENTS` booleans mean a non-empty reference is recorded only; they do not verify that a file exists or can be opened. Owner name is preserved; category is `COMPANY` only for an exact trimmed match to the approved company name, otherwise `OTHER`.

## Filter options

`GET /api/vehicle/filters` returns:

```json
{
  "status": "success",
  "success": true,
  "message": "Vehicle filter options retrieved successfully.",
  "data": {
    "customer": {"all": "ALL", "options": [{"value": "C001", "label": "Example Customer"}]},
    "gps": {"all": "ALL", "missing": "__MISSING__", "options": [{"value": "GPS-X", "label": "GPS-X"}, {"value": "__MISSING__", "label": null, "missing": true}]},
    "tax_status": {"all": "ALL", "options": [{"value": "MISSING", "label": "Missing"}, {"value": "EXPIRED", "label": "Expired"}, {"value": "1_WEEK", "label": "Expiring today through 7 days"}, {"value": "30_DAYS", "label": "Expiring in 8 through 30 days"}, {"value": "VALID", "label": "Valid for more than 30 days"}]},
    "owner": {"all": "ALL", "options": [{"value": "COMPANY", "label": "บริษัท กุ้งพัฒนา ทรานสปอร์ต จำกัด"}, {"value": "OTHER", "label": "อื่น ๆ"}]}
  }
}
```

Customer options include customer codes occurring in the vehicle scope and their short name; an unavailable label is `null`, never the raw code. GPS providers are queried dynamically; missing GPS appears only when present in the data. Owner and tax categories are the approved fixed categories, not record counts.

## Tax date policy

The API returns strict ISO `YYYY-MM-DD` Gregorian dates. Stored years greater than 2400 are shifted by 543; Gregorian years such as 2026 remain unchanged. Null, zero, invalid, and unnormalizable dates return null and status `MISSING`. Date-only evaluation uses `Asia/Bangkok`, aligned to the Thai application operating timezone. Boundaries match the existing Driver Information helper: past dates are `EXPIRED`; today through 7 days is `EXPIRING_SOON/1_WEEK`; 8 through 30 days is `EXPIRING_SOON/30_DAYS`; more than 30 days is `VALID`. The same normalized SQL expression and application date are used for search filtering and total counts before pagination. Database dates are never modified.

## Errors and operational boundaries

Existing response conventions are used: 400 invalid request/parameters, 401 unauthenticated, 403 missing permission or rejected Origin/CSRF, 405 unsupported method, 409 database constraint conflict, 415 non-JSON update body, 422 invalid or prohibited update field, 503 auth/configuration unavailable, and generic 500 for repository failures. Internal SQL details are not returned. Read APIs select explicit vehicle columns; detail returns only document-presence booleans. Update uses the dedicated least-privilege Vehicle Write connection and changes only allowlisted columns plus server-managed `UDATE`. Create, Delete, and Export are not implemented. The legacy vehicle download paths remain unverified and are not called or exposed here. Production database grants and PHP-FPM configuration require separate verification.

The implementation uses PHP 7.4-compatible syntax. Run the normal test suite with each `tests/*Test.php` in a separate PHP process. `tests/VehicleInformationLocalIntegration.php` performs guarded read-only checks; `tests/VehicleWriteDatabaseLocalVerification.php` verifies the dedicated Local account's target, allowed table grants, SELECT access, and denial of unrelated table access without modifying data or attempting DDL. Both must run only against the approved loopback host, port 3307, and database names.
