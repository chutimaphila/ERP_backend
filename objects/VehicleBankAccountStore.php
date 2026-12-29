<?php

declare(strict_types=1);

require_once __DIR__ . '/PaymentRequestInput.php';
require_once __DIR__ . '/PaymentRequestStore.php';
require_once __DIR__ . '/VehicleCustomerLookup.php';
require_once __DIR__ . '/VehicleInformationRepository.php';

/**
 * ข้อมูลผู้รับเงิน (เจ้าของรถ), docs/vehicle-bank-account-api.md: every vehicle with the bank account that receives its money.
 * Vehicles (kpattgroup_admin) and customer names (kpattgroup_mk) are only read; accounts and their history live in kpattgroup_account.
 */
final class VehicleBankAccountStore
{
    private const FIELDS = ['bank_name', 'account_name', 'account_number', 'branch_code'];
    /** Wider than the owner filter of Vehicle Information: the logistics company of the group counts too, in both stored spellings. */
    private const COMPANY_OWNERS = [
        VehicleInformationRepository::COMPANY_OWNER,
        'บริษัท กุ้งพัฒนา โลจิสติกส์ จำกัด',
        'บริษัท กุ้งพัฒนา โลจิสติกส์',
    ];
    private const VEHICLE_TABLE = 'kpattgroup_admin.vehicles_data';

    private PDO $db;
    private PDO $vehicleDb;
    private VehicleCustomerLookup $customers;

    public function __construct(PDO $accountDb, PDO $vehicleDb, PDO $customerDb)
    {
        $this->db = $accountDb;
        $this->vehicleDb = $vehicleDb;
        $this->customers = new VehicleCustomerLookup($customerDb);
    }

