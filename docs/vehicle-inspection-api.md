# Vehicle Inspection Vehicle Master APIs

Both endpoints use the shared `requireVehicleReadPermission()` guard and the trusted server-side `vehicle.read` permission. `config/authorization.php` is the source of truth for the roles that hold it.

In Production the guard requires the existing standalone ERP session and eligibility checks and refreshes the role on every request. With `APP_ENV=local`, a direct loopback `GET` is allowed without a session (same as Vehicle Information); non-loopback clients get 403 and non-GET requests still need the standalone principal. Forwarding headers and frontend role/permission values are never trusted.

The current development topology keeps the React dev server bound to `127.0.0.1` and proxies `/api` to `127.0.0.1:8000`; the documented PHP server is also bound to loopback. Keep both bindings loopback-only. The backend uses the direct `REMOTE_ADDR` and does not infer client locality from proxy headers.

## Exact vehicle lookup

`GET /api/vehicle-inspection/vehicle?plate={registrationPlate}` performs an exact lookup. The required `plate` value is trimmed, must be a scalar valid UTF-8 string without control characters, and may contain at most 50 Unicode characters (the verified `VH_REGIS_PLATE VARCHAR(50)` column length). Duplicate `plate` query keys are rejected. Matching uses the repository's exact, case-sensitive stored-byte comparison; the API does not uppercase or otherwise normalize registration plates.

Success (`200`) returns these seven `data` fields:

```json
{
  "status": "success",
  "message": "Vehicle retrieved successfully.",
  "data": {
    "vehicleId": "123",
    "registrationPlate": "TEST-001",
    "vehicleType": "BUS",
    "driverName": "Example Driver",
    "customerFactory": "Example Factory",
    "customerShortName": "EXAMPLE",
    "drivingLicenseType": "Type 1"
  }
}
```

`vehicleType` is the raw `vehicles_data.VH_TYPE` value. Known values include `BUS`, `MINIBUS`, `VAN`, `PICKUP` and `VEHICLE_ADDON`; null and unexpected values are returned as stored, without mapping. Relationship fields may be null. `customerFactory` is resolved from `customer_data.FULL_NAME` and `customerShortName` from `customer_data.SHORT_NAME`. When duplicate customer rows disagree, only the ambiguous name field is null; a conflict in `SHORT_NAME` does not discard an unambiguous `FULL_NAME`.

## Partial vehicle search

`GET /api/vehicle-inspection/search?keyword={plateSubstring}` searches `vehicles_data.VH_REGIS_PLATE` for a partial plate match. `keyword` is required, trimmed, valid UTF-8 without control characters, and limited to 50 Unicode characters. Duplicate `keyword`, `page` or `limit` parameters are rejected.

Optional pagination follows Driver Search conventions: `page` is a positive integer, default `1`; `limit` is a positive integer, default `1000`, capped at `1000`. Results have deterministic ordering by `VH_REGIS_PLATE ASC, ID ASC`. The response includes the total match count and total pages. An empty result is a successful `200` response with `data: []` and `totalPages: 0`.

Matching uses MariaDB's column collation (`utf8mb3_unicode_ci` in the verified local schema): substring matching follows its case- and accent-insensitive comparison rules. User-provided `%`, `_` and the escape character `!` are escaped, so they are treated as literal characters rather than LIKE wildcards. SQL parameters are prepared and bound. Customer short names are resolved in one batched query per result page; missing or ambiguous short names are null. Search does not filter vehicle types or employee eligibility.

Example:

```http
GET /api/vehicle-inspection/search?keyword=TEST&page=1&limit=20
```

```json
{
  "status": "success",
  "success": true,
  "message": "Vehicles retrieved successfully.",
  "data": [
    {
      "vehicleId": "123",
      "registrationPlate": "TEST-001",
      "vehicleType": "BUS",
      "customerShortName": "TEST"
    }
  ],
  "pagination": {
    "total": 1,
    "page": 1,
    "limit": 20,
    "totalPages": 1
  }
}
```

## Errors and data access

Expected statuses for both endpoints: `400` invalid query parameters (after authorization), `401` authentication required/invalid, `403` forbidden or ineligible, `405` unsupported method (after authorization), `500` unexpected lookup failure and `503` authorization configuration/dependency unavailable. Exact lookup returns `404` when no plate matches. Search returns `200` with an empty list when no keyword matches. Internal database details are not returned. The shared core handles CORS preflight `OPTIONS` with `204` before endpoint authorization.

