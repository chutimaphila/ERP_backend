<?php

declare(strict_types=1);

$privateEntrypoint = '/home/kpattgroup/domains/kpattgroup.com/safeop_backend/production_driver_support_api.php';
if (!is_file($privateEntrypoint)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"status":"error","message":"Service unavailable."}';
    exit;
}

require $privateEntrypoint;
