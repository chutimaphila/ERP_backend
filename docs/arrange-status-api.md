# Arrange status API (สถานะจัดรถ)

ERP page **OPERATION CONTROL → สถานะจัดรถ** (`/app/operation-control/arrange-status`) and the card "สถานะจัดรถวันนี้" on แดชบอร์ดผู้บริหาร and การแจ้งเตือนของฉัน. The booking system computes everything; the Backend forwards one read-only call with its own token. Nothing is stored in ERP.

## GET /api/trip/arrange-status

| Query | |
| --- | --- |
| `date` | `Y-m-d`; left out = today |

Permission `arrange_status.read`: AdminIT and Managing Director by role; in Operation only people with the highest position held there now (`ArrangeStatus::withHeadPermission`, the order is `PaymentApprovers::SENIOR_POSITIONS`, accounts without a name do not count). When a Manager joins Operation, the Assist Manager loses the page. Everyone else gets 403. The page shows every factory: the per-user factory scope of Operation (`OpAccessScope`) is not applied. Works on the local site too.

200 `data` = the booking system's answer: `date`, `asOf`, `summary` (all nine counts), `factories[]` with `rounds[]`. An answer with a missing count, a malformed factory or another date is an error, never "0 factories".

| HTTP | Code | When |
| --- | --- | --- |
| 400 | `INVALID_REQUEST` | Wrong `date` |
| 403 | `PERMISSION_DENIED` | No `arrange_status.read` |
| 503 | `BOOKING_STATUS_NOT_READY` | Address or token missing in `.env`, or the booking system answered 401, 403 or 503 |
| 503 | `BOOKING_STATUS_BUSY` | The booking system answered 429 (120 requests/minute) |
| 503 | `BOOKING_STATUS_UNAVAILABLE` | Anything else |

## Configuration (.env)

| Key | |
| --- | --- |
| `BOOKING_STATUS_API_BASE_URL` | HTTPS, without `/arrange-status`. `https://dev.khungpattana.com/api/erp` is the development site; it changes when the booking system goes live |
| `BOOKING_STATUS_TOKEN` | Given privately by the booking system team. Never commit it or put it in the frontend |

## Booking system side

`GET {base}/arrange-status?date=` with `Authorization: Bearer`, `Accept: application/json` and `User-Agent: KPATT-ERP/1.0`, sent by `KpnDriverClient` (so calls to KPN DRIVER carry the same User-Agent since this change). Its data is cached for 1 minute; the page loads on open, on a new date and every 5 minutes.

## Files

New: `config/booking_status.php`, `objects/ArrangeStatus.php`, `trip/arrange_status.php`, `tests/ArrangeStatusTest.php`. Changed: `config/api_routes.php`, `config/authorization.php`, `objects/Permission.php`, `objects/KpnDriverClient.php`, `account/profile.php`, `auth/microsoft-profile-exchange.php`, `.env.example`. A new release manifest must list them.
