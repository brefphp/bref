<?php declare(strict_types=1);

// Records the request it received: the response of a warm-up request is discarded
file_put_contents('/tmp/bref-warmup-test.json', json_encode([
    'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'],
    'REQUEST_URI' => $_SERVER['REQUEST_URI'],
    'QUERY_STRING' => $_SERVER['QUERY_STRING'],
    'HTTP_X_BREF_WARMUP' => $_SERVER['HTTP_X_BREF_WARMUP'] ?? null,
    'HTTPS' => $_SERVER['HTTPS'] ?? null,
    'HTTP_HOST' => $_SERVER['HTTP_HOST'] ?? null,
]));

http_response_code(201);
