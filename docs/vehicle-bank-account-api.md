# Vehicle bank account API (ข้อมูลผู้รับเงิน)

Code: `vehicle/bank-account*.php`, `objects/VehicleBankAccountStore.php`. Tables `vehicle_bank_accounts` and `vehicle_bank_account_logs` in `kpattgroup_account`.

Reading needs `payee.read` (Account, Managing Director), changing needs `payee.write` (Account). AdminIT holds both only where `APP_ENV=local`. Vehicles are only read; these routes never write `vehicles_data`. POST needs Origin + CSRF.

| Route | Method | Input |
|---|---|---|
| `/api/vehicle/bank-accounts` | GET | none; `vehicles[]` = every vehicle, `account` null when not entered. `gps` and `customerCode`/`customerShortName`/`customerFullName` (company it runs for) are null when unknown; `companyOwned` = the owner is one of `VehicleBankAccountStore::COMPANY_OWNERS` (the transport and the logistics company); false without an owner |
| `/api/vehicle/bank-account/history` | GET | `vehicleId`; newest first |
| `/api/vehicle/bank-account/save` | POST JSON | `vehicleId`, `bankName`, `accountName`, `accountNumber` (6-20 digits), optional `seen` { `ownerName`, `updatedAt` } |
| `/api/vehicle/bank-account/delete` | POST JSON | `vehicleId` |

- A new vehicle and its owner's name appear by themselves: the list is read from `vehicles_data` and joined in PHP by vehicle ID.
- `account.ownerChanged` is true when the vehicle's owner is no longer the one the account was saved for. Saving again, even unchanged, confirms the account. With `seen` (what the page showed; `updatedAt` null without an account) the save answers 409 `CONFLICT` when the owner or the account changed meanwhile.
- Deleting a vehicle keeps its account and history here; restoring the vehicle keeps its ID, so the account comes back.
