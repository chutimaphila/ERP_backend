<?php

declare(strict_types=1);

http_response_code(206);
header('Content-Type: application/octet-stream');
header('Cache-Control: private, no-store');
echo "\x00\x01synthetic\xFE\xFF";
