<?php

declare(strict_types=1);

// GET /api/trip/edit-code: the code for correcting trip totals, who made it and when. Only for whoever may make one.
require_once __DIR__ . '/compare_common.php';
require_once __DIR__ . '/../objects/TripEditStore.php';
tripCompareScope('GET', Permission::TRIP_EDIT_CODE);

try {
    $code = (new TripEditStore(Database::connectAccount()))->currentCode();
} catch (Throwable $exception) {
    tripCompareUnavailable($exception);
}
sendResponse(200, 'success', 'Code status retrieved.', [
    'current' => $code === null ? null : ['code' => $code['code'], 'createdBy' => $code['created_by_name'], 'createdAt' => $code['created_at']],
]);
