# Trip comparison API (ตารางเทียบจำนวนเที่ยว)

ERP page `/app/operation-control/trip-compare`: per route and day, วางบิล next to พขร. and the difference, before the invoice is sent. Nothing is stored in ERP. The numbers come from KPN DRIVER's `/trips`, whose rounds are the booking system's plan plus the drivers' scans (docs/trip-management-api.md).

Counting (user decision 2026-12-29, `objects/TripCompare.php`):

| | |
| --- | --- |
| วางบิล (`planned`) | Every round still in the booking system's plan, a round OP cut included |
| พขร. (`ran`) | Rounds with status `confirmed`: scanned by the driver, or confirmed by OP for the driver |
| ผลลัพธ์ | วางบิล − พขร.; negative = a round ran that is no longer in the plan |

Permission `trip_compare.read`: Account, Operation, Managing Director, AdminIT. Operation reaches only its own factories (`OpAccessScope`); the people with its highest position (`OpAccessScope::companiesWithHead`, also used by `/api/trip/summary` and `/api/trip/billing`) and the other roles reach every factory. Works on the local site too, when `KPN_DRIVER_API_*` is set there.

| Method | Route | |
| --- | --- | --- |
| GET | `/api/trip/compare/companies` | `companies[]` the user may compare |
| GET | `/api/trip/compare/cycles?company=` | `cycles[]`, `cycle` (the one to open with) and `available`, as `/api/trip/billing` but without the drivers; the tab uses the same billing cycle as ตารางเที่ยววิ่ง (2027-01-01) |
| GET | `/api/trip/compare?company=&from=&to=&by=` | At most 31 days. `by` = `shift` (an out round before 12:00 counts on the day before) or `date`, as `/api/trip/summary` |

`data`: `company`, `from`, `to`, `by`, `routes[]` (`route` or null, `days` = `{ "2026-12-28": { "planned": 6, "ran": 3 } }`; a day without rounds is left out) and `waiting` (planned rounds the driver may still scan, so the difference can still shrink).

