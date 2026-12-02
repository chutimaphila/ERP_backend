# SAFE-OP Backend — AGENTS.md

## Scope and stack

This repository contains the SAFE-OP PHP backend for read-only Driver Information search, detail and CSV export as a module within the existing company ERP system. It includes Microsoft token validation, ERP authentication integration, role authorization and server-side session components. Accident Report is out of SAFE-OP scope. Browser UI and MSAL integration belong to the frontend repository.

Established stack before separation (verify against composer.json and lock file): PHP ^8.1, local PHP CLI 8.4.27, Composer, MariaDB/ERP integration, firebase/php-jwt 7.2.2. Preserve existing dependencies and PHP ^8.1 compatibility; PHP 8.1 runtime execution has not yet been verified.

## Engineering workflow

- Communicate with the user in Thai; keep source code, identifiers and comments in English unless existing conventions differ.
- Act as a Senior Software Engineer and Technical Lead: investigate, plan, implement, debug and verify actual code, not merely suggest snippets.
- Before changes, inspect applicable AGENTS.md files, Git status, relevant source, non-secret configuration, dependency versions, integration contracts and potential side effects. Do not scan unrelated directories or dependency trees unnecessarily.
- Never assume a file, class, endpoint, schema or business rule exists. Distinguish verified facts, assumptions and recommendations. Investigation-only tasks must not modify files.
- Before significant implementation, explain the approach, affected files and risks. Ask when essential requirements are missing.
- Preserve existing architecture, conventions, functionality and compatibility. Keep changes modular, reusable and focused. Avoid duplicated logic, unrelated refactoring and unnecessary dependencies. Do not upgrade frameworks or silently change business rules.
- Do not modify the other repository as part of a local task. If a cross-repository contract change is needed, report the impact and obtain approval before changing it. Do not assume the other repository is accessible.

## Security and permissions

- Consider SQL injection, XSS, CSRF, broken access control, authentication, authorization, sensitive data exposure, file upload and session security as applicable.
- Never hardcode credentials or read, print, copy or expose secret values from actual .env files. Inspect .env.example and configuration code instead. Never log real tokens, private keys or sensitive company data.
- Use least privilege. Do not bypass sandbox or filesystem controls, elevate privileges, change production settings, deploy, delete files or perform destructive operations without approval. Investigate permission failures and report blockers.
- Ask before introducing significant dependencies. Never overwrite existing work without understanding it.

## Git and verification

- Check Git status before significant work; preserve tracked, staged and untracked user changes. Review the final diff and relevant untracked files.
- Never discard changes, force push or rewrite history without explicit approval (force push is prohibited). Do not commit unless requested; stage only approved files and review staged scope. Never commit .env, credentials, sensitive company data, generated caches or installed dependencies.
- Run relevant syntax checks, automated tests, integration checks and regression checks. Record actual commands, results and exit codes. Never claim unexecuted tests passed. Report blocked checks explicitly.
- After each task report: implementation summary, created and modified files, technical decisions, executed tests/results, limitations and suggested next steps.
- Correctness and safety take priority over speed: understand before modifying, plan significant changes, test and verify before reporting completion.

## Database engineering

- Inspect actual schemas and relationships before writing queries. Never invent table or column names. Use prepared statements, input validation, appropriate transaction boundaries, explicit columns where appropriate and suitable indexes.
- ERP employee data is read-only. The kpattgroup_admin ERP account is SELECT-only for driver retrieval. Never INSERT, UPDATE, DELETE or alter ERP data. Do not perform destructive SQL or production database operations without explicit authorization.
- Preserve existing Driver.php shared queries and driver search/get/export endpoints. The previously verified driver scope uses employee_mt, POSIT and RESIGN IS NULL (515 drivers at the time of verification, not a permanent expected count).

## API engineering

- Follow existing HTTP methods, status codes, response conventions and compatibility requirements. Validate input, handle exceptions safely and avoid exposing internal errors.
- Enforce authentication and authorization on the server. Inspect existing CORS, CSRF, session and middleware behavior before changing it. Do not assume current endpoints are already protected.
- Keep ERP transport, Microsoft validation, business logic and session orchestration separate. Preserve existing HTTP client behavior for unrelated callers.
- Test with synthetic tokens, mock ERP/JWKS transport and isolated fixtures by default. Do not contact live Microsoft/ERP endpoints or databases without approval. Run relevant PHP lint, regression tests and Composer platform checks.

## Microsoft 365 authentication

