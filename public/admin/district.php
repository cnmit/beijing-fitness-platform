<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/app.php';
require dirname(__DIR__, 2) . '/coaches.php';
require dirname(__DIR__, 2) . '/assignments.php';
require dirname(__DIR__, 2) . '/services.php';

header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
session_name('fitness_district');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'path' => '/admin/district.php', 'secure' => getenv('FITNESS_LOCAL_HTTP') !== '1',
    'httponly' => true, 'samesite' => 'Strict',
]);
if (!session_start()) {
    http_response_code(503);
    exit('登录服务暂时不可用。');
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$account = null;
if (isset($_SESSION['district_user'], $_SESSION['login_at']) && time() - $_SESSION['login_at'] < 3600) {
    $account = query('SELECT district FROM district_staff WHERE username=? AND enabled=TRUE',
        [$_SESSION['district_user']])->fetch(PDO::FETCH_ASSOC);
}
$message = '';
$assignmentCode = $_SESSION['assignment_code'] ?? '';
unset($_SESSION['assignment_code']);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
            throw new DomainException('表单已过期。', 403);
        }
        $action = $_POST['operation'] ?? '';
        if ($action === 'login') {
            $username = textField($_POST, 'username', 64);
            $password = $_POST['password'] ?? null;
            $staff = query('SELECT username,password_hash FROM district_staff WHERE username=? AND enabled=TRUE',
                [$username])->fetch(PDO::FETCH_ASSOC);
            if (!$staff || !is_string($password) || strlen($password) > 1024 || !password_verify($password, $staff['password_hash'])) {
                throw new DomainException('登录失败。', 401);
            }
            session_regenerate_id(true);
            $_SESSION = ['district_user'=>$staff['username'], 'login_at'=>time(), 'csrf'=>bin2hex(random_bytes(32))];
        } elseif (!$account) {
            throw new DomainException('请重新登录。', 401);
        } elseif ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
        } elseif ($action === 'assignment_create') {
            $_SESSION['assignment_code'] = assignCoach($_POST, $account['district']);
        } elseif (in_array($action, ['assignment_complete','assignment_cancel'], true)) {
            manageAssignment(positiveId($_POST['assignment_id'] ?? null), $action, $account['district']);
        } elseif ($action === 'save_coach') {
            saveCoach($_POST, $account['district']);
        } elseif ($action === 'record_points') {
            recordCoachPoints($_POST, $account['district']);
        } else {
            throw new DomainException('操作无效。', 422);
        }
        header('Location: /admin/district.php', true, 303);
        exit;
    }
} catch (DomainException $error) {
    http_response_code($error->getCode());
    $message = $error->getMessage();
}
$csrf = escape($_SESSION['csrf']);
$profiles = $account ? query('SELECT * FROM coach_profiles WHERE district=? ORDER BY id DESC LIMIT 100',
    [$account['district']])->fetchAll(PDO::FETCH_ASSOC) : [];
?>
<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>区级工作人员</title><link rel="stylesheet" href="/assets/style.css"></head>
<body><main class="container section"><a href="/">返回首页</a>
<h1><?= $account ? escape($account['district']) : '区级' ?>工作人员</h1>
<?php if ($message): ?><p role="alert"><?= escape($message) ?></p><?php endif ?>
<?php if (!$account): ?>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<label>账号 <input required name="username" autocomplete="username"></label>
<label>密码 <input required name="password" type="password" autocomplete="current-password"></label>
<button name="operation" value="login">登录</button>
</form>
<?php else: ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><button name="operation" value="logout">退出</button></form>
<p>本区档案修改后进入待核验状态，由市级审核员确认公开。积分业务编号按指导员去重。</p>
<?php foreach ([null, ...$profiles] as $coach): ?>
<details class="card card-body" <?= $coach ? '' : 'open' ?>>
<summary><?= $coach ? escape($coach['public_name']) : '新增指导员' ?></summary>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<?php if ($coach): ?><input type="hidden" name="coach_id" value="<?= (int)$coach['id'] ?>"><?php endif ?>
<label>公开名称 <input name="public_name" required maxlength="80" value="<?= escape($coach['public_name'] ?? '') ?>"></label>
<label>专长 <input name="specialty" required maxlength="160" value="<?= escape($coach['specialty'] ?? '') ?>"></label>
<button name="operation" value="save_coach">保存档案</button>
</form>
<?php if ($coach): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>">
<input type="hidden" name="coach_id" value="<?= (int)$coach['id'] ?>">
<label>业务编号 <input name="reference_code" required maxlength="80"></label>
<label>积分变动 <input name="delta" type="number" min="-10000" max="10000" required></label>
<label>依据 <input name="reason" required maxlength="160"></label>
<button name="operation" value="record_points">记录积分</button></form>
<?php endif ?>
</details>
<?php endforeach ?>
<?php endif ?>
<?php if ($account):
    $assignable = array_filter($profiles, static fn(array $coach): bool => (bool)$coach['active']);
    $assignments = assignmentsFor($account['district']);
    require dirname(__DIR__, 2) . '/assignment-panel.php';
endif ?>
</main></body></html>
