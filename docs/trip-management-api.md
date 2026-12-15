# Trip Management API ("จัดการเที่ยววิ่ง")

Internal API for the ERP page **OPERATION CONTROL → จัดการเที่ยววิ่ง** (`/app/operation-control/trips`). It shows, per factory and day, the rounds OP planned and whether each driver confirmed the round by scanning their own employee card in the KPN DRIVER LINE app. When a driver forgot to scan, OP can **unlock** the round so the driver can scan again. OP never confirms a round on the driver's behalf.

The data lives in KPN DRIVER. This Backend only checks the ERP session and permission, validates the request, forwards it server-to-server with a Bearer token kept in `.env`, and passes on the fields the page needs. The browser never receives the token, phone numbers, LINE ids or GPS coordinates.

## Routes and authorization

| Method | Route | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/api/trip/companies` | `trip.read` | Factory list for the picker |
| GET | `/api/trip/read?company=&date=` | `trip.read` | One factory's rounds of one day |
| POST | `/api/trip/unlock` | `trip.unlock` | Let the driver scan a missed round again |
| GET | `/api/trip/summary?company=&from=&to=` | `trip.read` | One factory's rounds over a period (at most 31 days) for "สรุปเที่ยววิ่ง" |

Authorization follows Vehicle Information exactly (`middleware/require_trip_permission.php`): Production standalone ERP session only, the role is read from the refreshed server-side principal (`StandalonePrincipalResolver`), never from the client. Outside Production the routes answer 503 `TRIP_ACCESS_UNAVAILABLE` (fail closed).

Permissions trip.read and trip.unlock are granted only to AdminIT, Operation and Managing Director. All other roles are denied; frontend consumes profile permissions.

`POST /api/trip/unlock` additionally requires a trusted Origin, `Content-Type: application/json` and the session CSRF token (`AuthRequestSecurity` + `AuthSession::verifyCsrfToken`), like the other state-changing APIs. The body is limited to 4 KB. "Who unlocked" is taken from the server session (`displayName`, else `ERP user {id}`), never from the request.

Authorization runs **before** the KPN DRIVER connection is checked or used.

## Configuration (`.env`)

| Key | Example | Notes |
| --- | --- | --- |
| `KPN_DRIVER_API_ENABLED` | `true` | Anything else = off; every route answers 503 `TRIP_SERVICE_UNAVAILABLE` |
| `KPN_DRIVER_API_BASE_URL` | `https://staging.khungpattana.com/kpndriver/api/partner/v1` | HTTPS only; no user, query or fragment |
| `KPN_DRIVER_API_TOKEN` | *(given privately by the KPN DRIVER team)* | 32–512 printable characters. Never commit it or put it in the frontend |
| `KPN_DRIVER_API_TIMEOUT` | `15` | Seconds, 1–99, default 15 |

The client (`objects/KpnDriverClient.php`) uses cURL over HTTPS with peer verification, no redirects, a 5 s connect timeout and a 2 MB answer cap. 401/403/429/5xx, redirects, transport failures and non-JSON answers become 503 `TRIP_SERVICE_UNAVAILABLE`; the token and the answer body are never logged.

## GET /api/trip/companies

```json
{ "status": "success", "message": "Factories retrieved successfully.", "data": { "companies": ["OTHER", "SOLSTICE"] } }
```

## GET /api/trip/read

| Parameter | Accepted values |
| --- | --- |
| `company` | Factory name from `/api/trip/companies` (`A–Z a–z 0–9 space . _ & ( ) -`, up to 100) |
| `date` | `YYYY-MM-DD` (Christian year) |

Successful response (synthetic values):

```json
{
  "status": "success",
  "message": "Trips retrieved successfully.",
  "data": {
    "company": "SOLSTICE",
    "date": "2026-12-10",
    "today": "2026-12-11",
    "trips": [
      {
        "date": "2026-12-10",
        "busNo": "S05",
        "roundTime": "17:00",
        "direction": "out",
        "route": "Route 1",
        "passengerCount": 12,
        "out": "17:00",
        "arrive": "18:10",
        "from": "Factory",
        "to": "Stop 9",
        "removedFromPlan": false,
        "driver": { "name": "Driver A", "employeeCode": "SUB001" },
        "status": "missed",
        "scanUntil": "2026-12-10T12:10:00Z",
        "confirmedAt": null,
        "confirmedAtThai": null,
        "confirmedBy": null,
        "unlock": null,
        "canUnlock": true
      }
    ]
  }
}
```

