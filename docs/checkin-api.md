# Employee Check-in API

Check-in rounds that any signed-in office user can create: pick company staff (`employee_mt` rows whose `POSIT` is not a driver type), drivers (`Driver::DRIVER_TYPES`, optionally limited to own `KPN` or subcontract `SUB` drivers by `EMPLOYEE_TYPE`, and to factories by `M_CUSTOMER`, where `-` picks drivers without a regular factory), or everyone still employed (`all`, no filters). The name list is copied when the round is created. Employees tap an RFID card on a USB reader that types the number into the round page; the server matches it against the employee's current `employee_mt.RFID` and ticks the name.

- Database: `kpattgroup_checkin` (`database/migrations/20261218_checkin_schema.sql`), tables `ck_sessions` and `ck_participants`. Employee and factory data are read-only.
- Permission: `checkin.use`, granted to `Admin`, `AdminHR` and `AdminIT` only. Every call needs a real ERP user (same resolution as Vehicle Inspection); POSTs need a trusted Origin, the CSRF header and `Content-Type: application/json`.
- Card numbers are compared without whitespace and leading zeros, and are never returned or stored by this module.
- Everyone with `checkin.use` can see every round and its names (read only). Scanning, ticking, closing, reopening and deleting a round are for its creator only, except that `Admin` and `AdminHR` can change each other's rounds (the creator's current role is read from `kpattgroup_user.users`). Rounds and sessions return `canEdit` for the UI; the server enforces it (403 `NOT_CREATOR`).

| Method | Path | Body / query | Result |
|---|---|---|---|
| GET | `/api/checkin/factories` | | `[{ code, shortName, fullName, driverCount, driverCounts: { KPN, SUB } }]`; the first entry is `code: "-"` (no regular factory, names null) |
| GET | `/api/checkin/sessions` | | `[{ id, title, sessionDate, location, remarks, audience, customerCodes, driverTypes, status, createdByName, createdByMe, canEdit, createdAt, closedAt, total, checked }]` |
| GET | `/api/checkin/session` | `?id=` | the round plus `participants: [{ id, employeeCode, fullName, position, customerCode, factoryName, checkedInAt, checkMethod, checkedByName }]` |
| POST | `/api/checkin/sessions/create` | `{ title, sessionDate: YYYY-MM-DD, location?, remarks?, audience: staff\|driver\|all, customerCodes?: [], driverTypes?: [KPN, SUB] }`; both filters apply to `driver` only, `driverTypes` needs at least one and both means no type filter | 201 `{ id, total }`; 400 when no active employee matches or a code is unknown |
| POST | `/api/checkin/sessions/status` | `{ id, open: bool }` | needs `canEdit`, else 403 `NOT_CREATOR` |
| POST | `/api/checkin/sessions/delete` | `{ id }` | needs `canEdit`; deletes the names too |
| POST | `/api/checkin/scan` | `{ sessionId, rfid }` | `{ result, participant?, name? }`, result is `checked`, `already`, `not_in_list` (with `name`), `unknown` or `ambiguous`; needs `canEdit`; 409 when closed |
| POST | `/api/checkin/mark` | `{ participantId, checked: bool }` | the participant; manual tick or undo; needs `canEdit`; 409 when closed |

Errors use the usual envelope with `data.code`: `INVALID_REQUEST` (400), `NOT_CREATOR` (403), `NOT_FOUND` (404), `CONFLICT` (409), `CHECKIN_UNAVAILABLE` (503).
