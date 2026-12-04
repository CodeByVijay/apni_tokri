<?php

declare(strict_types=1);

/**
 * Router for `php -S` — mirrors storefront rewrite rules used in production .htaccess.
 * Usage: php8.3 -S 127.0.0.1:8893 -t . scripts/dev-php-router.php
 */

$root = dirname(__DIR__);
$uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// Match production .htaccess: deny direct HTTP access to storage/ (secrets, uploads, etc.).
if (preg_match('#^/storage(?:/|$)#i', $uri)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Forbidden';
    return true;
}

$file = $root . $uri;

if ($uri !== '/' && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}

$dispatch = static function (string $script) use ($root): bool {
    if (!is_file($script)) {
        return false;
    }
    $_SERVER['SCRIPT_FILENAME'] = $script;
    $_SERVER['PHP_SELF'] = str_starts_with($script, $root) ? substr($script, strlen($root)) : '/' . basename($script);
    require $script;

    return true;
};

if (preg_match('#^/product/([A-Za-z0-9_-]+)/?$#', $uri, $m)) {
    $_GET['slug'] = $m[1];
    if ($dispatch($root . '/product.php')) {
        return true;
    }
}

if (preg_match('#^/category/([A-Za-z0-9_-]+)/?$#', $uri, $m)) {
    $_GET['slug'] = $m[1];
    if ($dispatch($root . '/category.php')) {
        return true;
    }
}

if ($uri === '/' || $uri === '') {
    if ($dispatch($root . '/index.php')) {
        return true;
    }
}

if (preg_match('#^/(.+?)/?$#', $uri, $m)) {
    if ($dispatch($root . '/' . $m[1] . '.php')) {
        return true;
    }
}

return false;