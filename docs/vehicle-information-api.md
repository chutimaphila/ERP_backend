# Vehicle Information Search API

Internal, read-only Vehicle Information API for the ERP web application. This API is separate from the external Driver Support service. It does not provide detail, export, or document download routes.

## Routes and authorization

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/api/vehicle/read` | Search and filter vehicles |
| GET | `/api/vehicle/search` | Alias of `/api/vehicle/read`; same handler |
| GET | `/api/vehicle/filters` | Dynamic customer and GPS options plus fixed approved status categories |

All routes require the existing standalone ERP server session and a current identity resolved through `StandalonePrincipalResolver`. The role is read from the refreshed server-side ERP principal and checked against `vehicle.read`. The exact allowlist is Account, Operation, Marketing, Maintenance, Admin, AdminHR, Managing Director, Safety, and AdminIT. Client role/permission values are ignored. Local development does not bypass this authorization; with the current standalone auth configuration disabled by default, the routes fail closed.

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

Existing response conventions are used: 400 invalid parameters, 401 unauthenticated, 403 missing `vehicle.read`, 405 unsupported method, 503 auth/configuration unavailable, and generic 500 for repository failures. Internal SQL details are not returned. Only explicit vehicle columns are selected. Database access is SELECT-only; no schema, record, or index changes are part of this API. The legacy vehicle download paths remain unverified and are not called or exposed here. Actual Production DB grants and PHP-FPM configuration require separate verification.

The implementation uses PHP 7.4-compatible syntax and existing PDO connections. Run the normal test suite with each `tests/*Test.php` in a separate PHP process. The opt-in `tests/VehicleInformationLocalIntegration.php` performs guarded SELECT-only checks and must only run after verifying the configured loopback host, port 3307, and connected database names.
