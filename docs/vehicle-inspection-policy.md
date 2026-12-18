# Vehicle Inspection Database and Authorization Policy

Moved verbatim from the `AGENTS.md` of `feature/vehicle-inspection` when `main` replaced `AGENTS.md` with `CLAUDE.md`. Not yet reconciled with `CLAUDE.md`; where they conflict, `CLAUDE.md` and the approval rules win.

## Database Access Policy

This policy applies to Vehicle Inspection and does not loosen the existing
SAFE-OP, Driver Support, or other ERP data access requirements.

### Existing ERP Master Databases â€” Read-only

- Treat `kpattgroup_admin`, `kpattgroup_mk`, `kpattgroup_op`,
  `kpattgroup_user`, and every other existing ERP master database as
  read-only within Vehicle Inspection.
- Permit `SELECT` only. Do not execute `INSERT`, `UPDATE`, `DELETE`,
  `REPLACE`, or any schema/data-changing operation against these databases.
- Never modify ERP master data or schemas.
- Use database credentials whose grants enforce read-only access to the
  authorized ERP schemas/tables; application checks alone are insufficient.
- Continue to preserve existing SAFE-OP read-only rules and shared queries.

### Module-owned Vehicle Inspection Database

- `kpattgroup_vehicles` is the only database owned by this module and the
  only database where Vehicle Inspection may have write or schema privileges.
- Approved module operations may include `SELECT`, `INSERT`, `UPDATE`,
  `DELETE`, `CREATE TABLE`, `ALTER TABLE`, and schema migrations, scoped to
  `kpattgroup_vehicles` only.
- Destructive operations require explicit approval.
- Use transactions, constraints, indexes, and validation where appropriate.
- Never grant Vehicle Inspection write/schema privileges on an ERP master
  database or any other database.

### Shared Database Infrastructure

- Reuse the existing `Database::connect(string $database)`, PDO setup,
  connection cache and `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD`
  environment contract. Preserve existing SAFE-OP and Driver Support callers.
- Do not add database connection profiles or database accounts solely for
  Vehicle Inspection unless an approved future requirement needs them.
- Vehicle Inspection reads vehicle and employee data from
  `kpattgroup_admin`, customer data from `kpattgroup_mk`, and stores inspection
  transactions in `kpattgroup_vehicles`. Database/table names must be fixed in
  trusted server-side code; never accept arbitrary identifiers from requests.
- The developer has confirmed that the company provides a Production
  application account with SELECT-only access to ERP master databases and
  full database-scoped access to `kpattgroup_vehicles`. Company IT must verify
  these Production grants before deployment; do not claim they were
  independently verified. Do not connect to Production from a developer
  workstation or modify Production accounts/grants.
- Local development and tests use authorized local ERP clones at
  `127.0.0.1:3307`; preserve the existing local DB configuration. Local root
  privileges are not evidence of Production least-privilege enforcement.
- Never modify ERP master data, including local clones. Protect cloned company
  data; never commit database dumps or sensitive records. Vehicle Inspection
  application code may write/schema-change only `kpattgroup_vehicles`.
- Destructive operations in `kpattgroup_vehicles` require explicit approval.

### Schema and Deployment Workflow

- Develop and test Vehicle Inspection schemas locally. New module tables belong
  only in `kpattgroup_vehicles`.
- Store approved SQL migrations in version control and include rollback
  instructions where practical. Never migrate local ERP master data to
  Production, overwrite Production ERP master data, or migrate synthetic/test
  inspection records to Production.
- Never execute Production migrations from a developer workstation. Company IT
  must prepare a Production backup and execute approved migrations and
  application deployment.
- Follow this workflow: analyze requirements; develop frontend/backend locally;
  design and test schemas locally; run functional, integration, security and
  regression checks; prepare SQL migrations and deployment instructions;
  commit/push approved source; hand off code/migrations to IT; IT backs up,
  migrates and deploys; then run Production smoke tests and UAT.

### Vehicle Inspection Authorization

> **Superseded (2026-12-15):** authorization now uses the shared `requireVehicleReadPermission()` guard and the role map in `config/authorization.php`. The role list and Local Profile rules below describe the earlier design; see `vehicle-inspection-api.md` for current behavior.

- Permit only `Admin`, `AdminIT` and `Maintenance`. Every Vehicle Inspection
  endpoint must enforce authorization on the backend for each request; frontend
  menu visibility is not authorization.
- For local Vehicle Inspection access only, require `APP_ENV=local`,
  `ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true`, a loopback `REMOTE_ADDR`, a valid
  non-expired backend-established Local Microsoft Profile session, a unique
  ERP identity mapping, and a fresh backend role check. Never accept frontend
  roles/permissions or `X-Forwarded-For` as identity or origin proof.
- Local Profile sessions remain profile-only and must never satisfy Production
  ERP authentication. Production continues to require the standalone ERP
  session, current identity/eligibility resolution, and `vehicle.read` policy.
- Microsoft 365 authentication verifies identity, backend RBAC controls
  module/API access and MariaDB grants constrain database operations. A shared
  application account does not independently isolate permissions between
  modules. Additional database accounts require a future explicit requirement
  and approval.

### Database Migration Policy

- The developer is authorized to prepare and perform approved database migrations for kpattgroup_vehicles.
- Develop and test all database schema changes locally before production migration.
- Create and modify tables only within kpattgroup_vehicles.
- Preserve existing ERP master databases as read-only.
- Maintain version-controlled SQL migration scripts.
- Verify schema compatibility before applying migrations.
- Ensure a production backup is available before migration.
- Prepare rollback instructions where practical.
- Never migrate local ERP master data back to production.
- Never migrate temporary or synthetic test records to production.
- Never overwrite existing production data without explicit approval.
- Destructive operations require explicit approval.
- Production migration must be performed through the company's authorized database access mechanism.
- The developer's local workstation cannot directly connect to the production database.
- Do not attempt to bypass production network restrictions.
- Coordinate application deployment and environment configuration with the company IT administrator.
