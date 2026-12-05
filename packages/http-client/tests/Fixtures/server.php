<?php

declare(strict_types=1);

// The router for CurlClientTest's `php -S`: each path is one behaviour.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

switch ($path) {
    case '/echo':
        header('Content-Type: application/json');
        header('X-Seen: one');
        header('X-Seen: two', false);
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'accept' => $_SERVER['HTTP_ACCEPT'] ?? null,
            'query' => $_SERVER['QUERY_STRING'] ?? '',
            'body' => file_get_contents('php://input'),
        ]);
        break;
    case '/missing':
        http_response_code(404);
        echo 'not here';
        break;
    case '/hop':
        header('X-Hop: first');
        header('Location: /echo?from=hop', true, 302);
        break;
    case '/loop':
        header('Location: /loop', true, 302);
        break;
    case '/to-file':
        header('Location: file:///etc/passwd', true, 302);
        break;
    case '/gzip':
        header('Content-Encoding: gzip');
        echo gzencode(str_repeat('squeezed ', 100));
        break;
    case '/slow':
        sleep(3);
        echo 'late';
        break;
    default:
        http_response_code(500);
}
