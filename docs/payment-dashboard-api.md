# Payment dashboard API (แดชบอร์ดผู้บริหาร, แท็บการเบิกเงิน)

Code: `payment-dashboard/*.php`, `objects/PaymentDashboardStore.php`. Schema: `database/migrations/20261227_payment_budget_schema.sql` (table `pr_budgets`, now in `kpattgroup_account`).

Reading needs `payment_dashboard.use` (Managing Director) or the `spending` duty of an Account user (docs/account-access-api.md); setting budgets needs `payment_budget.write` (Managing Director). AdminIT holds both only where `APP_ENV=local`, for testing (user decision 2026-12-27). POST needs Origin + CSRF.

| Route | Method | Input |
|---|---|---|
| `/api/payment-dashboard` | GET | `year` (Gregorian) |
| `/api/payment-dashboard/budgets` | POST JSON | `year`, `budgets[]` (`department`, `yearly`, `monthly` = 12 amounts) |

GET returns, for `year` and the year before it, `spending[]` (`year`, `month`, `department`, `expenseType`, `amount`); for `year` only, `budgets[]`; and `waiting[]` (requests in `reviewed`, which wait for the Managing Director, any year), `departments`, `today` (Bangkok) and `firstYear`. The page does the adding up.

- **Departments** are the roles, except that Admin and AdminHR count together as `HR&GA` (one budget) and AdminIT is `IT` (user decision 2026-12-27). A department can have several `spending` or `waiting` rows. Requests themselves keep the role, so who sees which request is unchanged.
- **Spending** is the amount the accountant paid (`paid_amount`, or the total for requests completed before that column existed), in the month the request was completed. Requests that are not `done` do not count.
- **Budgets** are yearly, monthly or both. Blank = not set. The API stores `0` as given, but the page saves and reads `0` as not set, and emptying a yearly budget there also clears that department's monthly ones (user decision 2026-12-27). A department without a yearly budget is measured against the sum of its monthly ones. The two are not forced to agree; the page warns when the months add up to more than the year.
- Saving replaces the year's budgets of each department in the body and leaves other departments alone. Only the last editor is kept.
- Requests made by AdminIT for testing count like any other.

Errors: 400 `INVALID_REQUEST`, 403 `PERMISSION_DENIED`, 503 `PAYMENT_REQUEST_UNAVAILABLE` (also when the migration has not been run).
