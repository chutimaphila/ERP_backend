# Account access API (จัดการสิทธิ์พนักงาน, แท็บ Account)

Code: `op-access/account-*.php`, `objects/AccountDutyStore.php`, `objects/PaymentRequestStore.php`. Table `account_duties` in `kpattgroup_account`.

All routes need `op_access.manage` (Managing Director, AdminIT). POST needs Origin + CSRF.

| Duty | Gives |
|---|---|
| `review` | sees every submitted request; edits, passes on or returns the ones in `submitted` |
| `pay` | can be chosen to prepare a payment |
| `spending` | reads the spending dashboard of every department, without setting budgets |

A duty counts only while the user's role is `Account`. A user may hold several. `spending` reaches the browser as `payment_dashboard.use` in the profile, so it shows after the next profile load.

| Route | Method | Input |
|---|---|---|
| `/api/account-access/users` | GET | none; `users[]`: `userId`, `name`, `position`, `inDepartment`, `duties`, `openRequests` |
| `/api/account-access/user` | POST JSON | `userId`, `duties[]` (replaces them) |
| `/api/account-access/transfer` | POST JSON | `fromUserId`, `toUserId`; moves every request in `approved` or `processing`, returns `transferred` |

- Removing `pay` from someone with unpaid requests returns 409: transfer them first.
- Someone who left the Account department stays in the list (`inDepartment` false) while they hold unpaid requests.
- Each transferred request gets an `assign` line in its log. Changes of duties are not logged; a row keeps who granted it and when.

## Approvers per department (แท็บ ผู้ดูแลแผนก)

Table `pr_approvers`: one new row per change, the newest row of a department counts, the older ones are the history. The rules are in docs/payment-request-api.md.

| Route | Method | Input |
|---|---|---|
| `/api/account-access/approvers` | GET | none; `canEdit`, `directors[]`, `departments[]` (`heads`, `standInUserId`, `directorUserId`, `changedBy`, `changedAt`) |
| `/api/account-access/approver` | POST JSON | `department`, `standInUserId`, `directorUserId` (both a Managing Director; null = nobody chosen; `standInUserId` 0 = the department skips the head step); Managing Director only, otherwise 403 |

## Accounts (แท็บ ผู้ใช้งาน)

Code: `objects/UserAccountStore.php`. Changes `role` (department) and `posit` in `kpattgroup_user.users`, deletes accounts and restores them (user decision 2026-12-28). The legacy ERP signs in with the same table, so a change counts there too. Table `user_account_log` keeps every change; migration `20261228_user_account_log.sql`.

| Route | Method | Input |
|---|---|---|
| `/api/account-access/accounts` | GET | none; `roles[]`, `positions[]`, `users[]` (`userId`, `name`, `email`, `role`, `position`, `isSelf`, `openRequests`, `changedBy`, `changedAt`), `deleted[]` (`logId`, `name`, `email`, `role`, `position`, `deletedBy`, `deletedAt`) |
| `/api/account-access/previews` | GET | none; `previews[]` (`role`, `position`, `permissions[]`): every department and position held by a named account (Staff where nobody is yet), with the permissions of Production, for Role Preview (menus only). Duties of single Account users are left out |
| `/api/account-access/account` | POST JSON | `action` `update` (`userId`, `role`, `position`), `delete` (`userId`) or `restore` (`logId`) |

- Accounts without an email are left out (404): they are logins of the legacy ERP and cannot open the portal.
- Your own account: department and position may change (user decision 2026-12-29), deleting it is 403. Leaving a department or deleting returns 409 while the person holds unpaid requests, and for the last named Managing Director.
- Role and position are read on every request, so a change works at once; the menus follow at the next page load.
- A deleted account keeps its full row, password hash included, in `snapshot` until it is restored. Restore returns 409 when the ID or email is in use again.
