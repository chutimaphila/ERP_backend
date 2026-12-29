<?php

declare(strict_types=1);

require_once __DIR__ . '/PaymentRequestInput.php';
require_once __DIR__ . '/PaymentRequestStore.php';

/**
 * ID card copies and bank book pages of payees, per vehicle (docs/vehicle-bank-account-api.md).
 * Nothing is changed or deleted: the newest of a kind counts, the older ones stay as evidence.
 */
final class PayeeDocumentStore
{
    public const KINDS = ['id_card', 'bank_book'];

    private PDO $db;
    private PDO $vehicleDb;

    public function __construct(PDO $accountDb, PDO $vehicleDb)
    {
        $this->db = $accountDb;
        $this->vehicleDb = $vehicleDb;
    }

    /** @return list<array<string,mixed>> newest first */
    public function documents(int $vehicleId): array
    {
        $statement = $this->db->prepare('SELECT * FROM payee_documents WHERE vehicle_id = ? ORDER BY id DESC');
        $statement->execute([$vehicleId]);
        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'], 'kind' => $row['kind'], 'name' => $row['original_name'], 'mimeType' => $row['mime_type'],
                'size' => (int) $row['size'], 'ownerName' => $row['owner_name'], 'uploadedByName' => $row['uploaded_by_name'], 'createdAt' => $row['created_at'],
            ];
        }, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The vehicle's owner now; throws for an unknown vehicle, so nothing is written to disk for it. */
    public function ownerOf(int $vehicleId): ?string
    {
        $statement = $this->vehicleDb->prepare('SELECT OWNER_NAME FROM kpattgroup_admin.vehicles_data WHERE ID = ?');
        $statement->execute([$vehicleId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new PaymentRequestNotFound('Vehicle not found.');
        }
        $owner = trim((string) $row['OWNER_NAME']);
        return $owner === '' ? null : $owner;
    }

    /** @param mixed $kind */
    public static function kind($kind): string
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind must be id_card or bank_book.');
        }
        return $kind;
    }

    /** @param array{name:string, mime:string, size:int} $stored */
    public function add(int $vehicleId, string $kind, ?string $owner, string $originalName, array $stored, array $actor): void
    {
        $this->db->prepare(
            'INSERT INTO payee_documents (vehicle_id, kind, owner_name, original_name, stored_name, mime_type, size, uploaded_by_user_id, uploaded_by_name, created_at) ' .
            'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $vehicleId, $kind, $owner, $originalName, $stored['name'], $stored['mime'], $stored['size'], $actor['id'], $actor['name'],
            (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s'),
        ]);
    }

    /** @return array{stored_name:string, original_name:string, mime_type:string} */
    public function file(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM payee_documents WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new PaymentRequestNotFound('Document not found.');
        }
        return $row;
    }
}
