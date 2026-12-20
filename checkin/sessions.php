<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// GET /api/checkin/sessions: every round, newest first, with total/checked counts.
$actor = CheckinEndpoint::begin('GET');
CheckinEndpoint::run(static function () use ($actor): void {
    sendResponse(200, 'success', 'Rounds retrieved.', CheckinEndpoint::store()->listSessions($actor));
});
