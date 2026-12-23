<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// GET /api/checkin/share-candidates: users a round can be shared with (roles holding checkin.use), by fullname.
$actor = CheckinEndpoint::begin('GET');
CheckinEndpoint::run(static function () use ($actor): void {
    sendResponse(200, 'success', 'Users retrieved.', CheckinEndpoint::store()->shareCandidates(CheckinEndpoint::checkinRoles(), $actor));
});
