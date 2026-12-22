# Vehicle Information Search API

Internal Vehicle Information API for the ERP web application. This API is separate from the external Driver Support service. It provides a privacy-limited CSV export and does not provide vehicle document upload/download routes. Vehicle detail, create, partial update, and archive/delete are available.

## Routes and authorization

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/api/vehicle/read` | Search and filter vehicles |
| GET | `/api/vehicle/search` | Alias of `/api/vehicle/read`; same handler |
| GET | `/api/vehicle/filters` | Dynamic customer and GPS options plus fixed approved status categories |
| GET | `/api/vehicle/get?id=123` | Retrieve one vehicle by ID, including customer display names and document presence flags |
| GET | `/api/vehicle/customers` | Unique customer CODE, SHORT_NAME, and FULL_NAME values for forms |
| GET | `/api/vehicle/document?id=123&type=registration` | View a registration, insurance, act or tax document inline |
| PUT/PATCH | `/api/vehicle/update` | Admin-only partial update |
| POST | `/api/vehicle/create` | Admin-only vehicle creation |
| DELETE | `/api/vehicle/delete` | Admin-only archive and delete by ID |
| POST | `/api/vehicle/export` | Export approved general vehicle fields as CSV |

Production routes require the existing standalone ERP server session and a current identity resolved through `StandalonePrincipalResolver`. Local development profile sessions can access read, create, update, delete, and export routes when the Backend grants the matching effective permissions and the request passes local CSRF validation. Read routes use `vehicle.read`, which is granted to Account, Operation, Marketing, Maintenance, Admin, AdminHR, Managing Director, Safety, and AdminIT. Export additionally requires `vehicle.export`, granted to those same nine roles. Create requires `vehicle.create`, granted only to AdminIT. Update requires `vehicle.update`, granted to Admin, AdminHR and AdminIT (AdminIT added 2026-12-17); Delete requires `vehicle.delete`, granted to Admin, AdminHR and AdminIT. JSON POST/PUT/PATCH/DELETE routes require the trusted Origin, JSON content type, and current CSRF token. Client role/permission values are ignored. Local development does not bypass this authorization; with standalone auth disabled by default, the routes fail closed.

Document access requires an authenticated standalone or Local Microsoft profile session with both `vehicle.read` and `vehicle.document.read` before database reference lookup. Set `VEHICLE_FILE_INTEGRATION_ENABLED=true` to enable retrieval. The server reads the stored reference for the requested ID and type and uses the configured HTTPS `ERP_API_BASE_URL`. For the supplied Legacy endpoints the origin is `https://kpattgroup.com`. The corresponding boolean in `DOCUMENTS` indicates whether a reference exists. Missing files return 404.

## Vehicle export

`POST /api/vehicle/export` returns a UTF-8 CSV with a UTF-8 BOM. The request is JSON, and the selected columns may be any subset of this fixed list; output order always follows this list:

| Field | CSV label |
| --- | --- |
| `VH_CODE` | `เบอร์รถ` |
| `VH_TYPE` | `ประเภทรถ` |
| `VH_REGIS_PLATE` | `ทะเบียนรถ` |
| `VH_REGIS_PROVINCE` | `จังหวัดทะเบียน` |
| `TAX_EXP_DATE` | `วันสิ้นอายุป้ายทะเบียนภาษี` |
| `ACT_EXP_DATE` | `วันหมดอายุ พ.ร.บ.` |
| `INRC_EXP_DATE` | `วันหมดอายุประกัน` |
| `VH_GPS` | `GPS` |
| `OWNER_NAME` | `เจ้าของรถ` |
| `DRIVER_NAME` | `ผู้ขับรถ` |
| `CUSTOMER_SHORT_NAME` | `บริษัทที่วิ่งงาน` |
| `UDATE` | `อัปเดตล่าสุด` |

Example request:

```json
{
  "scope": "FILTERED",
  "columns": ["VH_CODE", "VH_REGIS_PLATE", "CUSTOMER_SHORT_NAME"],
  "filters": {
    "keyword": "VAN",
    "customer": "ALL",
    "gps": "ALL",
    "tax_status": "ALL",
    "owner": "ALL"
  }
}
```

