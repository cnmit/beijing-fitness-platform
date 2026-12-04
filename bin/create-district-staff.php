<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/coaches.php';

if ($argc !== 3 || !preg_match('/^[A-Za-z0-9_.-]{3,64}$/D', $argv[1])
    || !in_array($argv[2], DISTRICTS, true)) {
    fwrite(STDERR, "用法：php bin/create-district-staff.php 账号 行政区，密码从标准输入读取。\n");
    exit(2);
}
$password = rtrim(stream_get_contents(STDIN, 1025), "\r\n");
if (strlen($password) < 16 || strlen($password) > 72 || str_contains($password, "\0")) {
    fwrite(STDERR, "密码长度应为 16 至 72 字节。\n");
    exit(2);
}
query('INSERT INTO district_staff (username,district,password_hash) VALUES (?,?,?)',
    [$argv[1], $argv[2], password_hash($password, PASSWORD_DEFAULT)]);
echo "已创建区级账号。\n";