Vehicle and employee master data are read through `kpattgroup_admin`; customer data is read through `kpattgroup_mk`. Both are ERP master databases and are SELECT-only within this module. Neither endpoint accesses `kpattgroup_vehicles`.

## Rounds and inspection results (step 1)

All endpoints need a logged-in user (no anonymous Local access): standalone session in Production, loopback plus Local Microsoft profile or standalone session in Local. POST also needs a trusted Origin, `Content-Type: application/json` and the session CSRF token. Operation users only see entries of factories in `user_customer_access` (404 for others). Errors: 400 invalid body, 401, 403, 404, 405, 409 conflict, 413, 415, 503.

| Method and path | Permission | Body / query | Result |
|---|---|---|---|
| GET `/api/vehicle-inspection/rounds` | read | | rounds newest first with `inspectedVehicles`, `pendingCorrectionVehicles` (latest entry per vehicle) |
| POST `/api/vehicle-inspection/rounds/create` | write | `{year (Gregorian), roundNo 1-4, month 1-12, remarks?}` | 201 `{id}`; 409 if (year, roundNo) exists |
| POST `/api/vehicle-inspection/rounds/close` | write | `{id}` | closed rounds accept correction entries only |
| POST `/api/vehicle-inspection/rounds/open` | write | `{id}` | reopens a closed round |
| GET `/api/vehicle-inspection/rounds/delete-preview?id=` | write | | `{plans, inspections, images}` that a delete would remove |
| POST `/api/vehicle-inspection/rounds/delete` | write | `{id}` | hard delete of the round, its plans (both vehicle groups), appointments, inspections, corrections and image files |
| GET `/api/vehicle-inspection/inspections?roundId=`, `?customerCode=` (every round of one factory), `?noCustomer=1` (entries with no factory, the "อื่นๆ" history card; not with `customerCode`) or `?dateFrom=&dateTo=` (≤ 366 days), optional `customerCode`, `noCustomer=1`, `status`, `firstOnly=1`, `findings=1` | read | | entries without checklist details, by inspection date then plate (max 2000). Before searching, entries saved with no factory (`customer_code` NULL) take the vehicle's current `M_CUSTOMER` once Admin sets it, so they move under that factory (2026-12-24); entries that have a factory keep their snapshot. Each has `vehicleCode`, `vehicleType` (current `vehicles_data`); `findings=1` adds `failedItems [{ itemNo, problemType, description }]`, `additions [{ name, description }]`, `latestCorrection { id, inspectionDate, status, reinspectionDate } \| null`, `correctionCount` (corrections so far). Used by history, corrections and the F-MA-008 export |
| GET `/api/vehicle-inspection/inspection?id=` | read | | entry with `items` (32), `additions`, `correctionIds`, plus `vehicleCode`, `province`, `driverName`, `drivingLicenseType`: the vehicle's current master data (null when missing), not a snapshot of the inspection day |
| POST `/api/vehicle-inspection/inspections/create` | write | see below plus `roundId, vehicleId, parentId` (null = first inspection) | 201 `{id, status}`; 409 vehicle already inspected in round, or round closed |
| POST `/api/vehicle-inspection/inspections/update` | write | see below plus `id` | stores last updated at/by only |
| POST `/api/vehicle-inspection/inspections/delete` | write | `{id}` | hard delete; a first inspection takes its corrections |

Inspection fields: `formType` BUS/VAN/MINIBUS, `mileage?`, `inspectionDate` YYYY-MM-DD (Gregorian), `items` exactly 32 `{itemNo, result PASS|FAIL, problemType?, description}` (FAIL needs `description`; `problemType` is optional and no longer sent by the frontend since 2026-12-24; PASS drops `problemType` and keeps an optional `description`: the pass remark of items 14, 21, 22, 23, 32 or a correction re-check note), `additions` `[{id?, name, description}]` (`id` keeps an existing Addition on update), `reinspectionDate` (required and >= inspectionDate unless PASSED), `remarks?`. The server derives `status` (PASSED only when all 32 pass and there is no Addition) and records the logged-in user's `users.fullname`. A correction entry must name the round's first inspection of the same vehicle.

Tests: `tests/VehicleInspectionInputTest.php` (default suite) and opt-in `tests/VehicleInspectionStoreLocalIntegration.php` (Local 127.0.0.1:3307, synthetic year-2099 rows, cleaned up).

### Images (step 2)

Files live outside the web root in `VEHICLE_INSPECTION_IMAGE_PATH` (absolute, never under `public_html`, writable by PHP). Each file gets a random `<32 hex>.jpg` name; the row in `vi_inspection_images` links it to a FAIL item or an Addition. Validation uses the JPEG signature plus `getimagesizefromstring()` only, because `fileinfo` and `gd` are not confirmed on Production.

