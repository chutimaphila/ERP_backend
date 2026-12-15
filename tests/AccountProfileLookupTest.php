<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../objects/AccountProfileLookup.php';

function accountProfileAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class AccountProfileFixtureStatement extends PDOStatement
{
    public array $bindings = [];
    public bool $executed = false;
    private $connection;
    public function __construct(AccountProfileFixturePdo $connection) { $this->connection = $connection; }
    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $this->executed = true;
        $this->connection->lastStatement = $this;
        if ($this->connection->failure) throw new PDOException('synthetic database secret');
        return true;
    }
    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, $className = null, $constructorArguments = null, ...$args)
    {
        return $this->connection->rows;
    }
}

final class AccountProfileFixturePdo extends PDO
{
    public ?AccountProfileFixtureStatement $lastStatement = null;
    public array $rows;
    public bool $failure;
    public function __construct(array $rows = [], bool $failure = false) { $this->rows = $rows; $this->failure = $failure; }
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $this->query = $query;
        return new AccountProfileFixtureStatement($this);
    }
    public string $query = '';
}

function identityForProfile(?string $email = '  User@Example.Test  ', string $oid = 'OBJECT-1'): VerifiedMicrosoftIdentity
{
    $claims = [
        'iss' => 'https://issuer.invalid/tenant/v2.0', 'aud' => 'synthetic-client',
        'tid' => 'synthetic-tenant', 'oid' => $oid,
        'preferred_username' => 'different-alias@example.test',
    ];
    if ($email !== null) $claims['email'] = $email;
    return new VerifiedMicrosoftIdentity($claims);
}

function productionIdentityForLookup(
    string $tenant = '11111111-2222-4333-8444-555555555555',
    string $oid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
    ?string $email = 'first@example.test'
): VerifiedMicrosoftIdentity {
    $claims = [
        'iss' => 'https://issuer.invalid/tenant/v2.0', 'aud' => 'synthetic-client',
        'tid' => $tenant, 'oid' => $oid,
        'preferred_username' => 'unrelated-alias@example.test',
    ];
    if ($email !== null) $claims['email'] = $email;
    return new VerifiedMicrosoftIdentity($claims);
}

$db = new AccountProfileFixturePdo([[
    'fullname' => 'Example User', 'role' => 'AdminHR', 'posit' => 'Staff', 'm365_oid' => 'object-1',
    'password' => 'must-not-be-exposed',
]]);
$profile = (new AccountProfileLookup($db))->findForVerifiedIdentity(identityForProfile());
accountProfileAssert($profile === ['fullname' => 'Example User', 'role' => 'AdminHR', 'posit' => 'Staff'], 'Profile values or allowlist mismatch.');
accountProfileAssert($db->query === 'SELECT fullname, role, posit, m365_oid FROM users WHERE LOWER(TRIM(email)) = :email LIMIT 2', 'Profile query must use explicit columns, normalization and ambiguity limit.');
accountProfileAssert($db->lastStatement !== null && $db->lastStatement->bindings === [':email' => ['user@example.test', PDO::PARAM_STR]], 'Normalized email was not bound as a string.');
accountProfileAssert($db->lastStatement !== null && $db->lastStatement->executed === true, 'Prepared profile statement was not executed.');
accountProfileAssert(!array_key_exists('password', $profile) && count($profile) === 3, 'Unapproved profile fields were exposed.');

