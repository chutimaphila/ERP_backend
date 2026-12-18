# Vehicle Inspection: agreed scope (2026-12-15)

Target: Production on Friday 2026-12-18. Supersedes the "persistence out of scope" notes in `ERP_frontend/docs/vehicle-inspection-frontend-guidelines.md` and `vehicle-inspection-workflow.md`.

## Priority (cut from the bottom if late)
1. Rounds, inspection results, edit and delete
2. Image attachments (must ship Friday)
3. Inspection plan and X/Y progress
4. OP acknowledgement and the central notifications menu

## Permissions
- New `vehicle_inspection.write`: Maintenance, AdminIT.
- New `vehicle_inspection.read`: Maintenance, AdminIT, AdminHR, Managing Director, Operation.
- Other roles holding `vehicle.read` (Account, Marketing, Safety, Admin) do not see this module. Existing vehicle pages are unchanged.
- MAINTENANCE menu item points to `/app/vehicle-inspection`.

## Rounds
- Gregorian year + round number 1-4 + month. (year, round number) is unique.
- Write roles create and close rounds manually.
- Round "pending correction" is derived from its results, not stored.
- A closed round accepts no new inspections, only correction entries.

## Inspection results
- One inspection per vehicle per round. Reinspection is a "correction entry" in the same round, linked to the previous result. The latest entry is the vehicle's status.
- Recorder is the logged-in user's `users.fullname` (server session). The manual inspector picker is removed.
- Rules: any Addition entry makes the result PENDING_CORRECTION; reinspection date must be on or after the inspection date.
- Drafts stay in the browser only. The server saves once, on submit.
- Editable; store last updated at / by only (no change log).
- Hard delete after a confirm dialog. Deleting a first inspection also deletes its correction entries and all their images; deleting a correction entry leaves the original.
- All attached images (failed checklist items and Addition entries, in first inspections and correction entries) are stored as files outside the webroot, path from config (`.env`), and served only through an endpoint that checks `vehicle_inspection.read`.

## Plan
- A round has many appointments: date + location (K-PATT, Office Rayong, or free text) + one or more factories. A factory may appear in several appointments.
- Expected vehicles = `vehicles_data` rows of the planned factories; progress X/Y per factory.
- Vehicles of unplanned factories can be inspected and are listed as "outside plan".
- Responsible OPs come from `user_customer_access`.

## Acknowledgement
- One responsible OP per factory is enough; show who acknowledged.
- Badge counts only appointments nobody has acknowledged yet.
- Editing an appointment resets its acknowledgement and marks it "plan changed".
- New central "Notifications" menu group with "Vehicle inspection plan", visible to Operation. OP sees only their factories; AdminHR and Managing Director see all, read-only.

## Production
- Tables live in `kpattgroup_vehicles`, created by a migration tested locally first.
- Separate approval for each step: migration, backend deploy, frontend deploy.

## Not verified yet
- How completely `vehicles_data` links vehicles to factories (affects X/Y).
