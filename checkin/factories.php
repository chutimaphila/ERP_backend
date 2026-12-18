<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/use_local_profile_session.php';
require_once __DIR__ . '/../objects/CheckinEndpoint.php';

// GET /api/checkin/factories: factories with active driver counts, for the create form.
CheckinEndpoint::begin('GET');
CheckinEndpoint::run(static function (): void {
    sendResponse(200, 'success', 'Factories retrieved.', CheckinEndpoint::store()->factories());
});