| Field | Meaning |
| --- | --- |
| `driver` | The driver who held the vehicle at the round's time (their latest card scan before it); `null` = nobody had bound the vehicle then |
| `status` | `confirmed` · `missed` (scan window closed, no scan) · `pending` (window not closed yet) · `unlocked` (OP unlocked it; waiting for the driver) |
| `scanUntil` | End of the normal scan window (UTC): 1 h 30 after the last stop's planned time (it opens 30 min before the departure) |
| `confirmedAt` / `confirmedAtThai` | Scan time (UTC / `HH:MM` Bangkok) |
| `confirmedBy` | Who scanned (name + employee code at that time) |
| `unlock` | `{at, by, until, reason, active}` of the latest unlock, else `null` |
| `canUnlock` | `missed`, still in the plan, today or before (any day back, with or without a driver; 2026-12-14). A hint for the button only; KPN DRIVER decides |

## GET /api/trip/summary

For the page **OPERATION CONTROL → สรุปเที่ยววิ่ง** (`/app/operation-control/summary`): the drill-down tables of the paper trip sheets (factory: route × vehicle → one vehicle: route × day → one route: round × day). One call per period; the page does the counting.

| Parameter | Accepted values |
| --- | --- |
| `company` | As `/api/trip/read` |
| `from`, `to` | `YYYY-MM-DD`, `from` ≤ `to`, at most **31 days** (a calendar month or a 21–20 billing cycle; KPN DRIVER answers at most 31 days per call) |

Successful response (synthetic values):

```json
{
  "status": "success",
  "message": "Trip summary retrieved successfully.",
  "data": {
    "company": "SOLSTICE",
    "from": "2026-12-01",
    "to": "2026-12-31",
    "today": "2026-12-15",
    "vehicles": [
      { "busNo": "S01", "plate": "30-3201", "plateProvince": "ชบ", "driver": { "name": "Driver A", "employeeCode": "KPN001" } },
      { "busNo": "S02", "plate": null, "plateProvince": null, "driver": null }
    ],
    "trips": [
      {
        "date": "2026-12-04",
        "busNo": "S01",
        "roundTime": "07:10",
        "direction": "in",
        "route": "Route 1",
        "status": "confirmed",
        "driver": { "name": "Driver A", "employeeCode": "KPN001" },
        "confirmedBy": { "name": "Driver A", "employeeCode": "KPN001" },
        "confirmedAtThai": "07:20",
        "opConfirm": null,
        "cut": null
      }
    ]
  }
}
```