| Method | Path | Permission | Body / query | Result |
|---|---|---|---|---|
| POST | `/api/vehicle-inspection/images/upload` | write | `{ inspectionId, itemNo \| additionId, image }` (`image` is base64 JPEG, an optional `data:image/jpeg;base64,` prefix is allowed, max 1 MB decoded, request body max 1.5 MB) | 201 `{ id, size }`. 400 for a PASS item of a first inspection (a correction takes evidence on any item) or a non-JPEG, 404 for an unknown entry/Addition, 409 after 10 images on one item/Addition of an entry. On a correction, `additionId` may also be an Addition of its first inspection or sibling corrections (evidence for an Addition that passed and so has no row of its own) |
| GET | `/api/vehicle-inspection/image?id=` | read | | `image/jpeg` bytes, `Cache-Control: private, no-store`. 404 outside an Operation user's factories |
| POST | `/api/vehicle-inspection/images/delete` | write | `{ id }` | 200. The row goes first, then the file |

Upload is JSON instead of multipart, so PHP `upload_max_filesize` does not apply; `post_max_size` must be at least 2M. `GET /inspection` now returns `images: [{ id, itemNo, additionId, additionName, size }]`; create/update return `additionIds` in the order the Additions were sent. Updating an entry deletes images of items that are no longer FAIL (first inspections only) and of removed Additions, including evidence photos its corrections hold; deleting an entry deletes its files and those of its corrections.

### Plan and progress (step 3)

| Method | Path | Permission | Body / query | Result |
|---|---|---|---|---|
| GET | `/api/vehicle-inspection/plans` | read | | plans newest first: `[{ id, title, vehicleGroup, roundId, year, roundNumber, month, roundStatus, appointmentCount, firstDate, lastDate, createdBy, createdAt }]`. Operation users get only plans with one of their factories |
| POST | `/api/vehicle-inspection/plans/create` | write | `{ year, roundNo, month, vehicleGroup: subcontract\|company, title, open? }` | 201 `{ id, roundId }`. The round (year, round number) is reused or created; a new round is `closed` unless `open: true` (an existing round keeps its status). 409 when that round exists with another month, or already has a plan for the vehicle group |
| POST | `/api/vehicle-inspection/plans/delete` | write | `{ id }` | 200. Deletes the plan and its appointments; the round and its inspections stay |
| GET | `/api/vehicle-inspection/plan/factory-operators` | write | | `{ customerCode: [OP full name] }` from `user_customer_access` (active, role Operation), for the plan form |
| GET | `/api/vehicle-inspection/plan?planId=` | read | | `{ id, title, vehicleGroup, roundId, year, roundNumber, month, roundStatus, appointments: [{ id, date, location, planChanged, updatedAt, updatedBy, factories: [{ customerId, code, shortName, fullName, operators, acknowledgedBy, acknowledgedAt }] }], progress: [{ code, shortName, fullName, expectedVehicles, inspectedVehicles, pendingCorrectionVehicles }], outsidePlan: [{ code \| null, shortName, fullName, inspectedVehicles, pendingCorrectionVehicles }] }`. Operation users get only their factories; appointments without one are left out |
| POST | `/api/vehicle-inspection/plan/appointments/create` | write | `{ planId, date, location, customerCodes }` | 201 `{ id }`. 400 for an unknown code |
| POST | `/api/vehicle-inspection/plan/appointments/update` | write | `{ id, date, location, customerCodes }` | 200 `{ id, changed }`. A real change sets `planChanged` and clears every acknowledgement of the appointment; an identical save changes nothing |
| POST | `/api/vehicle-inspection/plan/appointments/delete` | write | `{ id }` | 200 |

- The API speaks `customer_data.CODE`; rows keep `customer_data.ID` so OP access (`user_customer_access`, by ID) can join them in step 4. Factory picker: `GET /api/vehicle/customers` (unique codes only).
- `expectedVehicles` counts every `vehicles_data` row whose trimmed `M_CUSTOMER` is the code: the table has no active/retired flag. `inspectedVehicles` uses the latest entry per vehicle (a correction replaces its first inspection).
- Local data (2026-12-15): 522 vehicles use 53 distinct `M_CUSTOMER` codes while `customer_data` has 51 rows, so a few codes cannot be planned; their vehicles show up only under `outsidePlan` (as code without a name).

### OP acknowledgement (step 4)

New permission `vehicle_inspection.acknowledge`, granted to Operation only.

