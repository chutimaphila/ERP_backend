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

- Project scope is limited to Driver Information search, detail and CSV export. ERP employee data is strictly read-only. Accident Report APIs, permissions, workflows and schemas are outside scope; preserve any legacy files unless a separate cleanup checkpoint is approved.
- Phase A, Phase B, Phase C.1, Phase C.2 and the C.3 authorization policy work are accepted with known limitations. Preserve Microsoft ID token validation, trusted JWKS handling, ERP adapter, AuthSession and role policy components.
- Microsoft 365 sign-in is primarily for local development and testing. Production SAFE-OP authentication and trusted user context will integrate through the existing ERP architecture, subject to IT confirmation. Do not assume shared app registrations, shared PHP sessions or another session mechanism; do not trust frontend-supplied identity or roles.
- Safety is the intended authorized ERP role, with `safeop.login`, `driver.search`, `driver.read` and `driver.export`. ERP role availability, canonical spelling and production permission mapping remain pending IT confirmation. `config/authorization.php` must remain empty until approval, so current production policy denies every role by default.
- Standalone authentication orchestration, a SAFE-OP login controller and expanded session lifecycle are on hold. Do not execute C.4 through C.6 until the existing ERP integration requirements are confirmed.
- Local-only Microsoft Account Profile exchange, profile and logout endpoints are implemented behind `APP_ENV=local` and `ACCOUNT_PROFILE_LOCAL_M365_ENABLED=true`. This profile-only session does not authenticate ERP operations; production continues to use the existing ERP account profile mechanism.
- Next priority: review and complete local Microsoft 365 frontend login, then confirm the production ERP integration contract with IT before resuming backend orchestration.
- Known limitations: PHP 8.1 and Linux runtime have not been verified; the latest Composer advisory audit was blocked by Packagist connectivity; production role mapping and ERP authentication/session integration remain unconfirmed. Keep JWKS cache outside the public web root with restricted filesystem access. Git ignore rules do not replace HTTP or filesystem access controls.
- Do not reopen accepted authentication or transport phases without evidence of regression or a material defect. No production readiness approval has been granted.

## Repository Boundary

- Expected repository root: E:\ERP_backend
- This repository contains backend code only.
- Verify the Git repository root before modifying files.
- Do not modify E:\ERP_frontend or E:\safety-officer.
- Stop and report if the repository root is incorrect.
- Never discard existing uncommitted changes.
