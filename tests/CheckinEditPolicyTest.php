<?php

declare(strict_types=1);

require_once __DIR__ . '/../objects/CheckinStore.php';

function ckEditAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$assertions = 0;
$actor = static function (int $id, string $role): array {
    return ['id' => $id, 'role' => $role, 'name' => 'Test'];
};

// [owner id, owner role, actor, expected]
$cases = [
    'creator edits own round' => [1, 'Operation', $actor(1, 'Operation'), true],
    'other role cannot edit' => [1, 'Operation', $actor(2, 'Operation'), false],
    'AdminIT cannot edit someone else' => [1, 'Admin', $actor(2, 'AdminIT'), false],
    'Admin edits AdminHR round' => [1, 'AdminHR', $actor(2, 'Admin'), true],
    'AdminHR edits Admin round' => [1, 'Admin', $actor(2, 'AdminHR'), true],
    'Admin edits another Admin round' => [1, 'Admin', $actor(2, 'Admin'), true],
    'Admin cannot edit Operation round' => [1, 'Operation', $actor(2, 'Admin'), false],
    'Admin cannot edit round of an unknown user' => [1, null, $actor(2, 'Admin'), false],
    'Safety cannot edit Admin round' => [1, 'Admin', $actor(2, 'Safety'), false],
];
foreach ($cases as $label => [$ownerId, $ownerRole, $who, $expected]) {
    ckEditAssert(CheckinStore::canEdit($ownerId, $ownerRole, $who) === $expected, "Wrong edit rule: {$label}");
    $assertions++;
}

echo "CheckinEditPolicyTest passed ({$assertions} assertions).\n";
