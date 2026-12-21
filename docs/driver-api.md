# SAFE-OP Driver Information API

## Authorization

Driver Search, Detail, Export and employee document routes require server-side authorization. All nine exact roles in `kpattgroup_user.user_role` (`Account`, `Operation`, `Marketing`, `Maintenance`, `Admin`, `AdminHR`, `Managing Director`, `Safety`, `AdminIT`) receive `driver.read` and `driver.export`. Only `Admin` and `AdminHR` receive `driver.sensitive.read`. Local loopback Search/Detail/Export retains its development bypass; Local file routes retain the Microsoft profile session and identity allowlist. All file routes share `DRIVER_FILE_INTEGRATION_ENABLED`.

## Driver Search

`GET /api/driver/search?keyword={keyword}&page=1&limit=1000` returns the existing driver response and pagination envelope. Pagination, search fields, filters and sorting are unchanged. Vehicle information remains a nested `vehicles` array; each item keeps `VH_CODE`, `VH_REGIS_PLATE`, `VH_REGIS_PROVINCE` and `VH_TYPE` together so that code/plate associations are preserved.

Vehicle data is batch-loaded from `kpattgroup_admin.vehicles_data` using `DRIVER_CODE` candidates for each driver's `EMPLOYEE_CODE`. The existing code also matches the stored vehicle `DRIVER_NAME` to the employee first/last name before including a vehicle; a leading title (นาย, นาง, นางสาว, น.ส., Mr., Mrs., Ms., Miss) and extra spaces between first and last name are accepted. It does not select a single vehicle or add a vehicle-status filter. Drivers without matching vehicles retain `vehicles: []`; the Driver row is not duplicated.

Search and Detail return the existing general fields to all nine office roles. Only `Admin` and `AdminHR` receive the full authorized field set, including sensitive employee fields. Other roles omit these fields entirely: `ID`, `RFID`, `BDATE`, `IDENNO`, `IDCARD_EXP`, `ADDRESS`, `DISTRICTS`, `AMPHURES`, `PROVINCES`, `ZIPCODE`, `BANK_ACCOUNT`, `BANK_NAME`, `BANK_OWNER`, `HEALTHCHECKUP_NAME`, `CRIMINALRECORD_NAME`, `IDCARD_NAME`, and `DRIVINGLICENSE_NAME`. Detail document availability metadata is also omitted for other roles. General fields remain available to all nine, including `DRIVER_LC_NO`, `DRIVER_LC_TYPE`, `DRIVER_LC_EXP`, `DRIVER_LC_ISSUE`, `DRIVER_LC_ISSUE_LOCA`, and `HEALTHCHECKUP_DATE`. `PROFILEIMAGE_NAME` remains available for the existing general profile image flow. Field values come from `employee_mt`; dates retain the database representation. `RESIGN` is normally `null` because the existing driver scope requires `RESIGN IS NULL`.

CSV export requires `driver.export` and keeps its existing general-field allowlist and format. Sensitive employee fields and document references are not exportable for any role; unknown or restricted column requests return HTTP 400.

Synthetic excerpt:

```json
{
  "status": "success",
  "data": [
    {
      "CODE": "synthetic-driver-id",
      "EMPLOYEE_CODE": "000123",
      "REGISTOR": "2567-01-15",
      "vehicles": [
        {
          "VH_CODE": "BUS001",
          "VH_REGIS_PLATE": "30-1234",
          "VH_REGIS_PROVINCE": "Synthetic Province",
          "VH_TYPE": "BUS"
        },
        {
          "VH_CODE": "BUS002",
          "VH_REGIS_PLATE": "30-5678",
          "VH_REGIS_PROVINCE": "Synthetic Province",
          "VH_TYPE": "MINIBUS"
        }
      ]
    }
  ],
  "pagination": {"total": 1, "page": 1, "limit": 1000, "totalPages": 1}
}
```

`REGISTOR` is the employee registration/start date from `employee_mt`. The API preserves the database `DATE` string as returned (including its stored year); it does not convert between Buddhist Era and Gregorian years. The field is returned in Search and Detail, but is not included in CSV export. A missing or null source value maps to JSON `null`.

`VH_CODE` is selected directly from `vehicles_data.VH_CODE`. It remains separate from the registration plate. Existing CSV export already has separate, aligned vehicle code and plate columns and is unchanged. Vehicle code is not added to keyword search.

## Driver Detail

`GET /api/driver/get?code={CODE}` preserves its existing fields, returns the full `employee_mt` field set described above, and adds availability flags under `documents`. Availability means a non-empty document reference is stored; it does not verify that the upstream file exists.

Synthetic excerpt:

