# Trip Management API ("จัดการเที่ยววิ่ง")

Internal API for the ERP page **OPERATION CONTROL → จัดการเที่ยววิ่ง** (`/app/operation-control/trips`). It shows, per factory and day, the rounds OP planned and whether each driver confirmed the round by scanning their own employee card in the KPN DRIVER LINE app. When a driver forgot to scan, OP can **unlock** the round so the driver can scan again. Since 2026-12-14 OP can also **confirm a round for the driver** (e.g. the driver's phone broke) and **cut a round** (it ran, but is not counted).

The data lives in KPN DRIVER. This Backend only checks the ERP session and permission, validates the request, forwards it server-to-server with a Bearer token kept in `.env`, and passes on the fields the page needs. The browser never receives the token, phone numbers, LINE ids or GPS coordinates.

## Routes and authorization

| Method | Route | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/api/trip/companies` | `trip.read` | Factory list for the picker |
| GET | `/api/trip/read?company=&date=` | `trip.read` | One factory's rounds of one day |
| POST | `/api/trip/unlock` | `trip.unlock` | Let the driver scan a missed round again |
| POST | `/api/trip/confirm` | `trip.confirm` | OP confirms a round for the driver (2026-12-14) |
| POST | `/api/trip/cut` | `trip.cut` | OP cuts a round: not counted, can't be undone (2026-12-14) |
| GET | `/api/trip/summary?company=&from=&to=` | `trip.read` | One factory's rounds over a period (at most 31 days) for "สรุปเที่ยววิ่ง" |
| GET | `/api/trip/extra-vehicles?company=&date=` | `trip.read` | The day's extra vehicles (รถเสริม) for "ลิงก์รถเสริม" (2026-12-22) |
| GET | `/api/trip/billing?company=&start=` | `trip.read` | One billing cycle of a factory, person by person, for "ยืนยันรอบบิล" on "สรุปเที่ยววิ่ง" (2026-12-24) |
| POST | `/api/trip/confirm-many` | `trip.confirm` | OP confirms up to 100 rounds for their drivers with one reason (2026-12-24) |
| POST | `/api/trip/extra-link`, `/extra-link/show`, `/extra-link/revoke` | `trip.confirm` | Make / show again / cancel an extra vehicle's link + code (2026-12-22) |
| POST | `/api/trip/extra-slip`, `/extra-slip/show` | `trip.confirm` | Make or change / open the payment slip of an extra vehicle's day (2026-12-28) |
| POST | `/api/trip/extra-slip/file`, `/file/show`, `/file/delete` | `trip.confirm` | Attach (multipart) / open / remove a picture or PDF of the slip (2026-12-30) |
| GET | `/api/trip/extra-drivers?q=` | `trip.confirm` | The outside drivers remembered from the slips (2026-12-30) |
| POST | `/api/trip/extra-drivers/show`, `/match`, `/bank-book`, `/delete` | `trip.confirm` | One saved driver / the one of a vehicle's link / their bank book page / remove one (2026-12-30) |
| POST | `/api/trip/driver-readiness-pass` | `driver_readiness.read` | The address of KPN DRIVER's readiness board with a 12-hour pass, for "เช็คความพร้อมคนขับ" (2026-12-30) |

Authorization follows Vehicle Information exactly (`middleware/require_trip_permission.php`): Production standalone ERP session only, the role is read from the refreshed server-side principal (`StandalonePrincipalResolver`), never from the client. Outside Production the routes answer 503 `TRIP_ACCESS_UNAVAILABLE` (fail closed).

Permissions trip.read, trip.unlock, trip.confirm and trip.cut are granted only to AdminIT, Operation and Managing Director. All other roles are denied; frontend consumes profile permissions.

Factory scope (`OpAccessScope`; Bus Master names that differ from the ERP short name are paired in `OpAccessScope::BUS_MASTER_NAMES`, confirmed by the user 2027-01-01): an **Operation** user reaches only the factories assigned to them (`user_customer_access`); other roles reach every factory. It is checked in every trip route: `companies` (the list), `read`, `summary`, `unlock`, `confirm` and `cut` (the last three since 2026-12-16; before, a direct call could reach another factory). Another factory = 403 `PERMISSION_DENIED`. Since 2027-01-01 `summary`, `billing`, `confirm`, `confirm-many` and `cut` use `companiesWithHead()`: the head of Operation (`ArrangeStatus::isOperationHead`) has every factory there, as in the comparison. `companies`, `read`, `unlock` and the extra vehicle routes still need an assigned factory.

`POST /api/trip/unlock`, `/api/trip/confirm` and `/api/trip/cut` additionally require a trusted Origin, `Content-Type: application/json` and the session CSRF token (`AuthRequestSecurity` + `AuthSession::verifyCsrfToken`), like the other state-changing APIs. The body is limited to 4 KB. "Who unlocked / confirmed / cut" is taken from the server session (`displayName`, else `ERP user {id}`), never from the request.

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
| `by` | Optional (2026-12-18): `shift` = the **shift day** (วันกะ): an out round before 12:00 belongs to the day before (the night shift that came in at 20:00 goes home at 05:00 / 08:00 the next morning and is billed on the day it started), so a day holds its own rounds plus the next morning's early out rounds; `date` = the calendar day of the round. Not sent = `date`, as before. Anything else = 400 |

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
        "opConfirm": null,
        "cut": null,
        "canUnlock": true,
        "canConfirm": true,
        "canCut": true
      }
    ]
  }
}
```

| Field | Meaning |
| --- | --- |
| `driver` | The driver who held the vehicle at the round's time (their latest card scan before it); `null` = nobody had bound the vehicle then |
| `status` | `confirmed` · `missed` (scan window closed, no scan) · `pending` (window not closed yet) · `unlocked` (OP unlocked it; waiting for the driver) · `cut` (OP cut it; not counted, 2026-12-14) |
| `scanUntil` | End of the normal scan window (UTC): 2 h after the last stop's planned time (it opens at the planned departure; both since 2026-12-24) |
| `confirmedAt` / `confirmedAtThai` | Scan time (UTC / `HH:MM` Bangkok) |
| `confirmedBy` | Who scanned (name + employee code at that time) |
| `location` | Where the round was scanned, else `null` (2026-12-16, for the map in the round's panel): `{status, distanceM, nearMeters, phone: {lat, lng, accuracyM} \| null, vehicle: {lat, lng, at} \| null}`. `phone` = the driver's phone at the scan, `vehicle` = the vehicle's GPS (XSENSE) at that moment. Only these two points; never a track. `status` = `at_vehicle` · `away` · `no_phone_location` · `no_vehicle_gps` |
| `unlock` | `{at, by, until, reason, active}` of the latest unlock, else `null` |
| `canUnlock` | `missed`, still in the plan, today or before (any day back, with or without a driver; 2026-12-14). A hint for the button only; KPN DRIVER decides |
| `opConfirm` | `{at, by, reason}` when OP confirmed it for the driver, else `null` (2026-12-14) |
| `cut` | `{at, by, reason}` when OP cut it, else `null` (2026-12-14) |
| `flags` | Scan warnings on a round the driver confirmed with their own card (2026-12-15; warn only, the trip still counts): `away` (more than 300 m from the vehicle), `no_phone_location`, `shared_code` (the employee code was used on another LINE account within 7 days). Unknown values are dropped; none = `[]` |
| `canConfirm` | `missed` / `pending` / `unlocked`, still in the plan, today or before. A hint only: KPN DRIVER also refuses a day outside the factory's current billing cycle or a round whose scan window hasn't opened |
| `canCut` | Any status but `cut`, still in the plan, today or before. A hint only (billing cycle as above) |

## GET /api/trip/summary

For the page **OPERATION CONTROL → สรุปเที่ยววิ่ง** (`/app/operation-control/summary`): the drill-down tables of the paper trip sheets (factory: route × vehicle → one vehicle: route × day → one route: round × day). One call per period; the page does the counting.

| Parameter | Accepted values |
| --- | --- |
| `company` | As `/api/trip/read` |
| `from`, `to` | `YYYY-MM-DD`, `from` ≤ `to`, at most **31 days** (a calendar month or a 21–20 billing cycle; KPN DRIVER answers at most 31 days per call) |
| `by` | As `/api/trip/read`: `shift` = shift days `from`..`to`, `date` = calendar days |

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
| `date` / `shiftDate` | The round's calendar day / the shift day KPN DRIVER puts it on (2026-12-18; the same for every round except an out round before 12:00, whose `shiftDate` is the day before). `shiftDate` is `null` from an older KPN DRIVER. `/api/trip/read` rows carry both too, and both answers echo `by` |
| `confirmedBy` / `confirmedAtThai` | Who scanned and when (`HH:MM` Bangkok); `null` when OP confirmed it |
| `opConfirm` / `cut` | `{by, reason}` when OP confirmed it for the driver / cut it, else `null` |

**Counting rule (decided 2026-12-15):** a round counts as run when `status` is `confirmed`, OP confirmations included. The driver of a counted round is `confirmedBy`, else `driver`. This is the same rule as the drivers' billing count in the KPN DRIVER app, so the numbers match what drivers see.

No phone, LINE id, GPS point, passenger count or unlock detail is passed on. Errors as `/api/trip/read`.
## POST /api/trip/unlock

Request:

```json
{ "company": "SOLSTICE", "date": "2026-12-10", "busNo": "S05", "roundTime": "17:00", "direction": "out", "reason": "ลืมสแกน โทรมาแจ้ง" }
```

`reason` is optional (up to 255 characters; control characters are removed). `busNo` is sent back exactly as the row has it: 1–20 printable characters, no space at either end (since 2026-12-25; OP may type a plate such as `ฮธ5759` in the queue system, before that only `A–Z a–z 0–9 -` passed), `roundTime` is `H:MM`/`HH:MM`, `direction` is `in` or `out`.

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

## POST /api/trip/confirm (2026-12-14)

OP confirms a round for the driver, e.g. when the driver's phone broke. Request: the same fields as unlock, but `reason` is **required** (1–255 characters after trimming):

```json
{ "company": "SOLSTICE", "date": "2026-12-10", "busNo": "S05", "roundTime": "17:00", "direction": "out", "reason": "มือถือคนขับพัง" }
```

What KPN DRIVER does: the round becomes `confirmed` with `opConfirm`, counted for the person who held the vehicle at the round's time (`driver`); nobody held it = counted for the vehicle only (`driver: null`). The driver sees "✓ OP ยืนยันแทน" on their trip sheet. Only for a day in the factory's **current billing cycle** (any day back within it) and once the round's scan window has opened.

Success (200):

```json
{ "status": "success", "message": "Trip confirmed.", "data": { "opConfirm": { "at": "2026-12-10T11:00:00Z", "by": "OP Somchai", "reason": "มือถือคนขับพัง" }, "driver": { "name": "Driver A", "employeeCode": "SUB001" } } }
```

## POST /api/trip/cut (2026-12-14)

The vehicle ran, but OP does not count the round. Same body as confirm, `reason` required. **It can't be undone** (the page asks again before sending). A cut round is not counted in the driver's billing, can't be scanned, unlocked or confirmed; the driver sees "✂️ OP ตัดเที่ยวนี้ ไม่นับเที่ยว" with the reason (not OP's name). Only for a day in the current billing cycle.

Success (200):

```json
{ "status": "success", "message": "Trip cut.", "data": { "cut": { "at": "2026-12-10T11:00:00Z", "by": "OP Somchai", "reason": "วิ่งซ้ำกับคันอื่น" } } }
```

Errors of confirm / cut (`data.code`), besides 400 / 401 / 403 / 415 / 503 as for unlock:

| HTTP | Code | When |
| --- | --- | --- |
| 404 | `TRIP_NOT_FOUND` | No such round in the plan (or a future date) |
| 409 | `TRIP_ALREADY_CONFIRMED` | Confirm only: already confirmed (by the driver or OP) |
| 409 | `TRIP_NOT_YET` | Confirm only: the round's scan window hasn't opened (it opens at the planned departure) |
| 409 | `TRIP_CUT` | The round was cut (also answered by unlock) |
| 409 | `TRIP_REMOVED_FROM_PLAN` | The round left the plan |
| 409 | `TRIP_OUTSIDE_BILLING_CYCLE` | The day is in a billing cycle that has ended |

## Extra vehicles: "ลิงก์รถเสริม" (2026-12-22)

An extra vehicle (รถเสริม) is driven by an outside driver with no employee code and no LINE. KPN DRIVER marks it: a bus number or plate in the queue system's plan that matches no vehicle with one of our drivers in Bus Master + the ERP, or a Bus Master vehicle whose plate field says "รถเสริม" (AFT12, FC02, S12). Each extra vehicle of a factory has a number, `extraNo` = 1, 2, 3, … (2026-12-25, in the order they first came into its plan): the same one on every page and every day, shown as "รถเสริม 2" with the bus number or plate OP typed beneath it. KPN DRIVER works the numbers out when asked: once a vehicle gets a driver in the ERP it is not extra any more, and the ones after it move up. `extraNo` is null for other vehicles, for a round taken out of the plan, and from a KPN DRIVER older than 2026-12-25 (the pages then read "รถเสริม"). OP makes a **link + 3-digit code** (6 digits before 2026-12-29) for one vehicle's day on the page **OPERATION CONTROL → ลิงก์รถเสริม** (`/app/operation-control/extra-links`) and sends both to the driver. The driver opens the link on any phone, types the code (5 wrong codes lock the link) and presses "ยืนยันวิ่งแล้ว" on each round, from the planned departure until the link ends (the end of the next day, Bangkok time). A new link for the same vehicle-day cancels the old one. A round confirmed from a link counts as run for the factory, never for an employee.

On จัดการเที่ยววิ่ง and สรุปเที่ยววิ่ง each extra vehicle has its own column after the last bus: "รถเสริม 1", "รถเสริม 2", … with the driver's name OP typed.

| Method | Route | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/api/trip/extra-vehicles?company=&date=` | `trip.read` | The day's extra vehicles with their rounds and link (never the code) |
| POST | `/api/trip/extra-link` `{ company, date, busNo, driverName?, plate? }` | `trip.confirm` | Make the link + code |
| POST | `/api/trip/extra-link/show` `{ id }` | `trip.confirm` | The link + code again (to resend) |
| POST | `/api/trip/extra-link/revoke` `{ id }` | `trip.confirm` | The link and code stop working |

The three POST routes need Origin + JSON + CSRF like unlock. The code lets anyone holding the link confirm the vehicle's rounds, so it is only given through POST to a user who may confirm rounds, and `show` / `revoke` first read the link and check its factory against the user's scope (another factory = 403 `PERMISSION_DENIED`, nothing passed on or cancelled). "Who made the link" comes from the server session.

`GET /api/trip/extra-vehicles` → `data`:
```json
{ "company": "AFT", "date": "2026-12-22", "today": "2026-12-22", "vehicles": [{
  "busNo": "AFT12", "extraNo": 1, "passengerCount": 14, "confirmed": 1, "total": 2,
  "rounds": [{ "roundTime": "08:00", "direction": "in", "route": "…", "from": "…", "to": "…", "passengerCount": 9,
               "status": "confirmed", "confirmedAt": "2026-12-22T01:05:00Z" }],
  "link": { "id": 7, "company": "AFT", "date": "2026-12-22", "busNo": "AFT12", "driverName": "สมชาย ใจดี", "plate": "1กข 1234",
            "state": "active", "validUntil": "2026-12-23T16:59:59Z", "lastLoginAt": null, "createdBy": "OP A", "createdAt": "…" } }] }
```
Round `status`: `upcoming` · `open` · `confirmed` · `missed` · `cut`. Link `state`: `active` · `locked` (5 wrong codes) · `revoked` · `expired`. A coming day uses the queue system's plan ahead, so a link can be made the day before.

`POST /api/trip/extra-link` and `/show` → 200 `data = { link, code, url }` (`code` = 3 digits, 6 for links made before 2026-12-29, `url` = `https://…/kpndriver/x/…`). `/revoke` → 200 `{ revoked: true, id }`.

| HTTP | Code | When |
| --- | --- | --- |
| 404 | `EXTRA_NOT_FOUND` | Create: the vehicle has no round that day · show / revoke: no such link |
| 422 | `EXTRA_TOO_OLD` | Create: a day before yesterday |
| 409 | `EXTRA_LINK_REVOKED` | Show / revoke: the link was cancelled (or replaced by a newer one) |

Files: new `objects/TripExtraLinks.php`, `trip/extra_vehicles.php`, `trip/extra_link_create.php`, `trip/extra_link_show.php`, `trip/extra_link_revoke.php`, `tests/TripExtraLinksTest.php`; changed `config/api_routes.php` (4 routes), `objects/TripManagement.php` / `objects/TripSummary.php` (`extraVehicle`, `extraLink` on rows; `extraVehicle` on the summary's vehicles), `tests/TripAuthorizationContractTest.php`, `tests/TripSummaryTest.php`. The deploy file list and a new release manifest must add the new files.

KPN DRIVER side (`docs/partner-api.md` 3.12): `GET /extra-vehicles?company=&date=`, `POST /extra-vehicles/link`, `GET /extra-vehicles/link?id=`, `POST /extra-vehicles/revoke { id }`; `/trips` rows carry `extraVehicle` + `extraNo` + `extraLink`, `/drivers` rows carry `extraVehicle`.

## Payment slip of an extra vehicle: "ใบส่งบัญชี" (2026-12-28)

On ลิงก์รถเสริม, OP types where to pay an extra vehicle's outside driver and prints **ใบสรุปเที่ยวรถเสริม** to hand to accounting themselves. Nothing is sent to accounting and there is no accounting page. One slip per vehicle per day; saving again replaces it. Only confirmed rounds count, and a vehicle with none has no slip. There is no amount of money on it.

KPN DRIVER keeps the slip (the account number is encrypted there). The day's list only says that a slip was made: `vehicles[].slip` = `{ tripCount, by, at }` or `null`. The account comes only from the two POST routes, which need `trip.confirm`, Origin + JSON + CSRF and the user's factory scope.

- `POST /api/trip/extra-slip` `{ company, date, busNo, bank, accountNumber, accountName, phone? }`: `accountNumber` 10–15 digits (spaces and dashes are dropped), `phone` optional. "Who made it" comes from the server session.
- `POST /api/trip/extra-slip/show` `{ company, date, busNo }`

Both answer 200 `{ slip: { company, date, busNo, bank, accountNumber, accountName, phone, tripCount, by, at } }`. `tripCount` = the confirmed rounds when it was saved.

| HTTP | Code | When |
| --- | --- | --- |
| 404 | `EXTRA_SLIP_NOT_FOUND` | Show: no slip yet · save: not an extra vehicle of that day |
| 409 | `EXTRA_SLIP_NO_TRIPS` | Save: no confirmed round |

New files: `objects/TripExtraSlips.php`, `trip/extra_slip_common.php`, `trip/extra_slip_save.php`, `trip/extra_slip_show.php`, `tests/TripExtraSlipsTest.php`; changed `config/api_routes.php` (2 routes), `objects/TripExtraLinks.php`, `tests/TripAuthorizationContractTest.php`. The deploy file list and a new release manifest must add the new files. No new `.env` value or table in the ERP. KPN DRIVER side: `GET` / `POST /extra-vehicles/slip`.

## Payment slip: branch code, attachments, saved drivers (2026-12-30)

The user, 2026-12-30: the slip gets the bank's branch code and attachments (both optional), and the outside drivers are remembered so OP doesn't type them again. KPN DRIVER keeps everything (account numbers encrypted, files on its own disk); no table or `.env` value here.

- `POST /api/trip/extra-slip` also takes `branchCode` (digits, optional), `driverId` (the saved driver OP picked) and `useBankBook` (attach that driver's bank book page). It answers `{ slip, driver }`: the slip now carries `branchCode` and `files: [{ id, name, mime, size, by, at }]`; `driver` is the saved driver the slip updated or made. There is no separate edit page: a changed account is corrected on the slip, and making the slip updates the driver. Slips made before keep their account.
- `POST /api/trip/extra-slip/file` multipart `company, date, busNo, bankBookFor?, file`: a picture (jpeg · png · webp) or PDF, at most 5 MB, at most 5 per slip; the type is read from the bytes. The slip must be made first. `bankBookFor` = a saved driver's id: the file also becomes that driver's bank book page. Origin + CSRF (no JSON body) and the factory scope.
- `POST /api/trip/extra-slip/file/show` `{ company, date, busNo, id }` → `{ file: { name, mime, url } }`: a link valid 5 minutes that the browser opens straight from KPN DRIVER (the KPN DRIVER client here takes answers of at most 2 MB). Only links to KPN DRIVER's own address are passed on.
- `POST /api/trip/extra-slip/file/delete` `{ company, date, busNo, id }`
- `GET /api/trip/extra-drivers?q=` → `{ drivers: [{ id, name, plate, phone, bank, branchCode, accountName, accountLast4, hasBankBook, lastCompany, lastDate }] }`: newest slip first, at most 50, `q` matches the name, plate or phone. Every factory sees the list. Never the whole account number.
- `POST /api/trip/extra-drivers/show` `{ id }` → `{ driver }` with `accountNumber` (to fill the slip) · `/match` `{ company, date, busNo }` → the saved driver whose name or plate is on that vehicle's link, or `null` · `/bank-book` `{ id }` → `{ file: { name, mime, url } }` · `/delete` `{ id }` → `{ deleted: true }` (the slips stay).

| HTTP | Code | When |
| --- | --- | --- |
| 404 | `EXTRA_FILE_NOT_FOUND` | No slip yet, no such file / driver |
| 409 | `EXTRA_FILE_TOO_MANY` | The slip has 5 files |
| 422 | `EXTRA_FILE_INVALID` | Not a picture or PDF |
| 422 | `EXTRA_FILE_TOO_BIG` | Over 5 MB (or over the server's upload limit) |

PHP's `upload_max_filesize` / `post_max_size` must allow 5 MB here, and KPN DRIVER receives the file as base64 (about 7 MB).

## Driver readiness: "เช็คความพร้อมคนขับ" (2026-12-30)

KPN DRIVER's OP readiness board (`/kpndriver/opcheck`: who pressed "พร้อมขับ", breath tests, inspections) shown inside the ERP. Operation sees only the factories assigned to the user; AdminIT sees every factory (user decisions 2026-12-30).

- `POST /api/trip/driver-readiness-pass` `{}` (Origin + CSRF; permission `driver_readiness.read` = Operation, AdminIT) → `{ url, expiresAt, factories, unknown }`. The page puts `url` in an iframe. The pass inside it lasts 12 hours, needs no second login and offers only those factories.
- The factories are `OpAccessScope::allowedCompanies()` sent by their Bus Master name (`busMasterNames()`) (AdminIT: the names of KPN DRIVER's `GET /companies`); KPN DRIVER drops names Bus Master doesn't know and lists them in `unknown`.
- 403 `NO_FACTORY_ASSIGNED` (no factory assigned) · 404 `NO_FACTORY_ON_BOARD` (none of them is on the board) · 503 `TRIP_SERVICE_UNAVAILABLE`.

New files: `objects/TripExtraDrivers.php`, `objects/DriverReadinessPass.php`, `trip/extra_slip_file_upload.php`, `trip/extra_slip_file_show.php`, `trip/extra_slip_file_delete.php`, `trip/extra_drivers.php`, `trip/extra_driver_show.php`, `trip/extra_driver_match.php`, `trip/extra_driver_bank_book.php`, `trip/extra_driver_delete.php`, `trip/driver_readiness_pass.php`, `tests/TripExtraDriversTest.php`; changed `config/api_routes.php` (10 routes), `config/authorization.php`, `objects/Permission.php`, `objects/TripExtraSlips.php`, `trip/extra_slip_common.php`, the role and trip authorization tests. KPN DRIVER side: partner API 3.12 and 3.15.

## Billing cycle confirmation (2026-12-24)

From the last day of a billing cycle to 3 days after it, each driver confirms their number of trips in the KPN DRIVER app. The tab **ยืนยันรอบบิล** on **สรุปเที่ยววิ่ง** shows OP who confirmed and what is missing, and lets OP confirm the forgotten rounds, many at a time, or cut one (`POST /api/trip/cut`, unchanged). KPN DRIVER keeps the data and does the counting; nothing is stored in the ERP. The factory scope applies to both routes.

`GET /api/trip/billing?company=UNIVANCE&start=2026-11-26` (`start` = the first day of one of `cycles`; left out = the finished cycle still open for confirming, else the running one):

```json
{ "company": "UNIVANCE", "today": "2026-12-26", "source": "factory", "available": true,
  "cycles": [{ "start": "2026-11-26", "end": "2026-12-25", "until": "2026-12-28", "state": "open", "editable": true }],
  "cycle": { "start": "2026-11-26", "end": "2026-12-25", "until": "2026-12-28", "state": "open", "editable": true },
  "drivers": [{ "name": "Driver A", "employeeCode": "SUB003", "busNos": ["UV03"], "received": 52, "counted": 46, "unconfirmed": 6,
    "state": "waiting", "confirmed": null, "appCount": null, "confirmsAt": null,
    "trips": [{ "date": "2026-12-01", "shiftDate": "2026-12-01", "busNo": "UV03", "roundTime": "08:00", "direction": "in", "route": "ระยอง", "status": "missed", "by": null }] }],
  "extra": { "received": 4, "counted": 3 } }
```

| Field | Meaning |
| --- | --- |
| `source` / `available` | `calendar` = the factory has no cut-off days in the queue system (calendar months). `available: false` = they can't be read right now, so the months shown may be wrong |
| cycle `state` | `running` · `open` (drivers may confirm) · `closed`; `editable` = OP may still confirm / cut (until `until`) |
| driver `state` | `confirmed` · `changed` (the number is no longer the one confirmed: `confirmed.count` → `appCount`) · `waiting` · `running` · `missed` (the 3 days are over) · `not_in_app` · `other_factory` (confirms at `confirmsAt`) · `no_driver` · `none` (before the feature existed) |
| `received` / `counted` / `unconfirmed` | This factory's rounds by shift day, without cut ones. A round counts for whoever confirmed it, so `unconfirmed` is not always `received − counted` |
| `appCount` | The driver's number now, every factory included |
| `extra` | Extra vehicles (รถเสริม): totals only |

`POST /api/trip/confirm-many` `{ company, reason, rounds: [{ date, busNo, roundTime, direction }] }`: 1–100 rounds of one factory, `reason` required, body limited to 32 KB, same Origin / JSON / CSRF checks as confirm. Each round is confirmed on its own: 200 `{ "confirmed": 5, "failed": [{ "date", "busNo", "roundTime", "direction", "code": "TRIP_ALREADY_CONFIRMED" }] }` (codes as for confirm).

| HTTP | Code | When |
| --- | --- | --- |
| 404 | `TRIP_BILLING_CYCLE_NOT_FOUND` | No cycle starts on `start` |
| 503 | `TRIP_BILLING_UNAVAILABLE` | KPN DRIVER can't answer; the page falls back to calendar months |

Files: new `objects/TripBilling.php`, `trip/billing.php`, `trip/confirm_many.php`, `tests/TripBillingTest.php`; changed `config/api_routes.php` (2 routes), `objects/TripManagement.php` (`actionErrorCode`), `tests/TripAuthorizationContractTest.php`, `tests/OpAccessContractTest.php`. The deploy file list and a new release manifest must add the new files. KPN DRIVER side (`docs/partner-api.md` 3.13): `GET /billing?company=&start=`, `POST /trips/op-confirm-many`.

## Signatures (2026-12-30, DRV-01/02/03)

- **OP confirming for the driver signs.** `POST /api/trip/confirm` and `POST /api/trip/confirm-many` now require `signature` (the OP person's own saved signature, the `data:image/png|jpeg;base64,…` from `GET /api/user/signature`) and `signatureName`, checked by `UserSignatureRequest::parse` (same limits as a saved signature). None = 422 `SIGNATURE_REQUIRED` (the page asks them to save one on their profile first); not a valid saved signature = 400 `INVALID_REQUEST`; KPN DRIVER can't read it = 422 `SIGNATURE_INVALID`. confirm-many sends one copy for every round. The body limits grow by `UserSignatureRequest::MAX_BODY_BYTES`. KPN DRIVER keeps a copy with the round, so a later profile change doesn't touch old rounds.
- **Signatures passed to the page** as `{ name, at, url }` or `null`; `url` is a 5-minute link to KPN DRIVER itself (any other origin is dropped, `TripSignatures::shown`), opened by the browser, never through this Backend:
  - `trip/read` rows and the confirm answer: `opConfirm.signature` (shown as "เซ็นแทน"); the confirm answer also has `signature`.
  - `trip/billing`: `drivers[].confirmed.signature` (the driver's finger signature on the cycle).
  - Extra-vehicle slip (show / save): `signature` (the outside driver's end-of-day signature, printed over "คนขับ"); links carry `signed: true` once the driver signed.
- Files: new `objects/TripSignatures.php`, `tests/TripSignaturesTest.php`; changed `objects/TripManagement.php`, `objects/TripBilling.php`, `objects/TripExtraSlips.php`, `objects/TripExtraLinks.php`, `trip/confirm.php`, `trip/confirm_many.php` and their tests. KPN DRIVER side: `docs/partner-api.md` v0.23.

## Files

New: `config/kpn_driver.php`, `objects/KpnDriverClient.php`, `objects/TripManagement.php`, `middleware/require_trip_permission.php`, `trip/companies.php`, `trip/read.php`, `trip/unlock.php`, `docs/trip-management-api.md`, `tests/KpnDriverClientTest.php`, `tests/TripManagementTest.php`, `tests/TripAuthorizationContractTest.php`.

Summary (2026-12-15): new `objects/TripSummary.php`, `trip/summary.php`, `tests/TripSummaryTest.php`; changed `config/api_routes.php` (`/api/trip/summary`) and `tests/TripAuthorizationContractTest.php`. The deploy file list and a new release manifest must add the new files, as below.

Changed: `config/api_routes.php` (3 routes), `objects/Permission.php` (`TRIP_READ`, `TRIP_UNLOCK`), `config/authorization.php` (Operation), `tests/RoleAuthorizationPolicyTest.php`, `.env.example`.

**Deployment (not changed here, to be done by the repository owner):** `scripts/deploy.security.psm1` must allow the new files above (its file list) and the new parent directory `trip` (`AllowedParentDirectories`, and the rule that lets the deploy create a new remote directory, currently written for `vehicle`), and a new release manifest must list them.

## KPN DRIVER side

The partner endpoints used are `GET /companies`, `GET /trips?company=&from=&to=`, `POST /trips/unlock`, `POST /trips/op-confirm` and `POST /trips/cut`, plus `GET /drivers?company=` for the summary (KPN DRIVER `docs/partner-api.md` 3.3, 3.5, 3.8–3.11), all with `Authorization: Bearer <token>`, 120 requests/minute.

## Runtime and verification
Requires curl, JSON, mbstring, OpenSSL and a trusted CA store on PHP 7.4/8.4. The configured URL is Production despite its staging hostname. Defaults are disabled with an empty token; no live calls are authorized. Only the approved HTTPS host/path and port 443 are accepted. Deployment tooling, new release manifest and full regression are pending. Existing driver/vehicle policy conflicts and seven prior failures remain unresolved.