Scopes are exactly `SELECTED`, `FILTERED`, and `ALL`. `SELECTED` requires a non-empty `ids` array of positive integers; IDs are deduplicated and only matching records are returned. Request bodies larger than 65,536 bytes are rejected; this bounds selected-ID input and its prepared SQL parameter list without adding a separate ID-count business limit. `FILTERED` accepts the same `keyword`, `customer`, `gps`, `tax_status`, and `owner` criteria as Vehicle Search and returns all matches, without Search pagination. `ALL` ignores search filters and pagination. All scopes use deterministic `ID ASC` ordering. The export reads `vehicles_data` through the existing `kpattgroup_admin` read connection and resolves customer short names through the existing read-only `kpattgroup_mk.customer_data` lookup. Missing or ambiguous customer mappings yield an empty CSV cell; customer codes are never exported as names. Tax dates use the existing Gregorian normalization policy.

Only the eight listed fields can be requested. Document references, filenames, URLs, paths, and document-presence flags are not selected. CSV cells beginning with spreadsheet formula characters (including after leading whitespace/control characters) are prefixed with an apostrophe. The response uses `text/csv; charset=UTF-8`, a fixed date-based filename, and no-store cache headers. CSV generation uses bounded database batches and a temporary stream; no export records are retained as a second in-memory collection.

## Vehicle create

`POST /api/vehicle/create` accepts a JSON object containing only `fields` and returns HTTP 201 with the generated ID:

```json
{
  "fields": {
    "VH_CODE": "SYN-001",
    "VH_TYPE": "Truck",
    "VH_REGIS_PLATE": "SYN-PLATE",
    "VH_REGIS_PROVINCE": "Province X",
    "M_CUSTOMER": "00001"
  }
}
```

The only mandatory field is `VH_REGIS_PLATE` (50). `VH_CODE` (15), `VH_TYPE` (50) and `VH_REGIS_PROVINCE` (50) may be blank or omitted: they are NOT NULL columns, so a blank is stored as an empty string (2026-12-22). Optional fields are `VH_REGIS_DATE`, `VH_GPS` (50), `VH_CHECKUP_DATE`, `VH_MIDYEAR_CHECKUP_DATE`, `INRC_NAME` (50), `INRC_POLICY_NO` (50), `INRC_EXP_DATE`, `ACT_NAME` (50), `ACT_POLICY_NO` (50), `ACT_EXP_DATE`, `TAX_NUMBER` (50), `TAX_PAY_DATE`, `TAX_EXP_DATE`, `TAX_REF_NO` (50), `DRIVER_CODE` (6), `DRIVER_CODE_OLD` (100), `DRIVER_NAME` (100), `OWNER_NAME` (100), `OWNER_ADDRESS` (100), `OWNER_DISTRICTS` (50), `OWNER_AMPHURES` (50), `OWNER_PROVINCES` (50), `OWNER_ZIPCODE` (10), `OWNER_TEL` (50), and nullable `M_CUSTOMER` (5). String limits count Unicode characters. Dates must be valid SQL `YYYY-MM-DD` dates; existing Backend date handling accepts Buddhist Era years and stores the submitted value unchanged. Registration plate and province are preserved as submitted and database unique constraints remain authoritative; a constraint conflict returns 409.

The handler generates `ID` through AUTO_INCREMENT and sets both `CDATE` and `UDATE` to the Backend clock in `Asia/Bangkok`. `INPUT_BY` is omitted and remains NULL because the verified schema permits NULL and no trusted mapping from the authenticated principal to this legacy field is defined. `DRIVER_CODE` is optional and is not inferred from `DRIVER_CODE_OLD` (see Assigned driver below). The client cannot submit ID, timestamps, INPUT_BY, document references or unknown fields. Without an uploaded registration file `VH_REGIS_FILENAME` is stored as `''` (the column is NOT NULL without a default, and legacy rows use the same value); the other document references remain NULL; upload and filename fabrication are not supported.

