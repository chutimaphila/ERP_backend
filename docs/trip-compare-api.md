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
| GET | `/api/trip/compare?company=&from=&to=&by=` | At most 31 days. `by` = `shift` (an out round before 12:00 counts on the day before) or `date`, as `/api/trip/summary` |

`data`: `company`, `from`, `to`, `by`, `routes[]` (`route` or null, `days` = `{ "2026-12-28": { "planned": 6, "ran": 3 } }`; a day without rounds is left out) and `waiting` (planned rounds the driver may still scan, so the difference can still shrink).

Since 2027-01-01, to split a number by vehicle: `rounds[]` = every counted round (`route`, `day` it counts on, `planned`, `ran`, plus the fields of `/api/trip/summary`'s rounds; a round whose vehicle can't be read has only the first four, so the vehicles always add up to the route) and `vehicles[]` (bus number and plate, as `/api/trip/summary`; empty when the list can't be read). Drivers: name and code only.

Errors: 400 `INVALID_REQUEST`, 403 `PERMISSION_DENIED`, 503 `TRIP_SERVICE_UNAVAILABLE` (also when one row is unreadable: a wrong total must not reach an invoice).

New files: `objects/TripCompare.php`, `trip/compare.php`, `trip/compare_common.php`, `trip/compare_companies.php`, `tests/TripCompareTest.php`. Changed: `config/api_routes.php`, `config/authorization.php`, `objects/Permission.php`, `objects/ArrangeStatus.php`. A new release manifest must list them.