$productionDb = new AccountProfileFixturePdo([[
    'ID' => '42', 'fullname' => 'Synthetic User', 'role' => 'Operation', 'posit' => 'Staff',
]]);
$principal = (new AccountProfileLookup($productionDb))->findForVerifiedProductionIdentity(
    productionIdentityForLookup(),
    '11111111-2222-4333-8444-555555555555'
);
accountProfileAssert($principal->userId() === '42' && $principal->role() === 'Operation', 'A valid non-driver ERP user did not resolve.');
accountProfileAssert($principal->objectId() === 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'Verified object ID was not retained in the principal.');
accountProfileAssert($principal->verifiedEmail() === 'first@example.test', 'Verified Microsoft email was not retained in the Production principal.');
accountProfileAssert(
    $productionDb->query === 'SELECT ID, fullname, role, posit FROM users WHERE LOWER(TRIM(m365_oid)) = :oid LIMIT 2',
    'Production lookup must use an explicit m365_oid-only query.'
);
accountProfileAssert(
    $productionDb->lastStatement !== null && $productionDb->lastStatement->bindings === [':oid' => ['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', PDO::PARAM_STR]],
    'Production lookup did not bind the normalized object ID.'
);
accountProfileAssert(
    !str_contains(strtolower($productionDb->query), 'email') &&
    !str_contains(strtolower($productionDb->query), 'password'),
    'Production lookup queried email or password.'
);

$changedEmailDb = new AccountProfileFixturePdo([[
    'ID' => 42, 'fullname' => 'Synthetic User', 'role' => 'Safety', 'posit' => 'Staff',
]]);
$changedEmailPrincipal = (new AccountProfileLookup($changedEmailDb))->findForVerifiedProductionIdentity(
    productionIdentityForLookup(
        '11111111-2222-4333-8444-555555555555',
        'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
        'changed@example.test'
    ),
    '11111111-2222-4333-8444-555555555555'
);
accountProfileAssert($changedEmailPrincipal->userId() === '42', 'Email change affected object-ID based mapping.');

$wrongTenantDb = new AccountProfileFixturePdo([[
    'ID' => 42, 'fullname' => null, 'role' => 'Safety', 'posit' => 'Staff',
]]);
try {
    (new AccountProfileLookup($wrongTenantDb))->findForVerifiedProductionIdentity(
        productionIdentityForLookup(
            '99999999-2222-4333-8444-555555555555',
            'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'first@example.test'
        ),
        '11111111-2222-4333-8444-555555555555'
    );
    throw new RuntimeException('Incorrect tenant was accepted.');
} catch (AccountProfileIdentityMismatchException $exception) {
    accountProfileAssert($wrongTenantDb->lastStatement === null, 'Database was queried for an identity from the wrong tenant.');
}

try {
    (new AccountProfileLookup(new AccountProfileFixturePdo()))->findForVerifiedProductionIdentity(
        productionIdentityForLookup(
            '11111111-2222-4333-8444-555555555555',
            '',
            'first@example.test'
        ),
        '11111111-2222-4333-8444-555555555555'
    );
    throw new RuntimeException('Missing object ID was accepted.');
} catch (InvalidArgumentException $exception) {
}

foreach ([
    [[], AccountProfileNotFoundException::class],
    [[
        ['ID' => 1, 'fullname' => null, 'role' => 'Safety', 'posit' => 'Staff'],
        ['ID' => 2, 'fullname' => null, 'role' => 'AdminIT', 'posit' => 'Staff'],
    ], AccountProfileAmbiguousException::class],
] as [$rows, $expectedException]) {
    try {
        (new AccountProfileLookup(new AccountProfileFixturePdo($rows)))->findForVerifiedProductionIdentity(
            productionIdentityForLookup(),
            '11111111-2222-4333-8444-555555555555'
        );
        throw new RuntimeException('Expected Production identity mapping rejection did not occur.');
    } catch (Throwable $exception) {
        if (!$exception instanceof $expectedException) throw $exception;
    }
}

$missingEmailDb = new AccountProfileFixturePdo([]);
try {
    (new AccountProfileLookup($missingEmailDb))->findForVerifiedIdentity(identityForProfile(null));
    throw new RuntimeException('Missing email claim was accepted.');
} catch (InvalidArgumentException $exception) {
    accountProfileAssert($missingEmailDb->lastStatement === null, 'Database was queried without a verified email claim.');
}

