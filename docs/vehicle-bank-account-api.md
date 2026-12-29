# Vehicle bank account API (ข้อมูลผู้รับเงิน)

Code: `vehicle/bank-account*.php`, `objects/VehicleBankAccountStore.php`, `objects/PayeeDocumentStore.php`. Tables `vehicle_bank_accounts`, `vehicle_bank_account_logs` and `payee_documents` in `kpattgroup_account`.

Reading needs `payee.read` (Account, Managing Director, AdminIT), changing needs `payee.write` (Account; AdminIT only where `APP_ENV=local`). Vehicles are only read; these routes never write `vehicles_data`. POST needs Origin + CSRF.

| Route | Method | Input |
|---|---|---|
| `/api/vehicle/bank-accounts` | GET | none; `vehicles[]` = every vehicle, `account` null when not entered. `gps` and `customerCode`/`customerShortName`/`customerFullName` (company it runs for) are null when unknown; `companyOwned` = the owner is one of `VehicleBankAccountStore::COMPANY_OWNERS` (the transport and the logistics company); false without an owner |
| `/api/vehicle/bank-account/history` | GET | `vehicleId`; newest first |
| `/api/vehicle/bank-account/save` | POST JSON | `vehicleId`, `bankName`, `accountName`, `accountNumber` (6-20 digits), optional `branchCode` (up to 10 digits), optional `seen` { `ownerName`, `updatedAt` } |
| `/api/vehicle/bank-account/delete` | POST JSON | `vehicleId` |
| `/api/vehicle/bank-account/documents` | GET | `vehicleId`; the stored kinds |
| `/api/vehicle/bank-account/document` | GET | `vehicleId`, `kind`; private, no-store |
| `/api/vehicle/bank-account/documents/upload` | POST multipart | `vehicleId`, `kind` (`id_card`, `bank_book`), `file` |

- A new vehicle and its owner's name appear by themselves: the list is read from `vehicles_data` and joined in PHP by vehicle ID.
- `account.ownerChanged` is true when the vehicle's owner is no longer the one the account was saved for. Saving again, even unchanged, confirms the account. With `seen` (what the page showed; `updatedAt` null without an account) the save answers 409 `CONFLICT` when the owner or the account changed meanwhile.
- Documents (user decision 2026-12-29): the ID card copy and the bank book page, per vehicle. Reading needs `payee.document.read` (Account and AdminIT; **not** Managing Director), uploading needs `payee.document.write` (the same two roles, on every environment). Same folder and type rules as the payment request attachments; on disk `<unix time of upload>_idcard.<ext>` or `_bankbook.<ext>`, and `payee_documents.id_card_file` / `bank_book_file` hold that name in Base64 (files from before this change end in `_payment`). `documentKinds` in the vehicle list says which kinds a vehicle has, and `updatedAt` when its account or a document last changed (null = nothing entered). One row per vehicle (user decision 2026-12-29): a new file replaces the one of its kind and the old file is deleted from disk, as with driver documents. The user's own file name and the uploader are not kept (user decision); a download is named as on disk. Each kind keeps the owner's name and the time of the upload.
- Deleting a vehicle keeps its account and history here; restoring the vehicle keeps its ID, so the account comes back.
