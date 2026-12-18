<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// POST /api/checkin/sessions/create { title, sessionDate, location?, remarks?, audience, customerCodes? }: 201 { id, total }.
$actor = CheckinEndpoint::begin('POST');
CheckinEndpoint::run(static function () use ($actor): void {
    $input = CheckinInput::session(CheckinEndpoint::body());
    sendResponse(201, 'success', 'Round created.', CheckinEndpoint::store()->createSession($input, $actor));
});