| Field | Meaning |
| --- | --- |
| `vehicles` | Every vehicle of the factory (Bus Master), bus numbers in natural order, with its plate (`plate` + `plateProvince`, Bus Master's; `null` = none) and the driver bound **now**; a vehicle with no round still gets a column. `null` when the list could not be read (the rounds still come) |
| `trips` | Every round of the period. A round taken out of the plan is left out unless it was confirmed before that |
| `status` | `confirmed` (scanned by the driver, or confirmed by OP for the driver) · `missed` · `pending` · `unlocked` · `cut` (OP cut it; never counts) |
| `driver` | Who drove it: the holder at the round's time, else the ERP's regular driver of the vehicle; `null` = neither |
| `confirmedBy` / `confirmedAtThai` | Who scanned and when (`HH:MM` Bangkok); `null` when OP confirmed it |
| `opConfirm` / `cut` | `{by, reason}` when OP confirmed it for the driver / cut it, else `null` |

**Counting rule (decided 2026-12-15):** a round counts as run when `status` is `confirmed`, OP confirmations included. The driver of a counted round is `confirmedBy`, else `driver`. This is the same rule as the drivers' billing count in the KPN DRIVER app, so the numbers match what drivers see.

No phone, LINE id, GPS point, passenger count or unlock detail is passed on. Errors as `/api/trip/read`.
## POST /api/trip/unlock

Request:

```json
{ "company": "SOLSTICE", "date": "2026-12-10", "busNo": "S05", "roundTime": "17:00", "direction": "out", "reason": "ลืมสแกน โทรมาแจ้ง" }
```

`reason` is optional (up to 255 characters; control characters are removed). `busNo` is `A–Z a–z 0–9 -` up to 20, `roundTime` is `H:MM`/`HH:MM`, `direction` is `in` or `out`.

What KPN DRIVER does: the round stays unconfirmed, but its driver sees it (the person who held the vehicle at the round's time, on whichever LINE account carries their employee code; nobody held it = whoever is bound to the vehicle now) at the top of their trip sheet for **24 hours** with "🔓 OP ปลดล็อกให้สแกน" and can confirm it by scanning their own card. Unlocking an already-unlocked round within its 24 hours answers `duplicate: true` and changes nothing. After 24 hours without a scan the round is `missed` again and can be unlocked again. There is no "cancel unlock" yet.

Success (200):

```json
{ "status": "success", "message": "Trip unlocked.", "data": { "duplicate": false, "until": "2026-12-12T02:00:00Z", "driver": { "name": "Driver A", "employeeCode": "SUB001" } } }
```

Errors (`data.code`):

| HTTP | Code | When |
| --- | --- | --- |
| 400 | `INVALID_REQUEST` | Body or parameters invalid |
| 401 | `AUTHENTICATION_REQUIRED` | No valid ERP session |
| 403 | `PERMISSION_DENIED` | Role lacks `trip.unlock` (or `trip.read` for GET) |
| 403 | — | Untrusted origin or invalid CSRF token |
| 404 | `TRIP_NOT_FOUND` | No such round in the plan (or a future date) |
| 409 | `TRIP_ALREADY_CONFIRMED` | The driver already confirmed it |
| 409 | `TRIP_STILL_OPEN` | Still inside the normal scan window; the driver can scan now |
| 409 | `TRIP_REMOVED_FROM_PLAN` | The round left the plan |
| 415 | — | Not `application/json` |
| 503 | `TRIP_ACCESS_UNAVAILABLE` | Not Production / auth dependencies unavailable |
| 503 | `TRIP_SERVICE_UNAVAILABLE` | KPN DRIVER off, misconfigured or not answering |

## Files

New: `config/kpn_driver.php`, `objects/KpnDriverClient.php`, `objects/TripManagement.php`, `middleware/require_trip_permission.php`, `trip/companies.php`, `trip/read.php`, `trip/unlock.php`, `docs/trip-management-api.md`, `tests/KpnDriverClientTest.php`, `tests/TripManagementTest.php`, `tests/TripAuthorizationContractTest.php`.

Summary (2026-12-15): new `objects/TripSummary.php`, `trip/summary.php`, `tests/TripSummaryTest.php`; changed `config/api_routes.php` (`/api/trip/summary`) and `tests/TripAuthorizationContractTest.php`. The deploy file list and a new release manifest must add the new files, as below.

Changed: `config/api_routes.php` (3 routes), `objects/Permission.php` (`TRIP_READ`, `TRIP_UNLOCK`), `config/authorization.php` (Operation), `tests/RoleAuthorizationPolicyTest.php`, `.env.example`.

**Deployment (not changed here, to be done by the repository owner):** `scripts/deploy.security.psm1` must allow the new files above (its file list) and the new parent directory `trip` (`AllowedParentDirectories`, and the rule that lets the deploy create a new remote directory, currently written for `vehicle`), and a new release manifest must list them.

## KPN DRIVER side

The partner endpoints used are `GET /companies`, `GET /trips?company=&from=&to=` and `POST /trips/unlock`, plus `GET /drivers?company=` for the summary (KPN DRIVER `docs/partner-api.md` 3.3, 3.5, 3.8, 3.9), all with `Authorization: Bearer <token>`, 120 requests/minute.

## Runtime and verification
Requires curl, JSON, mbstring, OpenSSL and a trusted CA store on PHP 7.4/8.4. The configured URL is Production despite its staging hostname. Defaults are disabled with an empty token; no live calls are authorized. Only the approved HTTPS host/path and port 443 are accepted. Deployment tooling, new release manifest and full regression are pending. Existing driver/vehicle policy conflicts and seven prior failures remain unresolved.
