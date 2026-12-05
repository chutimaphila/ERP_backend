<?php

declare(strict_types=1);

/** Database access for a user's single signature, owned only by verified Microsoft OID. */
final class UserSignatureRepository
{
    public function __construct(private PDO $connection)
    {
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

    public function deleteByObjectId(string $objectId): void
    {
        $statement = $this->connection->prepare('DELETE FROM user_signatures WHERE m365_oid = :oid');
        $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
        $statement->execute();
    }
}