If `M_CUSTOMER` is supplied, it must resolve to exactly one row in the read-only `kpattgroup_mk.customer_data` master. The canonical `CODE` is stored. Unknown or ambiguous codes are rejected; customer names are never accepted as substitutes and the master is never modified. Omission is valid because the verified vehicle column is nullable.

Create uses the dedicated `Database::connectVehicleWrite()` connection and a transaction. Only an explicit allowlist of fields plus server-generated `CDATE`/`UDATE` is inserted; database failures roll back and internal SQL details are not returned. Success is HTTP 201 with `{"status":"success","message":"Vehicle created successfully.","data":{"id":123}}`. Invalid JSON returns 400, invalid or prohibited fields/customer mapping 422, unauthenticated requests 401, non-Admin requests 403, duplicate/constraint conflicts 409, unsupported methods 405, non-JSON requests 415, and unavailable auth/configuration 503.

## Vehicle archive and delete

`DELETE /api/vehicle/delete` accepts exactly one positive integer ID:

```json
{"id":123}
```

The repository locks that source ID in a transaction, reads the explicit 38-column vehicle mapping, inserts those original values and all document references into `vehicles_data_bk`, adds a Backend-generated `DDATE` in `Asia/Bangkok`, then deletes the source by ID. It checks that the archive insert and source delete each affect exactly one row before commit. Archive constraint conflicts return 409; a later retry returns 404 because the source no longer exists. Any failure before commit rolls back both operations. Existing historical archive values, including zero dates, are not changed.

The verified archive schema requires `VH_REGIS_DATE` to be non-NULL while the source allows NULL. To preserve the original record without inventing a date, a vehicle with a NULL `VH_REGIS_DATE` is not archived or deleted; the transaction rolls back and the API returns 409 with a schema-limitation message. This remains a deletion limitation until the archive schema changes through a separately approved database change.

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
- `DRIVER_CODE`, `DRIVER_CODE_OLD`, `DRIVER_NAME`
- `OWNER_NAME`, `OWNER_ADDRESS`, `OWNER_DISTRICTS`, `OWNER_AMPHURES`, `OWNER_PROVINCES`, `OWNER_ZIPCODE`, `OWNER_TEL`
- `M_CUSTOMER`

String lengths and nullability follow the Local `vehicles_data` schema. Date values must be valid `YYYY-MM-DD` SQL dates; valid Buddhist Era dates are accepted and stored as submitted. `M_CUSTOMER` must be a nonblank CODE of at most five characters that resolves to exactly one customer row. Customer names cannot be submitted in place of CODE. Customer master is never modified.

The endpoint rejects update fields `ID`, `VH_REGIS_PLATE`, `VH_REGIS_PROVINCE`, as well as `UDATE`, `CDATE`, `INPUT_BY`, and document references `VH_REGIS_FILENAME`, `VH_CHECKUP_FILENAME`, `INRC_FILENAME`, `ACT_FILENAME`, and `TAX_FILENAME`. Registration plate/province are immutable after creation; Document upload, replacement, and deletion are disabled.

### Assigned driver

On create and update, `DRIVER_CODE` is the `EMPLOYEE_CODE` of a working driver (driver position and `RESIGN IS NULL`), otherwise 422. The Backend sets `DRIVER_NAME` to that employee's `FNAME LNAME` and ignores any name sent with it. On update, `DRIVER_CODE: null` clears both.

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
      "ACT_EXP_DATE": "2026-04-05",
      "INRC_EXP_DATE": "2026-06-30",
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

Nullable vehicle and customer values are JSON `null`. `TAX_EXP_DATE`, `ACT_EXP_DATE`, and `INRC_EXP_DATE` are returned as normalized Gregorian `YYYY-MM-DD` strings, or `null` for missing/zero/invalid dates; the frontend may display a placeholder for `null`. Customer code is not returned in vehicle rows; customer short names come from batch lookup. Missing or conflicting customer mappings produce `CUSTOMER_SHORT_NAME: null`. `DRIVER_NAME` is the stored Vehicle Master name; employee master and historical driver codes are not used. No document reference, decoded filename, storage path, or URL is returned. `DOCUMENTS` booleans mean a non-empty reference is recorded only; they do not verify that a file exists or can be opened. Owner name is preserved; category is `COMPANY` only for an exact trimmed match to the approved company name, otherwise `OTHER`.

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

