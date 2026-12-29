# Fuel API ("จัดการน้ำมัน")

Internal API for the ERP page **HR & GA → จัดการน้ำมัน** (`/app/hr-ga/fuel`). It replaces *Manage Oil* of the old ERP for new fills: drivers save a fill in the K-PATT Driver app (LINE) with its receipt number and fuel card, the office checks it here and keeps the cards.

Fills, bills and cards live in **KPN DRIVER** (partner API §3.14), not in `fueloil_record`; the old rows stay in the old system. This Backend checks the ERP session and the permission, validates the request, forwards it server-to-server with the same Bearer token as Trip Management (`KPN_DRIVER_API_*` in `.env`, see `docs/trip-management-api.md`) and passes on the fields the page needs. No new table and no new `.env` value.

## Rules

- The driver must type the receipt number and pick a card, and the odometer can't be lower than the vehicle's fill before it. So **the cards must be registered here before drivers can save a fill**.
- The driver may change or delete their own fill on the day it was saved, until the office confirms it. Every change is logged (who, when, before → after) and returned in `edits`. A deleted fill is gone with its log.
- The office **confirms** each fill (2026-12-28): it picks the petrol station and may correct the odometer, receipt number and card. `billedAt` set = confirmed; `billedBy` / `billedAt` = the last office person who did. A confirmed fill can be corrected and confirmed again; each changed field is logged in `edits` with `by.office: true`. The office can't change litres or baht, and can't delete a fill.
- A corrected odometer must lie between the vehicle's fills before and after it.
- Card names are unique; `VIP3` and `VIP03` count as the same card.
- **The card PIN is never asked for, stored or shown.** The whole card number is stored encrypted in KPN DRIVER; the page shows the last 4 digits and the whole number only in the edit dialog.
- There is no factory scope: these roles see every factory.

## Endpoints

| Method | Path | Permission | Purpose |
|---|---|---|---|
| GET | `/api/fuel/records?from=&to=` | `fuel.read` | Fills, newest first. Both dates, at most 93 days |
| POST | `/api/fuel/bill` `{id, billNo, cardId, station, odometer}` | `fuel.write` | Confirms the fill. `station` and `odometer` may be left out together (an older page): both stay |
| GET | `/api/fuel/cards` | `fuel.read` | Cards, with the baht and number of fills of this month |
| POST | `/api/fuel/card` `{id, name, number, issuedOn, expiresOn, amount, note}` | `fuel.write` | `id: null` registers a card, otherwise changes it |

- `fuel.read` / `fuel.write`: Account, Admin, AdminHR, Managing Director, AdminIT.
- POST needs a trusted Origin, `application/json` and the CSRF token. The body must have exactly the fields above.
- `billedBy` comes from the session, never from the body.

A record:

```json
{ "id": 7, "filledAt": "2026-12-24 15:29", "savedAt": "2026-12-24 15:31", "company": "DAIKYO", "busNo": "D01", "plate": "30-1111",
  "driver": { "name": "…", "employeeCode": "KPN030" }, "odometer": 1400, "previousOdometer": 1000, "liters": 50, "amount": 1600,
  "billNo": "000965", "card": { "id": 3, "name": "VIP03" }, "station": null, "billedBy": null, "billedAt": null,
  "edits": [{ "at": "2026-12-24 15:40", "by": { "name": "…", "employeeCode": "KPN030", "office": false },
              "changes": [{ "field": "liters", "from": 45, "to": 50 }] }] }
```

Times are Bangkok time. `previousOdometer` = the same vehicle's fill before (null = none in the last 120 days). `edits` = oldest first; `field` = `filledAt`, `odometer`, `liters`, `amount`, `billNo`, `card` (names) or `station` (`""` = none yet). `station` is one of Caltex Lo., Caltex Tr., PTT Lo., PTT Tr., Bangchak, Credit (since 2026-12-29; older records keep their old names; KPN DRIVER checks it; the page has the same list).

## Errors

| HTTP | `data.code` | Meaning |
|---|---|---|
| 400 / 422 | `INVALID_REQUEST` | A field or date is not valid |
| 404 | `FUEL_NOT_FOUND` | No such fill (the driver may have deleted it) or no such card to change |
| 404 | `FUEL_CARD_NOT_FOUND` | The chosen card does not exist |
| 409 | `FUEL_CARD_NAME_TAKEN` | A card with this name exists |
| 409 | `FUEL_DUPLICATE` | With this odometer it is the same as another fill of the vehicle |
| 422 | `FUEL_ODOMETER_TOO_LOW` / `FUEL_ODOMETER_TOO_HIGH` | Below the fill before / above the fill after; `data.limit` = that odometer |
| 503 | `FUEL_SERVICE_UNAVAILABLE` | KPN DRIVER did not answer, or is older than §3.14 |

Handlers: `trip/fuel_*.php` (in the existing `trip/` folder, so the deploy tooling needs no new directory). Logic: `objects/FuelManagement.php`. Tests: `tests/FuelManagementTest.php`.
