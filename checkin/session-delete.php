<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// POST /api/checkin/sessions/delete { id }: deletes the round and its names; creator, or Admin/AdminHR on an Admin/AdminHR round.
$actor = CheckinEndpoint::begin('POST');
CheckinEndpoint::run(static function () use ($actor): void {
    $id = CheckinInput::id(CheckinEndpoint::body()['id'] ?? null);
    CheckinEndpoint::store()->deleteSession($id, $actor);
    sendResponse(200, 'success', 'Round deleted.', ['id' => $id]);
});
