# Payment request API (ใบเบิกเงิน)

Code: `payment-request/*.php`, `objects/PaymentRequest*.php`. Schema: `database/migrations/20261227_payment_request_schema.sql` (database `kpattgroup_payment`).

Every role in `config/authorization.php` holds `payment_request.use`. The store then narrows each request by actor. Department = `role` (user decision 2026-12-27), so Admin, AdminHR and AdminIT are three departments. POST needs Origin + CSRF.

## Status flow

`draft` → `submitted` → `approved` → `processing` → `done`. The approver can send `submitted` to `returned`; the owner edits and submits again.

| Action | Who | From | To |
|---|---|---|---|
| `submit` | owner | draft, returned | submitted |
| `return` | Managing Director | submitted | returned |
| `approve` (needs `accountantId`) | Managing Director, own requests included | submitted | approved |
| `start` | chosen accountant | approved | processing |
| `complete` (needs `paidAmount`) | chosen accountant | approved, processing | done |

**AdminIT plays every part** (user decision 2026-12-27, for testing): it approves and returns like the Managing Director, and an AdminIT approver may choose an AdminIT user as accountant. The Managing Director is only offered Account users. This is active in every environment; to remove it, drop `TEST_ROLE` from `PaymentRequestStore.php` and the AdminIT tabs from the frontend.

`paidAmount` is the amount transferred or paid: a decimal string above 0. It may differ from the total, but then `note` is required (422). It is stored, returned and logged.

Otherwise `note` is optional on every action. A stale action returns 409.

## Who sees and edits

| Actor | Sees | Edits |
|---|---|---|
| Owner | own requests | draft, returned |
| Same role | requests that were submitted | no |
| Managing Director, AdminIT | every request that was submitted | no |
| Chosen accountant | approved and later | approved, processing (amounts included) |
| Other Account users | approved and later | no |

- An accountant's edit writes the old and new values to `pr_logs`. Everyone who can see the request sees that log.
- The full account number goes only to the owner, Managing Director, AdminIT and the chosen accountant. Others get `xxxxxx` + the last 4 digits, in the log too.

## Endpoints

| Route | Method | Input |
|---|---|---|
| `/api/payment-requests` | GET | none; returns `viewer` and `requests` (`submittedAt` = first submission, `completedAt` = when the accountant completed it) |
| `/api/payment-request` | GET | `id`; returns fields, `items`, `files`, log and `can` |
| `/api/payment-request/accountants` | GET | none; choices for the approver |
| `/api/payment-request/save` | POST JSON | form below; without `id` it creates a draft |
| `/api/payment-request/action` | POST JSON | `id`, `action`, `note`, `accountantId`, `paidAmount` |
| `/api/payment-request/files/upload` | POST multipart | `requestId`, `file` |
| `/api/payment-request/file` | GET | file `id`; private, no-store |

Form: `title`, `expenseType` (`vehicle`, `allowance`, `salary`, `bonus`, `internal`, `other` + `expenseTypeOther`), `payMethod` (`cash`, or `transfer` + `bankName`, `accountName`, `accountNumber`), `items[]` (`description`, `quantity`, `unitPrice`, `remark`), `removeFileIds[]`. Quantity and price are decimal strings. The server calculates every amount.

A draft may be incomplete. Submitting needs all required fields, one item with an amount and **at least one attachment**, otherwise 422.

Errors: 400 `INVALID_REQUEST`, 403 `NOT_ALLOWED`, 404 `NOT_FOUND` (also when the actor may not see it), 409 `CONFLICT`, 422 `INCOMPLETE`, 503 `PAYMENT_REQUEST_UNAVAILABLE`.

## Files

PDF, JPEG or PNG up to 10 MB; the type comes from the bytes, not the name. They are stored in `PAYMENT_REQUEST_FILE_PATH`, a private folder outside the web root, as `<unix time of upload>_payment.<ext>`; `pr_files.stored_name` holds that name in Base64, like the driver documents. `original_name` keeps the user's own file name for display. A file removed after the first submission is hidden but kept on disk.

## Before Production (not done)

1. Run the migration and grant the application database user access to `kpattgroup_payment`.
2. Create the private folder and set `PAYMENT_REQUEST_FILE_PATH`.
3. Check that PHP `upload_max_filesize` and `post_max_size` allow 10 MB files.
4. Deploy the backend before the frontend.
