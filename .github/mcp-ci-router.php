<?php
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/_mcp_ci') {
    require dirname(__DIR__) . '/app.php';
    require dirname(__DIR__) . '/mcp.php';
    return true;
}
return require dirname(__DIR__) . '/router.php';