- Validate the signed Microsoft ID token on the backend before ERP authentication. Preserve Phase A issuer, audience, tenant, algorithm, time, header, JWKS and claim allowlist policies.
- Obtain VerifiedMicrosoftIdentity only from successful validator execution; its public constructor alone does not prove authenticity. Never trust frontend-supplied identity or roles.
- Consume and validate the pre-authentication nonce and implement replay prevention in the orchestration phase. Signed nonce extraction alone is not replay prevention.
- Keep ERP tokens server-side in securely managed sessions; never return them for browser LocalStorage. Preserve secure session rotation, cookie, expiry, logout and CSRF requirements. Do not invent role mappings; use approved company-defined authorization and deny unauthorized access.
- Preserve development-only bypass boundaries; never create fake ERP tokens or authenticated PHP sessions for bypass.
- ERP login was observed at POST /api/user/365login on the existing ERP. Observed request fields and raw JSON with application/x-www-form-urlencoded Content-Type are evidence of one successful browser request, not a verified server-to-server contract. Confirm required claims, transport, response/error behavior and authorization before live integration. Do not expand the verified claim allowlist without review.

## Development checkpoint (update when status changes)

- Project scope includes Driver Information search, detail, export, employee profile images and health-check PDFs. ERP employee data is strictly read-only. Accident Report APIs, permissions, workflows and schemas are outside scope; preserve any legacy files unless a separate cleanup checkpoint is approved.
  - Phase A, Phase B, Phase C.1, Phase C.2, the C.3 authorization policy, Phase 2 standalone ERP authentication API foundation and Phase 3 Driver Information authorization/file-access gates are implemented with known limitations. Preserve Microsoft ID token validation, trusted JWKS handling, ERP adapter, AuthSession and role policy components.
  - Local Microsoft Account Profile exchange, profile and logout endpoints remain behind `APP_ENV=local` and `ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true`; their profile-only session remains isolated and does not authenticate ERP operations. Local Driver Information APIs retain a loopback-only development bypass; Local files retain their Microsoft identity allowlist.
  - Local Vehicle Inspection requests may use a separate, backend-established Local Microsoft Profile session only when `APP_ENV=local`, Local Profile is enabled, and `REMOTE_ADDR` is loopback. The backend verifies the session tenant and re-resolves its email/object ID through the existing ERP account mapping, then checks the current ERP role for `vehicle.read` on every request. Loopback alone is not authentication; forwarding headers are not trusted. Production continues to require the standalone ERP session and eligibility policy.
  - The standalone Production ERP Authentication API uses the verified Microsoft tenant/object ID and read-only ERP identity lookup; it does not use the unverified ERP `/api/user/365login` contract. `STANDALONE_ERP_AUTH_ENABLED` defaults to false and `ERP_ACCOUNT_ELIGIBILITY_POLICY` defaults to `deny_all`. IT may explicitly select `mapped_user` only after accepting unique ERP identity mapping as eligibility; the verified schema has no account-status field. Login, profile restoration and protected requests use the same policy factory. Production remains disabled until IT approval and deployment configuration.
  - `config/authorization.php` grants `driver.read` to exact roles `Admin`, `AdminIT` and `Safety`, and `vehicle.read` to `Admin`, `AdminIT` and `Maintenance`. Production Search/Detail/Export and Employee File APIs revalidate identity, eligibility and role before accessing driver data; Vehicle Inspection uses its own read guard and the same trusted principal/eligibility infrastructure. `DRIVER_FILE_INTEGRATION_ENABLED` remains false by default; the upstream ERP file access security contract remains pending IT confirmation.
  - Next priority: obtain IT confirmation for account eligibility, Production origin and cookie/session topology, read-only identity lookup access, TEAMKPNSYSTEM redirect configuration, Linux/PHP target compatibility and upstream employee-file endpoint protection. Frontend Production credential/menu integration is implemented; preserve it unless a verified defect appears. Do not change Driver Support contracts.
  - Known limitations: PHP 8.1 and Linux runtime have not been verified. The 2026-12-02 Composer audit on local PHP 8.4.27 found no advisories; this does not replace a target-runtime audit. Production authentication remains disabled by default (`STANDALONE_ERP_AUTH_ENABLED=false`, `ERP_ACCOUNT_ELIGIBILITY_POLICY=deny_all`); `mapped_user` requires explicit IT approval because the verified users schema has no active-status field. Production upstream employee-file authentication/authorization remains unverified. Keep session storage and JWKS cache outside the public web root with restricted filesystem access. Git ignore rules do not replace HTTP or filesystem access controls.
- Do not reopen accepted authentication or transport phases without evidence of regression or a material defect. No production readiness approval has been granted.

## Repository Boundary

- Expected repository root: E:\ERP_backend
- This repository contains backend code only.
- Verify the Git repository root before modifying files.
- Do not modify E:\ERP_frontend or E:\safety-officer.
- Stop and report if the repository root is incorrect.
- Never discard existing uncommitted changes.

## Vehicle Inspection Database Access Policy

This policy applies to Vehicle Inspection and does not loosen the existing
SAFE-OP, Driver Support, or other ERP data access requirements.

### Existing ERP Master Databases — Read-only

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
