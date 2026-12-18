<?php

declare(strict_types=1);

// The router of PHP's built-in server in the tests (BuiltInServer): it
// answers with what it got, and with a few special answers by path.

$uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
$path = parse_url($uri, PHP_URL_PATH);

switch ($path) {
    case '/slow':
        usleep(1_500_000);
        break;
    case '/big':
        header('Content-Type: text/plain');
        echo str_repeat('x', 4096);

        return;
    case '/too-many':
        http_response_code(429);
        header('Retry-After: 60');
        header('Content-Type: text/plain; charset=utf-8');
        echo "slow down\n";

        return;
    case '/redirect':
        header('Location: /elsewhere', true, 303);

        return;
    case '/twice':
        header('X-Twice: a');
        header('X-Twice: b', false);
        break;
}

http_response_code(200);
header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
    'body' => file_get_contents('php://input'),
]);
