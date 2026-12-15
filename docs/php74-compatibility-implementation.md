# PHP 7.4.33 Compatibility Work — Status

## Current state

- Branch: `feature/php74-compatibility`
- Starting baseline: `ffe01fbc82b5e3264af4d367b75101f462b05e71`
- Local runtimes: PHP 7.4.33 NTS x64 at `E:\tools\php74\php.exe` and PHP 8.4.27.
- PHP 7.4 was downloaded from the official Windows archive and installed separately. No global PATH or PHP 8.4 configuration was changed. No official checksum sidecar was available; the downloaded archive SHA-256 was recorded locally as `14AE3250D4447C8CCFC4C45A70D90ADFBCD61E728D85F0BE56A7DDF8F9C8AACE`.
- Signature storage remains BLOB mode. No database operation or migration was performed. No Production connection, upload or request was made.
- The Public API Bridge remains a draft and has not been tested against the Production web server.

## Compatibility implementation

- Replaced PHP 8-only source syntax/helpers with PHP 7.4-compatible code and retained the PHP 7.4 bridge and environment template.
- Composer now targets PHP `^7.4 || ^8.0`, with lock resolution platform `7.4.33`.
- JWT verification uses `miladrahimi/php-jwt` 3.4.0 for RS256 parsing/signature verification and `strobotti/php-jwk` 1.4.5 to convert validated RSA JWKs to OpenSSL public keys. The selected code path requires `ext-json` and `ext-openssl`; sodium is optional for the library's EdDSA algorithms and is not used here.
- The existing manual policy checks remain in the Backend: RS256-only, trusted JWKS URI/cache, safe `kid`, RSA key strength, issuer, audience, tenant, expiry/skew, nonce and claim allowlist. Authentication remains fail-closed.
- PHP 7.4 runtime testing exposed associative array argument unpacking in `AuthSession::createStandaloneAuthenticatedSession()`. Replaced it with `array_merge`; the standalone session regression test now passes on PHP 7.4.
- Test fixtures were adjusted where needed to execute relevant Driver Support, session, RBAC and Signature BLOB tests on PHP 7.4. These are test-only compatibility adjustments.

## Dependency assessment

- `lcobucci/jwt` 4.3.x is not used: its PHP 7.4-era release line requires sodium, which is not on the confirmed Production extension list. Newer releases also target newer PHP.
- `firebase/php-jwt` 6.x was not selected; the project currently uses 7.x, and downgrading to an older line without security approval is not appropriate.
- The selected direct dependencies advertise PHP 7.4 compatibility and no package advisories on their current Packagist pages. The locked `phpseclib/phpseclib` transitive version is 3.0.59. A fresh isolated full-lock Composer audit completed with no advisories. The clean production install contains 11 locked packages and excludes dev dependencies.
- PHP 7.4 is end-of-life. A supported-runtime plan and explicit organizational acceptance are still required before using it for Production.

## Verification performed

- PHP 7.4 lint: 81/81 production PHP files passed.
- PHP 7.4 regression suite: all 49/49 test files passed on actual PHP 7.4.33. Test-only PHP 8 syntax/helpers were replaced with PHP 7.4-compatible test fixtures/helpers without removing assertions. PDO fixture signatures were adjusted and no PDO compatibility warnings remained.
- PHP 8.4.27 regression suite: 49/49 `tests/*Test.php` passed with a temporary process-scoped OpenSSL configuration.
- Update 2026-12-15: the suite now has 75 files; `scripts/run-tests.ps1` passed 74/74 on both runtimes (the 75th, `UserSignatureProductionEndpointTest`, needs a disposable MariaDB and is skipped by default). The 49/49 figures above are the 2026-12-08 snapshot.
- Clean isolated `composer install --no-dev --prefer-dist --no-interaction --no-plugins --no-scripts`: exit 0; all 11 packages installed from the lockfile with a separate Composer home/cache and vendor directory.
- `composer audit --locked`: exit 0, no security vulnerability advisories found.
- `composer check-platform-reqs --no-dev`: passed on actual PHP 7.4.33 and PHP 8.4.27 against the clean isolated vendor.
- `git diff --check`: passed.

## Production blockers and release gate

- The confirmed Production extension list omits `gd` and `fileinfo`. `UserSignatureRequest` uses `getimagesizefromstring()`, `imagecreatefromstring()` and `finfo`; verify both extensions in the actual PHP-FPM runtime before enabling Signature PUT. No `phpinfo()` page or secret-bearing output is needed.
- Production PHP-FPM execution, Linux bridge/rewrite behavior, filesystem access, and public API smoke tests remain unverified. PHP 7.4 is end-of-life.
- Production must verify `gd` and `fileinfo` because Signature image validation uses them. The final Composer lock also requires `iconv`, `json`, `openssl` and `pcre`; application runtime additionally uses `pdo_mysql`, `curl`, `mbstring` and `session`.
- No Production access, migration, merge or push was made. Local release candidates do not constitute Production deployment approval.
- Preserve the isolated Driver Support runtime and existing API key contract. Keep `SIGNATURE_STORAGE_MODE=blob`, `SIGNATURE_STORAGE_DUAL_WRITE_ENABLED=false`, and `SIGNATURE_STORAGE_FILE_ONLY_ENABLED=false`.

## Safe web-runtime extension check

Run this temporary script through the PHP-FPM web SAPI and remove it immediately after the check. It displays no `phpinfo()`, environment values or secrets:

```php
<?php
header('Content-Type: text/plain; charset=utf-8');
$required = ['pdo_mysql', 'curl', 'openssl', 'mbstring', 'session', 'json', 'gd', 'fileinfo', 'iconv', 'pcre'];
foreach ($required as $extension) {
    echo $extension . '=' . (extension_loaded($extension) ? 'loaded' : 'missing') . "\n";
}
echo 'php=' . PHP_VERSION . "\n";
echo 'sapi=' . PHP_SAPI . "\n";
```

For a one-time check, upload this script as `runtime-check-php74.php` to `/domains/kpattgroup.com/public_html/new-erp/`, request `https://kpattgroup.com/new-erp/runtime-check-php74.php`, record only the version, SAPI and extension statuses, then immediately delete it through DirectAdmin File Manager. Do not leave this diagnostic script deployed. It does not display `phpinfo()`, environment values, credentials or filesystem paths.
