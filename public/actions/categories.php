<?php
declare(strict_types=1);

$_GET['resource'] = 'categories';
unset($_GET['id']);
require dirname(__DIR__) . '/api.php';
