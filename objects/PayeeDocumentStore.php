<?php

declare(strict_types=1);

require_once __DIR__ . '/PaymentRequestInput.php';
require_once __DIR__ . '/PaymentRequestStore.php';

/**
 * The ID card copy and the bank book page of a vehicle's payee (docs/vehicle-bank-account-api.md):
 * one row per vehicle, one set of columns per kind. A new file replaces the old one, as with driver documents.
 */
final class PayeeDocumentStore
{
    /** kind (also the column prefix) => the suffix of the file name on disk */
    public const KINDS = ['id_card' => 'idcard', 'bank_book' => 'bankbook'];

    private PDO $db;
    private PDO $vehicleDb;

    public function __construct(PDO $accountDb, PDO $vehicleDb)
    {
        $this->db = $accountDb;
        $this->vehicleDb = $vehicleDb;
    }

    /** @return list<array<string,mixed>> the stored kinds only */
    public function documents(int $vehicleId): array
    {
        $row = $this->row($vehicleId) ?? [];
        $documents = [];
        foreach (array_keys(self::KINDS) as $kind) {
            if (isset($row["{$kind}_file"])) {
                $documents[] = [
                    'kind' => $kind, 'mimeType' => $row["{$kind}_mime_type"], 'ownerName' => $row["{$kind}_owner_name"],
                    'uploadedAt' => $row["{$kind}_uploaded_at"],
                ];
            }
        }
        return $documents;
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
        if (!is_string($kind) || !isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('kind must be id_card or bank_book.');
        }
        return $kind;
    }

    /**
     * @param string $kind one of KINDS, never raw input: it names the columns
     * @param array{name:string, mime:string, size:int} $stored
     * @return ?string the reference of the replaced file, for the caller to delete from disk
     */
    public function put(int $vehicleId, string $kind, ?string $owner, array $stored): ?string
    {
        $prefix = self::kind($kind);
        $this->db->beginTransaction();
        try {
            $row = $this->row($vehicleId, true);
            if ($row === null) {
                $this->db->prepare('INSERT INTO payee_documents (vehicle_id) VALUES (?)')->execute([$vehicleId]);
            }
            $this->db->prepare(
                "UPDATE payee_documents SET {$prefix}_file = ?, {$prefix}_mime_type = ?, {$prefix}_owner_name = ?, {$prefix}_uploaded_at = ? WHERE vehicle_id = ?"
            )->execute([
                $stored['name'], $stored['mime'], $owner,
                (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d H:i:s'), $vehicleId,
            ]);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
        return $row["{$prefix}_file"] ?? null;
    }

    /** @return array{stored_name:string, original_name:string, mime_type:string} original_name = the name on disk, for downloads */
    public function file(int $vehicleId, string $kind): array
    {
        $prefix = self::kind($kind);
        $row = $this->row($vehicleId);
        if (!isset($row["{$prefix}_file"])) {
            throw new PaymentRequestNotFound('Document not found.');
        }
        return ['stored_name' => $row["{$prefix}_file"], 'original_name' => (string) base64_decode($row["{$prefix}_file"], true), 'mime_type' => $row["{$prefix}_mime_type"]];
    }

    /** @return ?array<string,mixed> */
    private function row(int $vehicleId, bool $lock = false): ?array
    {
        $lock = $lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $statement = $this->db->prepare('SELECT * FROM payee_documents WHERE vehicle_id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$vehicleId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}