| Method | Path | Permission | Body / query | Result |
|---|---|---|---|---|
| GET | `/api/vehicle-inspection/notices` | acknowledge | | `{ pendingCount, appointments: [{ id, planId, title, vehicleGroup, roundId, year, roundNumber, month, roundOpen, date, location, planChanged, pending, factories: [{ customerId, code, shortName, fullName, acknowledgedBy, acknowledgedAt }] }] }`. Open rounds only, factories limited to the caller's OP access. `pendingCount` = appointments with one of those factories not acknowledged yet (menu badge) |
| GET | `/api/vehicle-inspection/agenda` | read | | `{ corrections: [{ id, roundId, registrationPlate, vehicleCode, customerCode, customerShortName, customerFactory, date, issueCount }], appointments: [same shape as notices] }`. Corrections = latest entry per vehicle and round still `PENDING_CORRECTION`, by re-inspection date (overdue included); `id` opens the correction flow. Operation users: their factories, open rounds only. Users who see every factory: closed rounds' appointments too |
| POST | `/api/vehicle-inspection/notices/acknowledge` | acknowledge | `{ appointmentId }` | 200. Acknowledges every not-yet-acknowledged factory of the caller in that appointment (one OP per factory is enough). When no factory of the appointment is left, `planChanged` is cleared. 404 when the appointment has none of the caller's factories |

Frontend: central menu group "การแจ้งเตือน" → "แผนตรวจรถ" (`/app/notifications/vehicle-inspection-plan`), shown only with the acknowledge permission; the badge reloads on navigation and after acknowledging.

### Correction notices (Driver Support + OP)

Needs migration `20261222_vehicle_inspection_correction_notices.sql` (table `vi_correction_notices`). Before it runs, saving still works: no notice is raised and `GET /inspection` returns `notices: []`.

Saving an entry (`POST /inspections/create`) raises a notice when the result is `PENDING_CORRECTION` (`CORRECTION_REQUIRED`, "รอแก้ไขครั้งที่ N": 1 for a first inspection, k+1 for the k-th correction) or when a correction entry is `PASSED` (`CORRECTION_DONE`). A first inspection that passes raises none. Editing an entry (`/inspections/update`) never raises or resends one.

