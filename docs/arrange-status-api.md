# Arrange status API (สถานะจัดรถ)

ERP page **OPERATION CONTROL → สถานะจัดรถ** (`/app/operation-control/arrange-status`) and the card "สถานะจัดรถวันนี้" on การแจ้งเตือนของฉัน. Managing Director has the menu in MANAGING DIRECTOR, AdminIT in both sections. The booking system computes everything; the Backend forwards one read-only call with its own token. Nothing is stored in ERP.

## GET /api/trip/arrange-status

| Query | |
| --- | --- |
| `date` | `Y-m-d`; left out = today |

Permission `arrange_status.read`: Operation, Managing Director and AdminIT; everyone else gets 403. Operation sees only the factories assigned to it in `user_customer_access`, its head (`ArrangeStatus::isOperationHead`) and the other two roles see every factory (`OpAccessScope::companiesWithHead`, user decision 2027-01-01). For a limited user the nine counts are worked out again from the factories left (`ArrangeStatus::onlyFactories`). Factories are paired with ERP by the booking system's `factory` code; codes that differ from the ERP short name are in `ArrangeStatus::ERP_NAMES` (confirmed by the user 2027-01-01; the site `archem` is named ACT but ERP's ACT is `arakawa`). A factory that pairs with nothing is hidden from Operation staff: now `archem`, `prospira`, `hopintech`, `krc`, `phyathai`, `ppi`. Works on the local site too.

200 `data` = the booking system's answer, narrowed as above: `date`, `asOf`, `summary` (all nine counts), `factories[]` with `rounds[]`. An answer with a missing count, a malformed factory or another date is an error, never "0 factories".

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
