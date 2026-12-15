<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/PhpCompatibility.php';

function phpCompatibilityAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

phpCompatibilityAssert(PhpCompatibility::startsWith('prefix-value', 'prefix'), 'startsWith failed for a matching prefix.');
phpCompatibilityAssert(!PhpCompatibility::startsWith('value', 'prefix'), 'startsWith accepted a non-matching prefix.');
phpCompatibilityAssert(PhpCompatibility::startsWith('value', ''), 'startsWith did not accept an empty prefix.');
phpCompatibilityAssert(PhpCompatibility::endsWith('value-suffix', 'suffix'), 'endsWith failed for a matching suffix.');
phpCompatibilityAssert(!PhpCompatibility::endsWith('value', 'suffix'), 'endsWith accepted a non-matching suffix.');
phpCompatibilityAssert(PhpCompatibility::endsWith('value', ''), 'endsWith did not accept an empty suffix.');
phpCompatibilityAssert(PhpCompatibility::contains('safe/path', '/'), 'contains failed for a present needle.');
phpCompatibilityAssert(!PhpCompatibility::contains('safe/path', '..'), 'contains accepted an absent needle.');
phpCompatibilityAssert(PhpCompatibility::contains('value', ''), 'contains did not accept an empty needle.');
phpCompatibilityAssert(PhpCompatibility::isList([]), 'isList rejected an empty list.');
phpCompatibilityAssert(PhpCompatibility::isList(['a', 'b']), 'isList rejected a sequential list.');
phpCompatibilityAssert(!PhpCompatibility::isList([1 => 'a']), 'isList accepted a non-zero-based array.');
phpCompatibilityAssert(!PhpCompatibility::isList(['key' => 'value']), 'isList accepted an associative array.');

fwrite(STDOUT, "PHP compatibility helper tests passed.\n");
