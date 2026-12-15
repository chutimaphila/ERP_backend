<?php

declare(strict_types=1);

require_once __DIR__ . '/VerifiedMicrosoftIdentity.php';
require_once __DIR__ . '/ErpUserPrincipal.php';

/** Read-only account profile lookup. Caller must pass claims from successful token validation. */
final class AccountProfileLookup
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    /** @return array{fullname:?string, role:string, posit:string} */
    public function findForVerifiedIdentity(VerifiedMicrosoftIdentity $identity): array
    {
        return $this->findForTrustedIdentity($identity->email(), $identity->objectId());
    }

    /**
     * Resolve a Production ERP account using only a validator-produced tenant
     * and object ID. This intentionally does not fall back to email. The
     * verified schema has no account-status column, so this lookup proves
     * identity mapping only; Production eligibility remains a separate IT policy.
     */
    public function findForVerifiedProductionIdentity(
        VerifiedMicrosoftIdentity $identity,
        string $trustedTenantId
    ): ErpUserPrincipal {
        $tenantId = strtolower(trim($trustedTenantId));
        $identityTenantId = strtolower(trim($identity->tenantId()));
        $objectId = strtolower(trim($identity->objectId()));

        if (!self::isGuid($tenantId) || !hash_equals($tenantId, $identityTenantId)) {
            throw new AccountProfileIdentityMismatchException('Account identity tenant does not match.');
        }
        if (!self::isGuid($objectId)) {
            throw new InvalidArgumentException('Verified identity does not contain a usable object identifier.');
        }

        return $this->findForStandaloneSessionIdentity($tenantId, $objectId, $identity->email());
    }

    /** Resolve a profile refresh using identity identifiers from a validated server session. */
    public function findForStandaloneSessionIdentity(string $tenantId, string $objectId, ?string $verifiedEmail = null): ErpUserPrincipal
    {
        $tenantId = strtolower(trim($tenantId));
        $objectId = strtolower(trim($objectId));
        if (!self::isGuid($tenantId) || !self::isGuid($objectId)) {
            throw new InvalidArgumentException('Standalone session identity is invalid.');
        }
        try {
            $statement = $this->connection->prepare(
                'SELECT ID, fullname, role, posit ' .
                'FROM users WHERE LOWER(TRIM(m365_oid)) = :oid LIMIT 2'
            );
            $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
            $statement->execute();
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $compatException) {
            throw new AccountProfileLookupException('Unable to retrieve ERP identity.');
        }

        if (count($rows) === 0) {
            throw new AccountProfileNotFoundException('ERP identity mapping not found.');
        }
        if (count($rows) !== 1) {
            throw new AccountProfileAmbiguousException('ERP identity mapping is ambiguous.');
        }

        $row = $rows[0];
        $userId = $row['ID'] ?? null;
        if (
            (!is_int($userId) && (!is_string($userId) || !ctype_digit($userId))) ||
            (int) $userId < 1 ||
            !is_string($row['role'] ?? null) || trim($row['role']) === '' ||
            (($row['fullname'] ?? null) !== null && !is_string($row['fullname'])) ||
            (($row['posit'] ?? null) !== null && !is_string($row['posit']))
        ) {
            throw new AccountProfileDataInvalidException('ERP identity data is invalid.');
        }

        return new ErpUserPrincipal(
            (string) $userId,
            $row['role'],
            $tenantId,
            $objectId,
            $row['fullname'] ?? null,
            $row['posit'] ?? null,
            $verifiedEmail
        );
    }

    /** Resolve an ERP email only for signature persistence, using a unique trusted Object ID mapping. */
    public function findSignaturePersistenceEmailByObjectId(string $objectId): string
    {
        $objectId = strtolower(trim($objectId));
        if (!self::isGuid($objectId)) {
            throw new InvalidArgumentException('Signature persistence Object ID is invalid.');
        }

        try {
            $statement = $this->connection->prepare(
                'SELECT email FROM users WHERE LOWER(TRIM(m365_oid)) = :oid LIMIT 2'
            );
            $statement->bindValue(':oid', $objectId, PDO::PARAM_STR);
            $statement->execute();
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $compatException) {
            throw new AccountProfileLookupException('Unable to retrieve signature persistence email.');
        }

        if (count($rows) === 0) {
            throw new AccountProfileNotFoundException('ERP identity mapping not found.');
        }
        if (count($rows) !== 1) {
            throw new AccountProfileAmbiguousException('ERP identity mapping is ambiguous.');
        }

        $email = $rows[0]['email'] ?? null;
        if (!is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false || mb_strlen(trim($email), 'UTF-8') > 200) {
            throw new AccountProfileDataInvalidException('ERP signature persistence email is invalid.');
        }

        return trim($email);
    }
    /** Trusted values must come from a validated token or authenticated ERP session. */
    public function findForTrustedIdentity(?string $email, string $oid): array
    {
        if (!is_string($email) || trim($email) === '' || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Verified identity does not contain a usable email claim.');
        }
        $oid = trim($oid);
        if ($oid === '') {
            throw new InvalidArgumentException('Verified identity does not contain an object identifier.');
        }

        try {
            $statement = $this->connection->prepare(
                'SELECT fullname, role, posit, m365_oid ' .
                'FROM users WHERE LOWER(TRIM(email)) = :email LIMIT 2'
            );
            $statement->bindValue(':email', strtolower(trim($email)), PDO::PARAM_STR);
            $statement->execute();
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $compatException) {
            throw new AccountProfileLookupException('Unable to retrieve account profile.');
        }

        if (count($rows) === 0) {
            throw new AccountProfileNotFoundException('Account profile not found.');
        }
        if (count($rows) !== 1) {
            throw new AccountProfileAmbiguousException('Account profile mapping is ambiguous.');
        }

        $row = $rows[0];
        $storedOid = $row['m365_oid'] ?? null;
        if (
            $storedOid !== null &&
            (!is_string($storedOid) || (trim($storedOid) !== '' && strtolower(trim($storedOid)) !== strtolower($oid)))
        ) {
            throw new AccountProfileIdentityMismatchException('Account profile identity does not match.');
        }
        if (
            !is_string($row['role'] ?? null) ||
            !is_string($row['posit'] ?? null) ||
            (($row['fullname'] ?? null) !== null && !is_string($row['fullname']))
        ) {
            throw new AccountProfileLookupException('Account profile data is invalid.');
        }

        return [
            'fullname' => $row['fullname'] ?? null,
            'role' => (string) $row['role'],
            'posit' => (string) $row['posit'],
        ];
    }

    private static function isGuid(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\z/i', $value) === 1;
    }
}

class AccountProfileLookupException extends RuntimeException {}
final class AccountProfileNotFoundException extends AccountProfileLookupException {}
final class AccountProfileAmbiguousException extends AccountProfileLookupException {}
final class AccountProfileIdentityMismatchException extends AccountProfileLookupException {}
final class AccountProfileDataInvalidException extends AccountProfileLookupException {}