foreach ([
    [[], AccountProfileNotFoundException::class],
    [[['fullname' => null, 'role' => 'Operation', 'posit' => 'Staff', 'm365_oid' => null], ['fullname' => null, 'role' => 'Admin', 'posit' => 'Staff', 'm365_oid' => null]], AccountProfileAmbiguousException::class],
    [[['fullname' => 'Example User', 'role' => 'Admin', 'posit' => 'Staff', 'm365_oid' => 'different-object']], AccountProfileIdentityMismatchException::class],
    [[['fullname' => null, 'role' => 'Managing Director', 'posit' => 'General Manager', 'm365_oid' => null]], null],
] as [$rows, $expectedException]) {
    $fixture = new AccountProfileFixturePdo($rows);
    try {
        $actual = (new AccountProfileLookup($fixture))->findForVerifiedIdentity(identityForProfile());
        accountProfileAssert($expectedException === null, 'Expected account profile rejection did not occur.');
        accountProfileAssert($actual['role'] === 'Managing Director' && $actual['posit'] === 'General Manager', 'Stored role/posit values were changed.');
    } catch (Throwable $exception) {
        if ($expectedException === null || !$exception instanceof $expectedException) throw $exception;
    }
}

$signatureEmailDb = new AccountProfileFixturePdo([['email' => ' erp@example.test ']]);
$signatureEmail = (new AccountProfileLookup($signatureEmailDb))->findSignaturePersistenceEmailByObjectId(
    'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'
);
accountProfileAssert($signatureEmail === 'erp@example.test', 'Mapped ERP email was not trimmed for signature persistence.');
accountProfileAssert(
    $signatureEmailDb->query === 'SELECT email FROM users WHERE LOWER(TRIM(m365_oid)) = :oid LIMIT 2',
    'Signature fallback query must select only email by the trusted Object ID and cap ambiguity checks.'
);
accountProfileAssert(
    $signatureEmailDb->lastStatement !== null &&
    $signatureEmailDb->lastStatement->bindings === [':oid' => ['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', PDO::PARAM_STR]],
    'Signature fallback did not bind the normalized trusted Object ID.'
);

foreach ([
    [[], AccountProfileNotFoundException::class],
    [[['email' => 'one@example.test'], ['email' => 'two@example.test']], AccountProfileAmbiguousException::class],
    [[['email' => null]], AccountProfileDataInvalidException::class],
    [[['email' => 'invalid']], AccountProfileDataInvalidException::class],
    [[['email' => str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 10) . '.test']], AccountProfileDataInvalidException::class],
] as [$rows, $expectedException]) {
    try {
        (new AccountProfileLookup(new AccountProfileFixturePdo($rows)))->findSignaturePersistenceEmailByObjectId(
            'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'
        );
        throw new RuntimeException('Invalid or ambiguous ERP email mapping was accepted.');
    } catch (Throwable $exception) {
        if (!$exception instanceof $expectedException) throw $exception;
    }
}
$profileEndpoint = file_get_contents(__DIR__ . '/../account/profile.php');
$profileConfig = file_get_contents(__DIR__ . '/../config/erp_api.php');
accountProfileAssert(is_string($profileEndpoint) && str_contains($profileEndpoint, 'ErpApiConfig::isLocalMicrosoftProfileEnabled()'), 'Profile endpoint is not local-mode gated.');
accountProfileAssert(str_contains($profileEndpoint, 'use_local_profile_session.php'), 'Profile endpoint does not select the isolated local profile session.');
accountProfileAssert(is_string($profileConfig) && str_contains($profileConfig, 'ACCOUNT_PROFILE_LOCAL_M365_ENABLED'), 'Local profile configuration gate is missing.');

$failureDb = new AccountProfileFixturePdo([], true);
try {
    (new AccountProfileLookup($failureDb))->findForVerifiedIdentity(identityForProfile());
    throw new RuntimeException('Database failure was swallowed.');
} catch (AccountProfileLookupException $exception) {
    accountProfileAssert($exception->getMessage() === 'Unable to retrieve account profile.', 'Database failure was not sanitized.');
    accountProfileAssert(!str_contains((string) $exception, 'synthetic database secret'), 'Database detail leaked from exception chain.');
}

echo "Account profile lookup tests passed.\n";
