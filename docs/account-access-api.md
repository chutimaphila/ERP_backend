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
| `/api/account-access/approvers` | GET | none; `canEdit`, `directors[]`, `departments[]` (`heads`, `people`, `standInUserId`, `directorUserId`, `changedBy`, `changedAt`) |
| `/api/account-access/approver` | POST JSON | `department`, `standInUserId`, `directorUserId` (null = nobody chosen); Managing Director only, otherwise 403 |
