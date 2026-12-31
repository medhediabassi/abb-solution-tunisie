<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/admin') {
    header('Content-Type: text/html; charset=utf-8');
    require __DIR__ . '/admin.html';
    return true;
}
$file = __DIR__ . $path;

if ($path !== '/' && is_file($file)) {
    return false;
}

if (preg_match('#^/api/(?:contact(?:\.php)?|admin(?:/.*)?|auth(?:\.php)?|download\.php)$#', $path)) {
    require __DIR__ . '/api/index.php';
    return true;
}

$index = __DIR__ . '/index.html';
if (is_file($index)) {
    require $index;
    return true;
}

http_response_code(404);
