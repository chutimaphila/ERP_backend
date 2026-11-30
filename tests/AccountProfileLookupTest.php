<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/AccountProfileLookup.php';

function accountProfileAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class AccountProfileFixtureStatement extends PDOStatement
{
    public array $bindings = [];
    public bool $executed = false;
    public function __construct(private AccountProfileFixturePdo $connection) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }
    public function execute(?array $params = null): bool
    {
        $this->executed = true;
        $this->connection->lastStatement = $this;
        if ($this->connection->failure) throw new PDOException('synthetic database secret');
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->connection->rows;
    }
}

final class AccountProfileFixturePdo extends PDO
{
    public ?AccountProfileFixtureStatement $lastStatement = null;
    public function __construct(public array $rows = [], public bool $failure = false) {}
    public function prepare(string $query, array $options = []): PDOStatement|false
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

$db = new AccountProfileFixturePdo([[
    'fullname' => 'Example User', 'role' => 'AdminHR', 'posit' => 'Staff', 'm365_oid' => 'object-1',
    'password' => 'must-not-be-exposed',
]]);
$profile = (new AccountProfileLookup($db))->findForVerifiedIdentity(identityForProfile());
accountProfileAssert($profile === ['fullname' => 'Example User', 'role' => 'AdminHR', 'posit' => 'Staff'], 'Profile values or allowlist mismatch.');
accountProfileAssert($db->query === 'SELECT fullname, role, posit, m365_oid FROM users WHERE LOWER(TRIM(email)) = :email LIMIT 2', 'Profile query must use explicit columns, normalization and ambiguity limit.');
accountProfileAssert($db->lastStatement?->bindings === [':email' => ['user@example.test', PDO::PARAM_STR]], 'Normalized email was not bound as a string.');
accountProfileAssert($db->lastStatement?->executed === true, 'Prepared profile statement was not executed.');
accountProfileAssert(!array_key_exists('password', $profile) && count($profile) === 3, 'Unapproved profile fields were exposed.');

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