Since 2027-01-01, to split a number by vehicle: `rounds[]` = every counted round (`route`, `day` it counts on, `planned`, `ran`, plus the fields of `/api/trip/summary`'s rounds; a round whose vehicle can't be read has only the first four, so the vehicles always add up to the route) and `vehicles[]` (bus number and plate, as `/api/trip/summary`; empty when the list can't be read). Drivers: name and code only.

A vehicle of another factory is often in the plan as its plate (`1กก1234` for bus `X05`), and the factory's own list doesn't have it. `vehicles[]` then takes its bus number (`code`), plate and driver from the ERP's `vehicles_data` (plate compared without spaces, dots and dashes; only when exactly one vehicle matches).

## Sending to Account (2027-01-01)

`POST /api/trip/compare/submit` `{ company, by, days: [{ day, version }] }`, permission `trip_compare.submit` (Operation in its own factories, its head, AdminIT), Origin + CSRF. All days or none.

- One row per factory and day in `kpattgroup_account.trip_submissions` (`database/migrations/20270101_trip_submissions.sql`), with the rounds and vehicles as they were. No route changes or deletes a row. Account's corrections are stored apart (below).
- `version` comes from `GET /api/trip/compare` (`versions`, '' for a day without rounds). The Backend reads KPN DRIVER again and refuses when any round of the day differs.
- Operation can't change a total here (user decision 2027-01-01). A forgotten scan is confirmed in the tab คนขับยืนยันเที่ยว, a wrong plan is corrected in the booking system. `sent` equals `ran`.
- The rounds of a sent day are locked (user decision 2027-01-01; `trip/sent_day_lock.php`): confirm, cut, unlock and a new extra-vehicle link answer 409 `TRIP_DAY_ALREADY_SENT`, `confirm-many` lists them under `failed`, and `/api/trip/read` returns `canConfirm`, `canCut`, `canUnlock` = false. When the submissions can't be read these routes answer 503.
- The first day sent fixes `by` for the whole billing cycle of the factory. Changing it from one cycle to the next can count the first night shift's ride home twice or not at all.

`GET /api/trip/compare` also returns `submissions[]` (`day`, `by`, `planned`, `ran`, `sent`, `submittedBy`, `submittedAt`), `versions`, `waitingDays`, `fixedBy` and `submissionsAvailable`. A sent day shows its stored rounds, also when OP confirms or cuts one of them later. `submissionsAvailable: false` = the table can't be read: the live numbers still come, nothing can be sent.

Account gets only the sent days, whatever it asks for; `sent=1` gives the same view to others (AdminIT's menu in ACCOUNT). `companies` then lists the factories with at least one day sent.

| 409 code | When |
| --- | --- |
| `TRIP_DAY_ALREADY_SENT` | One of the days was sent before |
| `TRIP_DAY_STILL_OPEN` | Today or later, or a round may still be scanned |
| `TRIP_NUMBERS_CHANGED` | The rounds are not the ones on screen |
| `TRIP_COUNT_MODE_FIXED` | The cycle is counted the other way |
| `TRIP_BILLING_CYCLE_UNKNOWN` | KPN DRIVER can't tell the factory's billing cycle of the day |

## Corrections by Account (2027-01-02)

Account corrects วางบิล and พขร. per vehicle of a route and day, only on sent days, with a 3-digit code from the Managing Director. The result and the route's numbers are always computed (user decisions 2027-01-02).

| Method | Route | Permission | |
| --- | --- | --- | --- |
| POST | `/api/trip/compare/edit` | `trip_compare.edit` (Account) | `{ company, code, reason, cells: [{ day, route, bus, from: { planned, ran }, to: { planned, ran } }] }`; all cells or none |
| GET | `/api/trip/edit-code` | `trip_compare.edit_code` (Managing Director) | `current` = `{ code, createdBy, createdAt }` or null; the code goes to no other route |
| POST | `/api/trip/edit-code/new` | `trip_compare.edit_code` | makes a new code; the one before stops working |

- AdminIT holds both permissions on the local site only.
- The code has no expiry and wrong codes are not limited (user decision). It is stored readable, because the director can look it up any time.
- `trip_submissions` keeps what Operation sent, so `submissions[]` (`planned`, `ran`, `sent`) are not corrected numbers. Each correction is a row of `trip_submission_edits` (`database/migrations/20270102_trip_edits.sql`, run before the code); the newest row of a vehicle, route and day counts.
- `GET /api/trip/compare` returns the corrected counts in `routes[].days`, with `edit` = `{ planned, ran }` (the route as sent), and `edits[]` = `{ day, route, bus, planned, ran, sent: { planned, ran }, reason, by, at }`, the newest correction of each vehicle. `bus` = the bus number shown (`code`, else `busNo`; null = no readable vehicle), also on each round of a sent day. Operation sees them too. `rounds[]` stay as sent.
- KPN DRIVER and the booking system are not changed.

| 409 code | When |
| --- | --- |
| `TRIP_EDIT_CODE_MISSING` / `TRIP_EDIT_CODE_WRONG` | No code made yet / not the newest code |
| `TRIP_NUMBERS_EDITED` | Someone changed the cell after `from` was read |
| `TRIP_DAY_NOT_SENT` | The day is not sent, or the vehicle has no round of the route in the sent days around it |

Errors: 400 `INVALID_REQUEST`, 403 `PERMISSION_DENIED`, 503 `TRIP_SERVICE_UNAVAILABLE` (also when one row is unreadable: a wrong total must not reach an invoice).

New files: `objects/TripCompare.php`, `trip/compare.php`, `trip/compare_common.php`, `trip/compare_companies.php`, `tests/TripCompareTest.php`. Changed: `config/api_routes.php`, `config/authorization.php`, `objects/Permission.php`, `objects/ArrangeStatus.php`. A new release manifest must list them.