The notice goes to Driver Support right after the save, as one message of `docs/driver-notification-contract.md` (`category` `MAINTENANCE`, `audience` `EMPLOYEE` = the vehicle's `vehicles_data.DRIVER_CODE` at that moment, plus a `vehicleInspection` object with the plate, vehicle code, company, driver, round, issues and dates). The send never fails the save; its result is `deliveryStatus`:

| `deliveryStatus` | Meaning |
|---|---|
| `SENT` | Driver Support answered 200/201 |
| `FAILED` | any other answer, a timeout or a bad configuration (`deliveryError` says which; never the token or the body) |
| `NO_DRIVER` | the vehicle has no regular driver, nothing was sent |
| `DISABLED` | `DRIVER_SUPPORT_NOTIFY_ENABLED` is not `true`, nothing was sent |
| `PENDING` | stored, the send has not finished (only if the request died in between) |

| Method | Path | Permission | Body / query | Result |
|---|---|---|---|---|
| POST | `/api/vehicle-inspection/inspections/create` | write | (unchanged) | adds `noticeStatus`: the `deliveryStatus` above, or `null` when no notice was raised |
| GET | `/api/vehicle-inspection/inspection?id=` | read | | adds `notices: [{ id, event, driverName, deliveryStatus, deliveryError, deliveredAt, createdAt }]` |
| GET | `/api/vehicle-inspection/driver-support` | write | | `{ enabled }`: the summary step shows its Driver Support warning only when true |
| POST | `/api/vehicle-inspection/correction-notices/resend` | write | `{ id }` | sends a `PENDING`, `FAILED` or `DISABLED` notice again with the same message id → `{ deliveryStatus, deliveryError }`; 409 for `SENT` or `NO_DRIVER` |
| GET | `/api/vehicle-inspection/correction-notices` | acknowledge | | `{ pendingCount, notices: [{ id, inspectionId, event, registrationPlate, vehicleCode, customerCode, customerShortName, roundLabel, body, inspector, driverName, deliveryStatus, deliveredAt, createdAt, acknowledgedBy, acknowledgedAt }] }`, newest 200, the caller's factories only; `pendingCount` = not acknowledged |
| POST | `/api/vehicle-inspection/correction-notices/acknowledge` | acknowledge | `{ id }` | 200; one OP user per notice is enough, acknowledging again is not an error; 404 outside the caller's factories |

Item labels in the message come from `CorrectionNoticeMessage::ITEM_LABELS`, a copy of `ERP_frontend/src/views/vehicleInspection/inspectionChecklist.js`: change both together. Rescheduling a re-inspection (and its notice) is not built yet (`docs/backlog.md`).

## New vehicle registration (ลงทะเบียนรถเข้าใหม่)

A vehicle is checked (32 items) before the company takes it on. `pending` → `accepted` (also with failed items, since 2026-12-24: the result shows what is left) | `rejected` by a Supervisor-level inspector (`registration_approve`: Maintenance posit Supervisor, Assist Manager or Manager, and AdminIT). An accepted one waits for AdminHR, who enters it into `vehicles_data` by hand (master data stays read-only here) and marks it received (`vehicle_inspection.registration_receive`: Admin, AdminHR, AdminIT; Admin added 2026-12-24). Only pending ones can be edited or deleted (409 otherwise). Tables `vi_registrations`, `vi_registration_items`.

| Method | Path | Permission | Body / query | Result |
|---|---|---|---|---|
| GET | `/api/vehicle-inspection/registrations[?waitingForHr=1]` | read | | newest first (max 500): `[{ id, registrationPlate, province, driverName, drivingLicenseType, formType, mileage, customerCode, customerName, inspectionDate, result, decision, decidedBy, decidedAt, hrReceivedBy, hrReceivedAt, recordedBy, createdAt, updatedAt, updatedBy }]`; `waitingForHr=1` = accepted and not received |
| GET | `/api/vehicle-inspection/registration?id=` | read | | summary + `remarks`, `items [{ itemNo, result, problemType, description }]` |
| POST | `/api/vehicle-inspection/registrations/create` | write | `{ registrationPlate, province?, driverName, drivingLicenseType (รถยนต์ส่วนบุคคล \| รถยนต์ส่วนบุคคลตลอดชีพ \| ท.1–ท.5, migration 20261224_vehicle_registration_license_type.sql), formType, mileage (0–9999999), customerCode, customerName ("short · full" snapshot), inspectionDate, items (32), remarks? }` (mileage and factory need migration 20261224_vehicle_registration_mileage_customer.sql; older rows return them as null) | 201 `{ id }`; `result` is derived from the items |
| POST | `/api/vehicle-inspection/registrations/update` | write | `{ id, ...same }` | 200; 409 once decided |
| POST | `/api/vehicle-inspection/registrations/delete` | write | `{ id }` | 200; 409 once decided |
| POST | `/api/vehicle-inspection/registrations/decide` | registration_approve | `{ id, decision: accepted\|rejected }` | 200; 409 once decided |
| POST | `/api/vehicle-inspection/registrations/receive` | registration_receive | `{ id }` | 200; 409 unless accepted and not yet received |

## Daily vehicle checks (รายงานตรวจรถประจำวัน, 2026-12-22)

Read-only pass-through to the KPN DRIVER partner API (`KPN_DRIVER_API_*`, same connection as Trip Management). Nothing is stored in ERP.

Access: `vehicle_inspection.read` and either `vehicle_inspection.write` or no `vehicle_inspection.acknowledge` (Maintenance, AdminIT; not Operation, owner 2026-12-22). Checked in `middleware/require_daily_check_access.php` with `DailyCheckReport::allowed`. Production standalone session only, like Trip Management.

| Route | KPN DRIVER call | Answer `data` |
|---|---|---|
| `GET /api/vehicle-inspection/daily-checks/companies` | `GET /companies` | `companies`: short names, sorted |
| `GET /api/vehicle-inspection/daily-checks?company=&date=Y-m-d` | `GET /inspections?company=&date=` | `company`, `date`, `inspections` (failed items only) |
| `GET /api/vehicle-inspection/daily-check?id=` | `GET /inspections/{id}` | `inspection` with `items` (every item); 404 `NOT_FOUND` |

Fields passed on per check: `id, busNo, plate, date, submittedAt, submittedAtThai, driver{name, employeeCode}, formVersion, odometer, vehicleType, licenseType, passed, itemCount, failedItems[{no,name,note}], addition` (+ `items[{no,name,note,passed}]` in the detail). Anything else KPN DRIVER sends is dropped.

KPN DRIVER may give a check a new id when the driver deletes and resends it the same day; the page then reloads the day. Errors: 400 `INVALID_REQUEST`, 403 `PERMISSION_DENIED`, 503 `TRIP_SERVICE_UNAVAILABLE` / `TRIP_ACCESS_UNAVAILABLE`.