    /** @return list<array<string,mixed>> every vehicle, so a new one shows up by itself */
    public function vehicles(): array
    {
        $accounts = [];
        foreach ($this->db->query('SELECT * FROM vehicle_bank_accounts')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $accounts[(int) $row['vehicle_id']] = $row;
        }
        $documentKinds = [];
        $attachedAt = [];
        foreach ($this->db->query('SELECT vehicle_id, id_card_file, id_card_uploaded_at, bank_book_file, bank_book_uploaded_at FROM payee_documents')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $documentKinds[(int) $row['vehicle_id']] = array_keys(array_filter(['id_card' => $row['id_card_file'], 'bank_book' => $row['bank_book_file']]));
            $attachedAt[(int) $row['vehicle_id']] = max((string) $row['id_card_uploaded_at'], (string) $row['bank_book_uploaded_at']);
        }
        $customers = array_column($this->customers->uniqueCustomers(), null, 'CODE');
        // shortcut: no paging, the page filters in the browser; add paging if vehicles reach several thousands.
        $vehicles = $this->vehicleDb->query(
            'SELECT ID, VH_CODE, VH_TYPE, VH_REGIS_PLATE, VH_REGIS_PROVINCE, VH_GPS, M_CUSTOMER, OWNER_NAME FROM ' . self::VEHICLE_TABLE . ' ORDER BY VH_CODE, VH_REGIS_PLATE, ID'
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $vehicle) use ($accounts, $customers, $documentKinds, $attachedAt): array {
            $account = $accounts[(int) $vehicle['ID']] ?? null;
            $owner = self::blankToNull($vehicle['OWNER_NAME']);
            $customerCode = self::blankToNull($vehicle['M_CUSTOMER']);
            $customer = $customers[$customerCode ?? ''] ?? [];
            return [
                'vehicleId' => (int) $vehicle['ID'],
                'code' => self::blankToNull($vehicle['VH_CODE']),
                'type' => self::blankToNull($vehicle['VH_TYPE']),
                'plate' => self::blankToNull($vehicle['VH_REGIS_PLATE']),
                'province' => self::blankToNull($vehicle['VH_REGIS_PROVINCE']),
                'gps' => self::blankToNull($vehicle['VH_GPS']),
                'customerCode' => $customerCode,
                'customerShortName' => self::blankToNull($customer['SHORT_NAME'] ?? null),
                'customerFullName' => self::blankToNull($customer['FULL_NAME'] ?? null),
                'ownerName' => $owner,
                'companyOwned' => in_array($owner, self::COMPANY_OWNERS, true),
                'documentKinds' => $documentKinds[(int) $vehicle['ID']] ?? [],
                // the account or a document, whichever changed last
                'updatedAt' => max((string) ($account['updated_at'] ?? ''), $attachedAt[(int) $vehicle['ID']] ?? '') ?: null,
                'account' => $account === null ? null : [
                    'bankName' => $account['bank_name'],
                    'accountName' => $account['account_name'],
                    'accountNumber' => $account['account_number'],
                    'branchCode' => $account['branch_code'],
                    'updatedByName' => $account['updated_by_name'],
                    'updatedAt' => $account['updated_at'],
                    // the owner the account was saved for, only when the vehicle has another one now
                    'ownerChanged' => $account['owner_name'] !== $owner,
                    'savedOwnerName' => $account['owner_name'],
                ],
            ];
        }, $vehicles);
    }

    /**
     * Saving, even unchanged, confirms the account for the vehicle's current owner.
     * @param mixed $body { vehicleId, bankName, accountName, accountNumber, branchCode?, seen?: { ownerName, updatedAt } };
     *                    with `seen`, the owner and the account must still be the ones the user looked at
     */
    public function save($body, array $actor): void
    {
        $input = self::input($body);
        $vehicleId = $input['vehicle_id'];
        $statement = $this->vehicleDb->prepare('SELECT OWNER_NAME FROM ' . self::VEHICLE_TABLE . ' WHERE ID = ?');
        $statement->execute([$vehicleId]);
        $vehicle = $statement->fetch(PDO::FETCH_ASSOC);
        if ($vehicle === false) {
            throw new PaymentRequestNotFound('Vehicle not found.');
        }
        $owner = self::blankToNull($vehicle['OWNER_NAME']);

        $seen = $body['seen'] ?? null;
        $this->transaction(function () use ($input, $vehicleId, $owner, $actor, $seen): void {
            $before = $this->account($vehicleId);
            if (is_array($seen) && (($seen['ownerName'] ?? null) !== $owner || ($seen['updatedAt'] ?? null) !== ($before['updated_at'] ?? null))) {
                throw new PaymentRequestConflict('The owner or the account has changed since it was shown.');
            }
            $changes = self::changes($before, $input);
            if ($before !== null && $before['owner_name'] !== $owner) {
                $changes[] = ['field' => 'owner_name', 'before' => $before['owner_name'], 'after' => $owner];
            }
            if ($changes === []) {
                return;
            }
            $values = [$input['bank_name'], $input['account_name'], $input['account_number'], $input['branch_code'], $owner, $actor['id'], $actor['name'], self::now(), $vehicleId];
            $this->db->prepare($before === null
                ? 'INSERT INTO vehicle_bank_accounts (bank_name, account_name, account_number, branch_code, owner_name, updated_by_user_id, updated_by_name, updated_at, vehicle_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                : 'UPDATE vehicle_bank_accounts SET bank_name = ?, account_name = ?, account_number = ?, branch_code = ?, owner_name = ?, updated_by_user_id = ?, updated_by_name = ?, updated_at = ? WHERE vehicle_id = ?'
            )->execute($values);
            $this->writeLog($vehicleId, $before === null ? 'create' : 'update', $changes, $actor);
        });
    }

    public function delete(int $vehicleId, array $actor): void
    {
        $this->transaction(function () use ($vehicleId, $actor): void {
            $before = $this->account($vehicleId);
            if ($before === null) {
                throw new PaymentRequestNotFound('This vehicle has no bank account.');
            }
            $this->db->prepare('DELETE FROM vehicle_bank_accounts WHERE vehicle_id = ?')->execute([$vehicleId]);
            $this->writeLog($vehicleId, 'delete', self::changes($before, array_fill_keys(self::FIELDS, null)), $actor);
        });
    }

    /** @return list<array<string,mixed>> newest first */
    public function history(int $vehicleId): array
    {
        $statement = $this->db->prepare('SELECT * FROM vehicle_bank_account_logs WHERE vehicle_id = ? ORDER BY id DESC');
        $statement->execute([$vehicleId]);
        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'], 'action' => $row['action'], 'changes' => (array) json_decode($row['changes'], true),
                'actorName' => $row['actor_name'], 'createdAt' => $row['created_at'],
            ];
        }, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param mixed $body @return array<string,mixed> */
    private static function input($body): array
    {
        if (!is_array($body)) {
            throw new InvalidArgumentException('Invalid request body.');
        }
        $input = [
            'vehicle_id' => PaymentRequestInput::id($body['vehicleId'] ?? null, 'vehicleId'),
            'bank_name' => PaymentRequestInput::text($body['bankName'] ?? null, 'bankName', 100),
            'account_name' => PaymentRequestInput::text($body['accountName'] ?? null, 'accountName', 255),
            'account_number' => PaymentRequestInput::accountNumber($body['accountNumber'] ?? null),
            'branch_code' => PaymentRequestInput::branchCode($body['branchCode'] ?? null),
        ];
        foreach (self::FIELDS as $field) {
            if ($input[$field] === null && $field !== 'branch_code') {
                throw new InvalidArgumentException("{$field} is required.");
            }
        }
        return $input;
    }

    private function account(int $vehicleId): ?array
    {
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $statement = $this->db->prepare('SELECT * FROM vehicle_bank_accounts WHERE vehicle_id = ?' . $lock);
        $statement->execute([$vehicleId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<array{field:string, before:?string, after:?string}> */
    private static function changes(?array $before, array $after): array
    {
        $changes = [];
        foreach (self::FIELDS as $field) {
            if (($before[$field] ?? null) !== $after[$field]) {
                $changes[] = ['field' => $field, 'before' => $before[$field] ?? null, 'after' => $after[$field]];
            }
        }
        return $changes;
    }

    private function writeLog(int $vehicleId, string $action, array $changes, array $actor): void
    {
        $this->db->prepare(
            'INSERT INTO vehicle_bank_account_logs (vehicle_id, action, changes, actor_user_id, actor_name, created_at) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$vehicleId, $action, json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $actor['id'], $actor['name'], self::now()]);
    }

    private function transaction(callable $work): void
    {
        $this->db->beginTransaction();
        try {
            $work();
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    /** @param mixed $value */
    private static function blankToNull($value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s');
    }
}
