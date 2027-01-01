# Payment request API (ใบเบิกเงิน)

Code: `payment-request/*.php`, `objects/PaymentRequest*.php`. Schema: `database/migrations/20261227_payment_request_schema.sql` and `20261228_account_database.sql` (database `kpattgroup_account`, own account `ACCOUNT_DB_*`).

Every role in `config/authorization.php` holds `payment_request.use`. The store then narrows each request by actor. Department = `role` (user decision 2026-12-27), so Admin, AdminHR and AdminIT are three departments. POST needs Origin + CSRF.

## Status flow

`draft` → `waiting_head` (Staff only) → `submitted` → `reviewed` → `approved` → `done` (user decision 2026-12-28). Whoever the request waits for can send it to `returned` with a reason; the owner edits and submits again, and every step starts over. `processing` exists only on requests started before the `start` button was removed; it is treated like `approved`.

| Action | Who | From | To |
|---|---|---|---|
| `submit` (needs `signature`) | owner | draft, returned | waiting_head, or submitted when the head step is skipped |
| `head_approve` | department head | waiting_head | submitted |
| `review` (needs `signature`) | Account user with the `review` duty, own requests included | submitted | reviewed |
| `return` (needs `note`) | head / reviewer / Managing Director in charge / chosen accountant | waiting_head / submitted / reviewed / approved, processing | returned |
| `approve` (needs `accountantId`, `signature`) | Managing Director in charge, own requests included | reviewed | approved |
| `assign` (needs `accountantId`) | Managing Director in charge | approved, processing | unchanged |
| `complete` (needs `paidAmount`, `pvNo`) | chosen accountant | approved, processing | done |

**Head** (user decision 2026-12-28, `objects/PaymentApprovers.php`): the named users with the highest position in the department: General Manager, Manager, Assist Manager, Supervisor. Several people at that position: any of them. Accounts without a name do not count. The Managing Directors may add a stand-in per department, who is one of themselves. The step is skipped for anyone above Staff, in a department with only Staff and no stand-in, and in a department the Managing Director set to skip it (`stand_in_user_id` = 0, user decision 2026-12-29). A request already waiting for the head when that is set still needs the head. If the head leaves while a request waits, the Managing Director in charge takes over.

**Managing Director in charge**: chosen per department by the Managing Directors themselves (จัดการสิทธิ์พนักงาน > ผู้ดูแลแผนก, docs/account-access-api.md). Not chosen, or no longer a Managing Director: any of them. A change applies at once, also to requests already waiting. Admin and AdminHR are one department (HR&GA).

A head's return is logged as `head_return`, so the page can show it under the head.

**AdminIT plays every part only where `APP_ENV=local`**, and there its own requests always go through all five steps. In Production it is an ordinary user. The Managing Director is only offered Account users with the `pay` duty (docs/account-access-api.md).

`pvNo` is free text up to 50 characters. Its format is not known yet, so duplicates are accepted.

`paidAmount` is the amount transferred or paid: a decimal string above 0. It is stored, returned and logged.

**Withholding tax** (user decision 2026-12-29): `whtRate` on `complete` is a percent as a decimal string, "0" (default) to "99.99"; the page offers 1, 3, 5 or any other. The server calculates the tax on the whole total (half satang up). When `paidAmount` is not the total minus that tax, `note` is required (422). The accountant may pay another amount, for example because the tax is on the price before VAT; `wht_amount` is then the total minus `paidAmount`, so with a rate `paidAmount` may not exceed the total (400). The dashboard counts paid amount + withheld tax as spending.

**Signature** (user decision 2026-12-29): `submit`, `review` and `approve` need `signatureName` (typed under the signature, 1-300 characters) and `signature`, a PNG or JPEG data URI checked like docs/user-signature-api.md (422 without it, 400 when invalid). Each adds a row to `pr_signatures` (`part` = owner, reviewer or approver); a return starts a new round, where everyone signs again. `signatures` (`owner`, `reviewer`, `approver`, each null or `image`, `name`, `signedAt`) goes to everyone who can see the request; all are null while the owner edits, and null for steps done before this rule. The department head does not sign.

