<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? null,
    'query' => $_GET,
    'body' => file_get_contents('php://input'),
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
], JSON_UNESCAPED_SLASHES);
