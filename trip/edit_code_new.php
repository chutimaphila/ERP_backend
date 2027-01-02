<?php

declare(strict_types=1);

// POST /api/trip/edit-code/new: a new 3-digit code for correcting trip totals. The one before stops working.
require_once __DIR__ . '/compare_common.php';
require_once __DIR__ . '/../objects/TripEditStore.php';
['actor' => $actor] = tripCompareScope('POST', Permission::TRIP_EDIT_CODE);

try {
    (new TripEditStore(Database::connectAccount()))->newCode($actor);
} catch (Throwable $exception) {
    tripCompareUnavailable($exception);
}
sendResponse(200, 'success', 'Code created.', ['created' => true]);
