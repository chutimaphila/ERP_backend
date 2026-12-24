<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// POST /api/checkin/sessions/update { id, title, location? }: renames a round; the names stay. Needs canEdit (else 403 NOT_CREATOR).
$actor = CheckinEndpoint::begin('POST');
CheckinEndpoint::run(static function () use ($actor): void {
    $body = CheckinEndpoint::body();
    $id = CheckinInput::id($body['id'] ?? null);
    CheckinEndpoint::store()->updateDetails($id, CheckinInput::details($body), $actor);
    sendResponse(200, 'success', 'Round updated.', ['id' => $id]);
});
