# Production deployment branch strategy

## Production source of truth

The `main` branch is the exclusive production deployment branch for both repositories:

- `E:\ERP_frontend`
- `E:\ERP_backend`

All deployment preparation and implementation must use feature branches. Do not develop deployment changes directly on `main`.

## Review and release flow

1. Create a focused feature branch for the deployment work.
2. Keep the branch limited to approved deployment scope. Do not include unrelated features or unfinished modules.
3. Complete code review, regression tests, and production compatibility verification before proposing the merge.
4. Obtain explicit project-owner approval before merging approved changes into `main`.
5. Generate final production deployment artifacts only from the approved `main` revision.
6. Obtain explicit approval before committing, pushing, or deploying. A feature branch, passing tests, or a completed review does not grant that approval.

Preserve the existing `v1.0.0-rc.2` tags. Do not move, recreate, or overwrite them.

## Confirmed deployment architecture

- Frontend: `https://kpattgroup.com/new-erp/`
- Backend API: `https://kpattgroup.com/new-erp/api/`
- Existing ERP: `https://kpattgroup.com/`
- Existing ERP API: `https://kpattgroup.com/api/`
- Existing KPATT API: `https://kpattgroup.com/api_kpatt/`

Use the same origin only. Do not create a subdomain. Preserve the existing ERP routes and do not overwrite the production ERP. Keep Backend source, credentials, and private runtime files outside the public web root.

The public Backend path is a confirmed target, but its server mapping remains a separate implementation and IT verification task. Preserve the internal `/api/...` route contract, prevent the SPA fallback from intercepting API requests, and confirm the actual DirectAdmin web-server behavior before writing production routing rules.
