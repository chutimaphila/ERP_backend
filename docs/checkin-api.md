# Employee Check-in API

Check-in rounds that any signed-in office user can create: pick company staff (`employee_mt` rows whose `POSIT` is not a driver type), drivers (`Driver::DRIVER_TYPES`, optionally limited to factories by `M_CUSTOMER`), or both. The name list is copied when the round is created. Employees tap an RFID card on a USB reader that types the number into the round page; the server matches it against the employee's current `employee_mt.RFID` and ticks the name.

- Database: `kpattgroup_checkin` (`database/migrations/20261218_checkin_schema.sql`), tables `ck_sessions` and `ck_participants`. Employee and factory data are read-only.
- Permission: `checkin.use`, granted to all nine office roles. Every call needs a real ERP user (same resolution as Vehicle Inspection); POSTs need a trusted Origin, the CSRF header and `Content-Type: application/json`.
- Card numbers are compared without whitespace and leading zeros, and are never returned or stored by this module.
- Only the creator of a round can close, reopen or delete it. Anyone with `checkin.use` can scan or tick names while it is open.

| Method | Path | Body / query | Result |
|---|---|---|---|
| GET | `/api/checkin/factories` | | `[{ code, shortName, fullName, driverCount }]` |
| GET | `/api/checkin/sessions` | | `[{ id, title, sessionDate, location, remarks, audience, customerCodes, status, createdByName, createdByMe, createdAt, closedAt, total, checked }]` |
| GET | `/api/checkin/session` | `?id=` | the round plus `participants: [{ id, employeeCode, fullName, position, customerCode, factoryName, checkedInAt, checkMethod, checkedByName }]` |
| POST | `/api/checkin/sessions/create` | `{ title, sessionDate: YYYY-MM-DD, location?, remarks?, audience: staff\|driver\|all, customerCodes?: [] }` | 201 `{ id, total }`; 400 when no active employee matches or a code is unknown |
| POST | `/api/checkin/sessions/status` | `{ id, open: bool }` | creator only, else 403 `NOT_CREATOR` |
| POST | `/api/checkin/sessions/delete` | `{ id }` | creator only; deletes the names too |
| POST | `/api/checkin/scan` | `{ sessionId, rfid }` | `{ result, participant?, name? }`, result is `checked`, `already`, `not_in_list` (with `name`), `unknown` or `ambiguous`; 409 when closed |
| POST | `/api/checkin/mark` | `{ participantId, checked: bool }` | the participant; manual tick or undo; 409 when closed |

Errors use the usual envelope with `data.code`: `INVALID_REQUEST` (400), `NOT_CREATOR` (403), `NOT_FOUND` (404), `CONFLICT` (409), `CHECKIN_UNAVAILABLE` (503).
