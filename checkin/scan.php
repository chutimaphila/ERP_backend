<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// POST /api/checkin/scan { sessionId, rfid }: { result: checked|already|not_in_list|unknown|ambiguous, participant?, name? }.
// Same edit rule as sessions/status. The card number is matched server-side and never returned.
$actor = CheckinEndpoint::begin('POST');
CheckinEndpoint::run(static function () use ($actor): void {
    $body = CheckinEndpoint::body();
    $result = CheckinEndpoint::store()->scan(CheckinInput::id($body['sessionId'] ?? null, 'sessionId'), CheckinInput::rfid($body['rfid'] ?? null), $actor);
    sendResponse(200, 'success', 'Scan processed.', $result);
});