Otherwise `note` is optional, except on `return`. A stale action returns 409.

## Who sees and edits

| Actor | Sees | Edits |
|---|---|---|
| Owner | own requests | draft, returned |
| Account user with the `review` duty | every request that was submitted | no |
| Department head | what waits for them and what they approved or returned | no |
| Managing Director | every request that was submitted; acts only on departments they are in charge of | no |
| Chosen accountant | approved and later | no |
| Anyone else, also in the owner's department | nothing (404) | no |

- `dueDate` (วันที่ต้องทำจ่าย) belongs to the owner: today or later when submitting.
- Only the owner edits, and only a draft or a returned request; everyone else returns it with a reason (user decision 2026-12-28). `edit` entries in `pr_logs` are from before that rule.
- Everyone who can see a request sees its full account number.

## Endpoints

| Route | Method | Input |
|---|---|---|
| `/api/payment-requests` | GET | none; returns `viewer` (with its `duties`; `approves` = a Managing Director, whose approvals have their own page อนุมัติรายการเบิก) and `requests` (`todo` = waits for this user, `approvedByMe` = this user approved the current round, `submittedAt` = first submission, `completedAt` = when the accountant completed it) |
| `/api/payment-request/report` | GET | `period` (YYYY-MM-DD or YYYY-MM); what was completed in that day or month (`rows` with `withheld` and `amount` = paid, `total`, `totalWithheld`) and `signers`: one box per `part` (accountant, approver), the caller's own if they took part, otherwise whoever handled most of the rows (`requests` = how many). `isSelf` marks the caller's own box: the only one with the stored `signature` (null = none stored) and the only one the page shows and lets them sign; that signature stays in the exported file. Only Managing Directors and Account users with the `pay` duty (`viewer.canReport`); others 403 (user decision 2026-12-29) |
| `/api/payment-request` | GET | `id`; returns fields, `items`, `files`, log and `can` |
| `/api/payment-request/accountants` | GET | none; choices for `approve` and `assign` |
| `/api/payment-request/save` | POST JSON | form below; without `id` it creates a draft |
| `/api/payment-request/action` | POST JSON | `id`, `action`, `note`, `accountantId`, `paidAmount`, `whtRate`, `pvNo`, `signature`, `signatureName` |
| `/api/payment-request/files/upload` | POST multipart | `requestId`, `file` |
| `/api/payment-request/file` | GET | file `id`; private, no-store |

Form: `title`, `dueDate` (`YYYY-MM-DD`), `expenseType` (`vehicle`, `allowance`, `salary`, `bonus`, `internal`, `other` + `expenseTypeOther`), `payMethod` (`cash`, or `transfer` + `bankName`, `accountName`, `accountNumber` and the optional `branchCode`, up to 10 digits), `items[]` (`description`, `quantity`, `unitPrice`, `remark`), `removeFileIds[]`. Quantity and price are decimal strings. The server calculates every amount.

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

## Before Production (head step and PV number)

1. Back up `kpattgroup_account`, then run `20261228_payment_request_head_step.sql` once. It only adds columns, ENUM values and `pr_approvers`, so the running version keeps working.
2. Check that `role` and `posit` in the Production `users` table are right: they decide who the heads are.
3. Check that no unpaid request is assigned to an AdminIT user, and that someone holds the `review` and `pay` duties.
4. Upload the backend, then the frontend right after it.

## Before Production (tax, signature, branch codes, payee documents)

1. Back up `kpattgroup_account`, then run `20261229_payment_tax_signature_documents.sql` then `20261229_signature_name.sql`, then `20261229_signature_parts.sql`, then `20261229_wht_rate_decimal.sql`, once each. They only add columns and tables, so the running version keeps working. The new code does not work without them.
2. Upload the backend, then the frontend right after it: the old page cannot send, check or approve a request on the new backend (no signature).
