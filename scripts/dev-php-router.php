<?php

declare(strict_types=1);

/**
 * Router for `php -S` — mirrors storefront rewrite rules used in production .htaccess.
 * Usage: php8.3 -S 127.0.0.1:8893 -t . scripts/dev-php-router.php
 */

$root = dirname(__DIR__);
$uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = $root . $uri;

if ($uri !== '/' && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}

if (preg_match('#^/product/([A-Za-z0-9_-]+)/?$#', $uri, $m)) {
    $_GET['slug'] = $m[1];
    require $root . '/product.php';

    return true;
}

if (preg_match('#^/category/([A-Za-z0-9_-]+)/?$#', $uri, $m)) {
    $_GET['slug'] = $m[1];
    require $root . '/category.php';

    return true;
}

if ($uri === '/' || $uri === '') {
    require $root . '/index.php';

    return true;
}

if (preg_match('#^/(.+?)/?$#', $uri, $m)) {
    $candidate = $root . '/' . $m[1] . '.php';
    if (is_file($candidate)) {
        require $candidate;

        return true;
    }
}

return false;