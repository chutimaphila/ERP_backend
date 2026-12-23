<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// POST /api/checkin/sessions/share { id, userIds: [] }: replaces who may scan and tick the round; needs canEdit (else 403 NOT_CREATOR).
$actor = CheckinEndpoint::begin('POST');
CheckinEndpoint::run(static function () use ($actor): void {
    $body = CheckinEndpoint::body();
    $shares = CheckinEndpoint::store()->setShares(
        CheckinInput::id($body['id'] ?? null),
        CheckinInput::ids($body['userIds'] ?? null, 'userIds', 50),
        CheckinEndpoint::checkinRoles(),
        $actor
    );
    sendResponse(200, 'success', 'Round shared.', $shares);
});
