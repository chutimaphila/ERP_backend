<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// POST /api/checkin/sessions/status { id, open: bool }: creator, or Admin/AdminHR on an Admin/AdminHR round (else 403 NOT_CREATOR).
$actor = CheckinEndpoint::begin('POST');
CheckinEndpoint::run(static function () use ($actor): void {
    $body = CheckinEndpoint::body();
    CheckinEndpoint::store()->setStatus(CheckinInput::id($body['id'] ?? null), CheckinInput::flag($body['open'] ?? null, 'open'), $actor);
    sendResponse(200, 'success', 'Round status updated.', ['id' => (int) $body['id']]);
});
