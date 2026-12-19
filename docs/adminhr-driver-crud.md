# AdminHR driver lifecycle contract

The backend owns identity, permission checks, employee validation and archive writes. The frontend consumes effective permissions from the current profile and the server response envelope. Write routes use a dedicated driver write connection. Existing search and detail routes remain compatible.

| Operation | Route | Effective permission | Success |
| --- | --- | --- | --- |
| List | GET /api/driver/search | driver.read | 200, existing paginated result |
| Detail | GET /api/driver/get?code={CODE} | driver.read | 200, existing detail projection |
| Create | POST /api/driver/create | driver.create | 201, data.code |
| Update | PATCH /api/driver/update | driver.update | 200, data.code |
| Close employment | POST /api/driver/resign | driver.delete | 200, data.code |

Admin, AdminHR and AdminIT receive driver.create, driver.update, vehicle.create, vehicle.update and vehicle.delete (owner approved 2026-12-19). No role holds driver.delete yet and /api/driver/resign has no route. AdminIT also receives the read permissions for sensitive driver data, bank fields and vehicle documents. Revalidate the current backend session, role mapping, trusted Origin and CSRF header on every mutation. Accept JSON for all three operations and multipart for create with documents. Treat CODE and EMPLOYEE_CODE as strings and preserve leading zeros. Use CODE as the record locator. Existing sensitive-field and document permissions still govern read responses.

Create accepts {"fields":{...}}. Update accepts {"code":"synthetic-code","fields":{...}} and changes only supplied writable fields. Creation requires EMPLOYEE_TYPE, TITLE_NAME, FNAME, LNAME, DEPT, POSIT, BDATE, REGISTOR, IDENNO, TEL, ADDRESS, DISTRICTS, AMPHURES, PROVINCES and ZIPCODE. Updates accept the same fields except that EMPLOYEE_TYPE is immutable after allocation. POSIT must be Driver, Driver Subcontract, Driver Addon or Driver Standy. Optional fields include the English title and names, license number, type, issue location and issue/expiration dates, ID card expiration, health check date, bank details and M_CUSTOMER. All lengths follow the employee schema. Dates use YYYY-MM-DD. Omitted fields retain their values. Optional fields can be cleared with null.

Generate CODE as 32 lowercase hexadecimal characters from 16 random bytes. Allocate EMPLOYEE_CODE under a database advisory lock. For each existing EMPLOYEE_TYPE, preserve its unambiguous prefix and numeric padding and increment the highest suffix across active and archived employees (SUB626 becomes SUB627). Check the candidate against both tables across all types. Reject an unknown, ambiguous or exhausted series with 409. Clients cannot choose either identifier. Other systems issuing employee numbers concurrently must coordinate on the same allocator lock or use a shared uniqueness constraint. Reject unknown fields, document references and client-provided identity, role or authorization values.

Close employment accepts {"code":"synthetic-code"}. The UI requests confirmation. Lock exactly one active driver within the existing driver position scope, archive the complete record to kpattgroup_admin.employee_mt_resign, and remove it from the active dataset in one transaction. Check matching column names in both tables and copy every source column including ID and UDATE. Set RESIGN to the Bangkok calendar date. Verify both affected row counts. Roll back on failure. Repeating the request must never add a second archive row. An already absent active record returns 404. Search and detail continue to exclude resigned employees.

Return the existing status/message/data envelope. Use 400 for malformed requests, 401 for expired sessions, 403 for authorization or Origin/CSRF rejection, 404 for a missing active driver, 409 for conflicting writes or duplicate keys, 415 for an unsupported content type and 422 for invalid fields. Return 503 when the dedicated connection is unavailable and a generic 500 for storage failures. Do not echo employee data, SQL or credentials in errors. Refresh lists on success and keep entered values on recoverable failures.

## Backend provisioning

Configure ERP_WRITE_DB_HOST, ERP_WRITE_DB_PORT, ERP_WRITE_DB_USERNAME and ERP_WRITE_DB_PASSWORD plus ERP_WRITE_DB_NAME for the shared vehicle and driver write account on kpattgroup_admin. It needs SELECT, INSERT, UPDATE and DELETE on employee_mt and SELECT and INSERT on employee_mt_resign. Both tables must use InnoDB. Keep credentials on the server. The code and tests do not provision database users or change grants.

## Registration document uploads

POST /api/driver/create accepts multipart/form-data with fields (JSON object), documents (ordered JSON array of part names), and the named binary parts. The session and CSRF checks also apply to multipart. profile accepts JPEG. idcard, drivinglicense, healthcheckup and criminalrecord accept PDF or JPEG, up to 10 MiB per file. JSON-only creation still works. Set backend ERP_DOCUMENT_ROOT to the absolute legacy file directory containing employee/ and vehicles/. Each document subdirectory must exist and be writable by PHP. Verify that the web server blocks anonymous direct access before enabling writes under public_html. Configure multipart request limits for the intended number and size of attachments. Employee document reads retain the existing authorization and integration settings.
