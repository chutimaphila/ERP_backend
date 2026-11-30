<?php

declare(strict_types=1);

require_once __DIR__ . '/erp_api.php';

// Selected only by local Microsoft profile endpoints before core.php starts PHP session.
if (ErpApiConfig::isLocalMicrosoftProfileEnabled()) {
    $GLOBALS['SAFEOP_LOCAL_PROFILE_SESSION_CONTEXT'] = true;
}
