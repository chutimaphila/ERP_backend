# Conduct Score API ("คะแนนความประพฤติ")

Internal API for the ERP page **OPERATION CONTROL → คะแนนความประพฤติ** (`/app/operation-control/conduct`). OP takes score off a driver for an incident (late, not scanning, speeding, a complaint, a failed breath test, …) or gives some back. The driver sees the result in the KPN DRIVER LINE app.

The score lives in KPN DRIVER (partner API §3.7). This Backend checks the ERP session, the permission and OP's factory scope, validates the request, forwards it server-to-server with the same Bearer token as Trip Management (`KPN_DRIVER_API_*` in `.env`, see `docs/trip-management-api.md`) and passes on the fields the page needs.

## The score

- **Out of 100 everywhere** (since 2026-12-25): everyone starts at 100, and OP and the driver see the same number. Before that OP worked in points (50 = full); KPN DRIVER doubled the old entries, so nobody's score changed.
- Each entry is a **deduct** or an **add**. The balance is walked by date from 100 and kept between 0 and 100 at every step, so an add only gives back what was lost.
- There is no reset yet. The score is per person (employee code), not per vehicle.
- **The driver sees each entry's date, its score and its reason**, never who recorded it. Don't put other people's names or private details in the reason.
- Suggested incidents come from KPN DRIVER (`GET /conduct/cases`). They are suggestions only: OP may type any score from 1 to 100.

## Who is listed

The ERP's working drivers: `employee_mt` (kpattgroup_admin) with `TRIM(POSIT)` in Driver / Driver Subcontract / Driver Addon / Driver Standy and `RESIGN IS NULL` (the same rule as Driver Support), each under the factory of its customer code (`M_CUSTOMER` → `customer_data.SHORT_NAME`, upper-case, the name `OpAccessScope` uses). A driver whose customer code is missing or ambiguous is under no factory and only reachable by users without a factory restriction. Read-only.

## Routes and authorization

| Method | Route | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/api/conduct/factories` | `conduct.read` | Factory picker (with number of drivers) + suggested incidents |
| GET | `/api/conduct/drivers?company=` | `conduct.read` | One factory's drivers with their score |
| GET | `/api/conduct/history?employeeCode=` | `conduct.read` | One driver's score and every entry |
| POST | `/api/conduct/record` | `conduct.write` | Deduct or add score |
| POST | `/api/conduct/cancel` | `conduct.write` | Cancel an entry recorded by mistake |

- Same authorization as Trip Management (`requireTripPermission`): Production standalone session only, role from the server-side principal; outside Production 503 `TRIP_ACCESS_UNAVAILABLE`.
- conduct.read and conduct.write are granted only to AdminIT, Operation and Managing Director.
- Factory scope: an **Operation** user reaches only the drivers of the factories assigned to them (`user_customer_access`). `drivers` checks the factory; `history`, `record` and `cancel` check the driver's factory. Another factory = 403 `PERMISSION_DENIED`; not a working driver = 404 `CONDUCT_DRIVER_NOT_FOUND`.
- `record` and `cancel` also need a trusted Origin, `Content-Type: application/json` and the session CSRF token; body ≤ 4 KB. "Who recorded" (`givenBy`) is taken from the server session, never from the request.
- Authorization runs first, then the factory scope, then the KPN DRIVER connection.
- The ERP database or KPN DRIVER down = 503 `CONDUCT_SERVICE_UNAVAILABLE` (KPN DRIVER switched off = 503 `TRIP_SERVICE_UNAVAILABLE`).

Handlers: `trip/conduct_*.php` (in the existing `trip/` folder, so the deploy tooling needs no new directory). Logic: `objects/ConductScore.php` (validation, answers) and `objects/ConductDirectory.php` (drivers by factory). Tests: `tests/ConductScoreTest.php`, `tests/ConductAuthorizationContractTest.php`.

## GET /api/conduct/factories

```json
{ "full": 100, "today": "2026-12-18",
  "factories": [ { "company": "SOLSTICE", "drivers": 14 } ],
  "cases": [ { "key": "speeding", "label": "ขับเร็ว", "kind": "deduct", "min": 10, "max": 14 } ] }
```

## GET /api/conduct/drivers?company=SOLSTICE

Lowest score first. A driver with no entry yet has 100. `deducted` / `added` = number of entries.

```json
{ "company": "SOLSTICE", "full": 100,
  "drivers": [ { "employeeCode": "SUB835", "name": "นาย…", "score": 88, "deducted": 2, "added": 0, "lastDate": "2026-12-17" } ] }
```

## GET /api/conduct/history?employeeCode=SUB835

Newest first. `givenBy` is shown to OP only (KPN DRIVER never shows it to the driver).

```json
{ "employeeCode": "SUB835", "name": "นาย…", "company": "SOLSTICE", "full": 100, "score": 88,
  "entries": [ { "ref": "erp-…", "kind": "deduct", "score": 10, "reason": "ลูกค้าร้องเรียน ขับเร็ว", "date": "2026-12-17", "givenBy": "OP …", "createdAt": "2026-12-17T03:10:00Z" } ] }
```

## POST /api/conduct/record

```json
{ "employeeCode": "SUB835", "kind": "deduct", "score": 10, "reason": "ลูกค้าร้องเรียน ขับเร็ว", "date": "2026-12-17", "requestId": "<32 hex>" }
```

- `kind` deduct | add · `score` integer 1–100 (sent to KPN DRIVER as `score`) · `reason` required, ≤ 255 characters · `date` Y-m-d, not in the future (Bangkok).
- `requestId`: 32 lower-case hex characters, made by the page once per dialog. It becomes the KPN DRIVER ref `erp-<requestId>`, so a resend after a network error is counted once (`duplicate: true`).
- 200 `{ duplicate, score, entry }` · 400 / 422 `INVALID_REQUEST`.

## POST /api/conduct/cancel

```json
{ "employeeCode": "SUB835", "ref": "erp-…" }
```

The entry is deleted in KPN DRIVER and the score is counted again. KPN DRIVER only cancels a ref that belongs to that employee code (`POST /conduct/cancel`), so OP can never cancel another factory's entry. 200 `{ score }` · 404 `CONDUCT_ENTRY_NOT_FOUND`.
