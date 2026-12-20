<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// GET /api/checkin/session?id=: one round with its name list.
$actor = CheckinEndpoint::begin('GET');
CheckinEndpoint::run(static function () use ($actor): void {
    $id = CheckinInput::id($_GET['id'] ?? null);
    sendResponse(200, 'success', 'Round retrieved.', CheckinEndpoint::store()->session($id, $actor));
});
