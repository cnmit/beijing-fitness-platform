<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/admin' || $path === '/admin/' || $path === '/admin/index.html') {
    header('Location: /admin/index.php', true, 302);
    return true;
}
if (in_array($path, ['/api.php', '/admin/index.php', '/admin/district.php', '/service.php', '/programs.php', '/assignment.php', '/actions/categories.php', '/actions/articles.php'], true)
    || (preg_match('~^/assets/[a-z0-9.-]+$~D', $path) && is_file(__DIR__ . '/public' . $path))) {
    return false;
}
require __DIR__ . '/public/index.php';
