<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/php74_test_polyfills.php';
require_once __DIR__ . '/../database/SignatureStorageCliTarget.php';

function signatureStorageTargetAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function signatureStorageTargetRejects(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException $exception) {
        return;
    }
    throw new RuntimeException($message);
}

$appDatabase = SignatureStorageCliTarget::resolve(true, 'local', '127.0.0.1', 3307, '');
signatureStorageTargetAssert($appDatabase === 'kpattgroup_user', 'Application target did not resolve to the exact allowlisted database.');

$testDatabase = SignatureStorageCliTarget::resolve(false, 'local', '127.0.0.1', 3307, 'safeop_signature_test_18b7ab209d');
signatureStorageTargetAssert($testDatabase === 'safeop_signature_test_18b7ab209d', 'Existing disposable target resolution changed.');

signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::resolve(false, 'local', '127.0.0.1', 3307, 'kpattgroup_user'), 'Application database was accepted without explicit target acknowledgement.');
signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::resolve(true, 'production', '127.0.0.1', 3307, ''), 'Non-local environment was accepted.');
signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::resolve(true, 'local', 'localhost', 3307, ''), 'Non-exact host was accepted for application migration.');
signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::resolve(true, 'local', '127.0.0.1', 3306, ''), 'Non-exact port was accepted for application migration.');
SignatureStorageCliTarget::assertApplicationWriteAuthorized(true, false, false, null, null, null);
signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::assertApplicationWriteAuthorized(false, true, true, 'C:\\private\\backup.sql', str_repeat('a', 64), 'safeop_signature_test_restore_1234567890'), 'Write was accepted without application acknowledgement.');
signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::assertApplicationWriteAuthorized(true, true, false, 'C:\\private\\backup.sql', str_repeat('a', 64), 'safeop_signature_test_restore_1234567890'), 'Write was accepted without maintenance acknowledgement.');
signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::assertApplicationWriteAuthorized(true, true, true, null, null, 'safeop_signature_test_restore_1234567890'), 'Write was accepted without backup evidence.');
signatureStorageTargetRejects(static fn () => SignatureStorageCliTarget::assertApplicationWriteAuthorized(true, true, true, 'C:\\private\\backup.sql', str_repeat('a', 64), 'kpattgroup_user'), 'Write was accepted without a separate restored backup schema.');

echo "Signature storage CLI target guard tests passed.\n";
