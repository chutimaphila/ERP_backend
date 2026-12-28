# Payment request API (ใบเบิกเงิน)

Code: `payment-request/*.php`, `objects/PaymentRequest*.php`. Schema: `database/migrations/20261227_payment_request_schema.sql` and `20261228_account_database.sql` (database `kpattgroup_account`, own account `ACCOUNT_DB_*`).

Every role in `config/authorization.php` holds `payment_request.use`. The store then narrows each request by actor. Department = `role` (user decision 2026-12-27), so Admin, AdminHR and AdminIT are three departments. POST needs Origin + CSRF.

## Status flow

`draft` → `submitted` → `reviewed` → `approved` → `processing` → `done`. The reviewer (from `submitted`) or the approver (from `reviewed`) can send it to `returned`; the owner edits and submits again, and it is reviewed again.

| Action | Who | From | To |
|---|---|---|---|
| `submit` | owner | draft, returned | submitted |
| `review` | Account user with the `review` duty, own requests included | submitted | reviewed |
| `return` | reviewer / Managing Director | submitted / reviewed | returned |
| `approve` (needs `accountantId`) | Managing Director, own requests included | reviewed | approved |
| `assign` (needs `accountantId`) | Managing Director | approved, processing | unchanged |
| `start` | chosen accountant | approved | processing |
| `complete` (needs `paidAmount`) | chosen accountant | approved, processing | done |

**AdminIT plays every part** (user decision 2026-12-27, for testing): it reviews, approves and returns, and an AdminIT approver may choose an AdminIT user as accountant. The Managing Director is only offered Account users with the `pay` duty (docs/account-access-api.md). This is active in every environment; to remove it, drop `TEST_ROLE` from `PaymentRequestStore.php` and the AdminIT tabs from the frontend.

`paidAmount` is the amount transferred or paid: a decimal string above 0. It may differ from the total, but then `note` is required (422). It is stored, returned and logged.

Otherwise `note` is optional on every action. A stale action returns 409.

## Who sees and edits

| Actor | Sees | Edits |
|---|---|---|
| Owner | own requests | draft, returned |
| Account user with the `review` duty | every request that was submitted | submitted |
| Managing Director, AdminIT | every request that was submitted | no |
| Chosen accountant | approved and later | approved, processing (amounts included) |
| Anyone else, also in the owner's department | nothing (404) | no |

- `dueDate` (วันที่ต้องทำจ่าย) belongs to the owner: today or later when submitting, and ignored in a reviewer's or accountant's save (user decision 2026-12-28).
- A reviewer's or accountant's edit writes the old and new values to `pr_logs`. Everyone who can see the request sees that log.
- Everyone who can see a request sees its full account number.

## Endpoints

| Route | Method | Input |
|---|---|---|
| `/api/payment-requests` | GET | none; returns `viewer` (with its `duties`) and `requests` (`submittedAt` = first submission, `completedAt` = when the accountant completed it) |
| `/api/payment-request` | GET | `id`; returns fields, `items`, `files`, log and `can` |
| `/api/payment-request/accountants` | GET | none; choices for `approve` and `assign` |
| `/api/payment-request/save` | POST JSON | form below; without `id` it creates a draft |
| `/api/payment-request/action` | POST JSON | `id`, `action`, `note`, `accountantId`, `paidAmount` |
| `/api/payment-request/files/upload` | POST multipart | `requestId`, `file` |
| `/api/payment-request/file` | GET | file `id`; private, no-store |

Form: `title`, `dueDate` (`YYYY-MM-DD`), `expenseType` (`vehicle`, `allowance`, `salary`, `bonus`, `internal`, `other` + `expenseTypeOther`), `payMethod` (`cash`, or `transfer` + `bankName`, `accountName`, `accountNumber`), `items[]` (`description`, `quantity`, `unitPrice`, `remark`), `removeFileIds[]`. Quantity and price are decimal strings. The server calculates every amount.

A draft may be incomplete. Submitting needs all required fields, one item with an amount and **at least one attachment**, otherwise 422.

Errors: 400 `INVALID_REQUEST`, 403 `NOT_ALLOWED`, 404 `NOT_FOUND` (also when the actor may not see it), 409 `CONFLICT`, 422 `INCOMPLETE`, 503 `PAYMENT_REQUEST_UNAVAILABLE`.

## Files

PDF, JPEG or PNG up to 10 MB; the type comes from the bytes, not the name. They are stored in `PAYMENT_REQUEST_FILE_PATH`, a private folder outside the web root, as `<unix time of upload>_payment.<ext>`; `pr_files.stored_name` holds that name in Base64, like the driver documents. `original_name` keeps the user's own file name for display. A file removed after the first submission is hidden but kept on disk.

## Before Production (release of 2026-12-28)

1. Create the database user, then back up `kpattgroup_payment` and run `20261228_account_database.sql`.
2. Grant that user SELECT, INSERT, UPDATE and DELETE on `kpattgroup_account` only, and set `ACCOUNT_DB_USERNAME` / `ACCOUNT_DB_PASSWORD`.
3. Deploy the backend right after the migration (the old code stops working when the tables move), then the frontend.
4. The Managing Director gives out duties in จัดการสิทธิ์พนักงาน. Without a reviewer, submitted requests wait.
5. Drop the empty `kpattgroup_payment` and the grants of `DB_USERNAME` on it.
