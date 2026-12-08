<?php

declare(strict_types=1);

/** Database access for a user's single signature, owned only by verified Microsoft OID. */
final class UserSignatureRepository
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function findByObjectId(string $objectId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT email, m365_oid, signature_name, signature_image, mime_type, CDATE, UDATE ' .
            'FROM user_signatures WHERE m365_oid = :oid LIMIT 1'
        );
        $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function upsert(string $email, string $objectId, string $name, string $image, string $mimeType): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO user_signatures (email, m365_oid, signature_name, signature_image, mime_type) ' .
            'VALUES (:email, :oid, :name, :image, :mime) ' .
            'ON DUPLICATE KEY UPDATE email = VALUES(email), signature_name = VALUES(signature_name), ' .
            'signature_image = VALUES(signature_image), mime_type = VALUES(mime_type), UDATE = CURRENT_TIMESTAMP'
        );
        $statement->bindValue(':email', $email, PDO::PARAM_STR);
        $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->bindValue(':name', $name, PDO::PARAM_STR);
        $statement->bindValue(':image', $image, PDO::PARAM_LOB);
        $statement->bindValue(':mime', $mimeType, PDO::PARAM_STR);
        $statement->execute();
    }

    public function findFileMetadataByObjectId(string $objectId): ?array
    {
        $statement = $this->connection->prepare('SELECT signature_filename, file_size FROM user_signatures WHERE m365_oid = :oid LIMIT 1');
        $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function findStorageModeByObjectId(string $objectId): ?string
    {
        $statement = $this->connection->prepare('SELECT signature_storage_mode FROM user_signatures WHERE m365_oid = :oid LIMIT 1');
        $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->execute();
        $mode = $statement->fetchColumn();
        return is_string($mode) ? $mode : null;
    }

    public function begin(): void { $this->connection->beginTransaction(); }
    public function commit(): void { $this->connection->commit(); }
    public function rollback(): void { if ($this->connection->inTransaction()) $this->connection->rollBack(); }

    public function isFilenameReferenced(string $filename): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM user_signatures WHERE signature_filename = :filename LIMIT 1');
        $statement->bindValue(':filename', $filename, PDO::PARAM_STR); $statement->execute();
        return $statement->fetchColumn() !== false;
    }

    public function upsertDual(string $email, string $objectId, string $name, string $image, string $mimeType, string $filename): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO user_signatures (email, m365_oid, signature_name, signature_image, signature_filename, file_size, mime_type, signature_storage_mode) ' .
            'VALUES (:email, :oid, :name, :image, :filename, :size, :mime, \'dual\') ' .
            'ON DUPLICATE KEY UPDATE email = VALUES(email), signature_name = VALUES(signature_name), ' .
            'signature_image = VALUES(signature_image), signature_filename = VALUES(signature_filename), ' .
            'file_size = VALUES(file_size), mime_type = VALUES(mime_type), signature_storage_mode = \'dual\', UDATE = CURRENT_TIMESTAMP'
        );
        $statement->bindValue(':email', $email, PDO::PARAM_STR); $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->bindValue(':name', $name, PDO::PARAM_STR); $statement->bindValue(':image', $image, PDO::PARAM_LOB);
        $statement->bindValue(':filename', $filename, PDO::PARAM_STR); $statement->bindValue(':size', strlen($image), PDO::PARAM_INT);
        $statement->bindValue(':mime', $mimeType, PDO::PARAM_STR); $statement->execute();
    }

    public function upsertFileOnly(string $email, string $objectId, string $name, string $mimeType, string $filename, int $size): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO user_signatures (email, m365_oid, signature_name, signature_image, signature_filename, file_size, mime_type, signature_storage_mode) ' .
            'VALUES (:email, :oid, :name, NULL, :filename, :size, :mime, \'file_only\') ' .
            'ON DUPLICATE KEY UPDATE email = VALUES(email), signature_name = VALUES(signature_name), ' .
            'signature_image = NULL, signature_filename = VALUES(signature_filename), file_size = VALUES(file_size), ' .
            'mime_type = VALUES(mime_type), signature_storage_mode = \'file_only\', UDATE = CURRENT_TIMESTAMP'
        );
        $statement->bindValue(':email', $email, PDO::PARAM_STR);
        $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->bindValue(':name', $name, PDO::PARAM_STR);
        $statement->bindValue(':filename', $filename, PDO::PARAM_STR);
        $statement->bindValue(':size', $size, PDO::PARAM_INT);
        $statement->bindValue(':mime', $mimeType, PDO::PARAM_STR);
        $statement->execute();
    }

    public function deleteByObjectId(string $objectId): void
    {
        $statement = $this->connection->prepare('DELETE FROM user_signatures WHERE m365_oid = :oid');
        $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->execute();
    }
}