```json
{
  "status": "success",
  "data": {
    "CODE": "synthetic-driver-id",
    "EMPLOYEE_CODE": "000123",
    "REGISTOR": "2567-01-15",
    "vehicles": [
      {
        "VH_CODE": "BUS001",
        "VH_REGIS_PLATE": "30-1234",
        "VH_REGIS_PROVINCE": "Synthetic Province",
        "VH_TYPE": "BUS"
      }
    ],
    "documents": {
      "criminalRecord": {"available": true},
      "drivingLicense": {"available": false}
    }
  }
}
```

The Search and Detail response both include `REGISTOR` using the same raw date value and naming convention.

Only `Admin` and `AdminHR` receive the `documents` availability metadata and restricted employee document references. These values are database references only; the API does not return document paths, URLs, or binary content. Other roles receive neither restricted references nor availability metadata. The general profile image reference remains available. CSV excludes all document references. The existing license number, type and expiry fields remain available to every office role.

## Employee Document Retrieval

The backend endpoint is:

```http
GET /api/driver/document?employeeCode=000123&type=criminalrecord
GET /api/driver/document?employeeCode=000123&type=drivinglicense
```

`employeeCode` must identify one currently eligible driver. The backend maps `type` to a fixed database column and fixed ERP path/parameter; callers cannot submit filenames, column names or upstream URLs. A successful response is a binary attachment with a generated safe filename, validated PDF/image content type and signature, a streamed 20 MiB maximum, no redirects, TLS verification and `Cache-Control: private, no-store`. Invalid or duplicate parameters return HTTP 400; missing references/files return 404; ambiguous driver matches return 409; the shared file feature gate returns 503; authentication and authorization retain the existing file route behavior.

This route uses the shared file gate. In Production it requires `driver.sensitive.read` before resolving a document reference or calling the upstream file client. Health Check, Criminal Record, Driving License and ID Card documents are restricted to `Admin` and `AdminHR`; profile images require `driver.read`. Local keeps its separate configured identity allowlist. The caller cannot supply a filename, filesystem path or URL. The ERP document paths and query parameter names are developer-provided; they have not been called or runtime-verified. Local document retrieval has not been runtime-verified either.

The binary client uses the existing `ERP_API_BASE_URL` setting and response protections. Local testing uses a loopback HTTP fixture with synthetic file bytes; this does not verify that the developer's local ERP clone serves these document routes. Keep local configuration pointed only at the authorized local environment. No Production request was made.

## Verified local schema and relationship

Metadata was inspected on the authorized local MariaDB clone at `127.0.0.1:3307` using SELECT-only queries. `employee_mt.REGISTOR` is `DATE NOT NULL`; this local snapshot contains 542 nonzero dates with years in the Buddhist Era range and 3 with years in the Gregorian range, with no NULL or zero dates. MariaDB returns DATE values as `YYYY-MM-DD`; the API preserves the stored value without year conversion. `employee_mt.EMPLOYEE_CODE` is `VARCHAR(6) NOT NULL` with `utf8mb3_unicode_ci`; `CRIMINALRECORD_NAME` and `DRIVINGLICENSE_NAME` are nullable `VARCHAR(100)` columns. `vehicles_data.VH_CODE` is `VARCHAR(15) NOT NULL`; `DRIVER_CODE` is nullable `VARCHAR(50)`; `VH_REGIS_PLATE` is `VARCHAR(50) NOT NULL` with a unique index. `VH_CODE` is indexed with plate and province but is not unique by itself.

In this local snapshot, the existing driver filters selected 515 employees with 515 distinct `EMPLOYEE_CODE` values and no duplicate employee codes in scope. There were vehicle rows with multiple associations per driver and duplicate vehicle-code groups; consequently vehicle code cannot be treated as a unique vehicle key. The `vehicles_data` schema has no explicit active/inactive status field, so no such filter is applied. Counts are snapshot-specific and are not expected permanent totals.

## Bank projection and ERP write boundary

`driver.bank.read` is granted to `Account`, `Admin`, and `AdminHR`. Driver read/detail responses include `BANK_ACCOUNT`, `BANK_NAME`, and `BANK_OWNER` only when this permission or the existing `driver.sensitive.read` is effective. The Account grant does not include National ID, address, employee document references, or other sensitive fields. Other general readers do not receive bank fields. Driver CSV export remains on its existing non-sensitive allowlist and never includes bank fields.

Driver Edit and Registration do not have write endpoints. The verified driver master is retrieved from ERP `employee_mt` using the SELECT-only `kpattgroup_admin` account. No direct ERP employee INSERT/UPDATE/DELETE is implemented; an approved ERP write API and ownership contract are required before persistence can be added.