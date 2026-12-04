<?php
declare(strict_types=1);

$_GET['resource'] = 'articles';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    unset($_GET['id']);
}
require dirname(__DIR__) . '/api.php';
