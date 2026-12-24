<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// POST /api/checkin/mark { participantId, checked: bool }: manual check or undo while the round is open; same edit rule as sessions/status.
$actor = CheckinEndpoint::begin('POST');
CheckinEndpoint::run(static function () use ($actor): void {
    $body = CheckinEndpoint::body();
    $participant = CheckinEndpoint::store()->mark(
        CheckinInput::id($body['participantId'] ?? null, 'participantId'),
        CheckinInput::flag($body['checked'] ?? null, 'checked'),
        $actor,
        CheckinInput::remark($body['remark'] ?? null)
    );
    sendResponse(200, 'success', 'Participant updated.', $participant);
});
