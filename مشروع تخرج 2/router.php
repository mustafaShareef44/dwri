<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rawurldecode($path);
if (preg_match('~(?:^|/)(?:\.env|\.git|config|src|storage|tools|docs|work|database)(?:/|$)~i', $path)) {
    http_response_code(404);
    exit;
}
if (str_ends_with(strtolower($path), '.php') && $path !== '/api/index.php') {
    http_response_code(404);
    exit;
}
if ($path === '/api/index.php') {
    require __DIR__ . '/api/index.php';
    return true;
}
return false;