Existing response conventions are used: 400 invalid request/parameters, 401 unauthenticated, 403 missing permission or rejected Origin/CSRF, 405 unsupported method, 409 database constraint conflict, 415 non-JSON write body, 422 invalid or prohibited write field, 503 auth/configuration unavailable, and generic 500 for repository failures. Internal SQL details are not returned. Read APIs select explicit vehicle columns; detail returns only document-presence booleans. Update changes only allowlisted columns plus server-managed `UDATE`; Create inserts only allowlisted fields plus server-managed timestamps. The legacy vehicle download paths remain unverified and are not called or exposed here. Production database grants and PHP-FPM configuration require separate verification.

The implementation uses PHP 7.4-compatible syntax. Run the normal test suite with each `tests/*Test.php` in a separate PHP process. `tests/VehicleInformationLocalIntegration.php` performs guarded read-only checks; `tests/VehicleWriteDatabaseLocalVerification.php` verifies the dedicated Local account's target, allowed table grants, SELECT access, and denial of unrelated table access without modifying data or attempting DDL. Both must run only against the approved loopback host, port 3307, and database names.

## Vehicle management authorization update

The trusted Backend role policy grants `vehicle.document.read` to `Account`, `Admin`, `AdminHR`, and `AdminIT` only. `GET /api/vehicle/document?id={positive ID}&type={registration|insurance|act|tax}` requires a current authenticated principal with both `vehicle.read` and `vehicle.document.read` before resolving a database-owned file reference or calling the legacy file service. A Local Microsoft profile session is checked against its refreshed Backend profile for both permissions. Other known roles receive 403; missing authentication receives 401. The request never accepts a filename or direct path. The file reference is resolved for the requested vehicle ID and document type by `VehicleFileRepository`; the response streams through the existing proxy.

`vehicle.create`, `vehicle.update` and `vehicle.delete` are granted to `Admin`, `AdminHR` and `AdminIT`. `POST /api/vehicle/create` uses the existing JSON `{"fields":{...}}` contract, returns 201 with `data.id`, and now accepts the same Local Microsoft profile session plus trusted-origin and CSRF checks as the update route. It remains restricted by the Backend policy and the explicit `VehicleCreateValidator` field allowlist. No document file or reference is accepted by create. Existing duplicate/constraint conflicts return 409.

The Frontend Excel workflow calls the protected Vehicle CSV export endpoint and converts its authorized response into a real XLSX workbook in the browser. The Backend CSV endpoint and its allowlist remain unchanged for existing clients.

Physical upstream vehicle file storage and direct public web access remain outside this proxy's control and require separate hosting verification. This endpoint does not claim to remove any direct legacy public URLs.
## Vehicle registration with documents

Create also accepts multipart/form-data with JSON strings named fields (object) and documents (ordered array of file part names) and one to four individual file parts named registration, insurance, act or tax. Send the existing CSRF header and session cookie. JSON-only create remains supported. Each file must have a detected PDF, JPEG or PNG media type and contain 1 byte to 10 MiB. PHP upload_max_filesize must accommodate 10 MiB, post_max_size and proxy limits must accommodate four uploads plus form overhead. Use max_file_uploads of at least four.

Configure ERP_DOCUMENT_ROOT to the absolute legacy file/ directory. New registrations write to vehicles/registor, vehicles/insurance, vehicles/act and vehicles/tax. File references encode the generated timestamp, document suffix and extension in Base64. Existing vdoc references still use VEHICLE_DOCUMENT_PRIVATE_PARENT and the private reader. Ensure the legacy directory denies unauthenticated direct HTTP access and the authenticated download service can read the stored files. Files created by a failed insert are discarded.
