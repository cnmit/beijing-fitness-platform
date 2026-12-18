<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/services.php';

header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
$kind = $_GET['kind'] ?? 'event';
if (!in_array($kind, ['event', 'venue', 'party'], true)) {
    http_response_code(404);
    exit('找不到业务类型。');
}
$title = ['event'=>'赛事报名', 'venue'=>'场馆预约', 'party'=>'党建与全民健身活动'][$kind];
$available = query("SELECT s.id,s.title,s.starts_at,v.name AS venue_name,vs.ends_at FROM service_slots s
    LEFT JOIN party_activity_slots p ON p.slot_id=s.id LEFT JOIN venue_schedule vs ON vs.slot_id=s.id
    LEFT JOIN venue_resources v ON v.id=vs.venue_id
    WHERE CASE WHEN p.slot_id IS NULL THEN s.kind ELSE 'party' END=? AND s.starts_at>? ORDER BY s.starts_at LIMIT 100",
    [$kind, chinaNow()])->fetchAll(PDO::FETCH_ASSOC);
$browser = $_COOKIE['fitness_signup'] ?? '';
if (!is_string($browser) || !preg_match('/^[a-f0-9]{64}$/D', $browser)) {
    $browser = bin2hex(random_bytes(32));
    setcookie('fitness_signup', $browser, [
        'path'=>'/service.php', 'secure'=>getenv('FITNESS_LOCAL_HTTP') !== '1',
        'httponly'=>true, 'samesite'=>'Strict',
    ]);
}
$message = '';
$code = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['operation'] ?? '') === 'lookup') {
            $lookup = $_POST['lookup'] ?? '';
            if (!is_string($lookup) || !preg_match('/^[a-f0-9]{48}$/D', $lookup)) {
                throw new DomainException('请输入有效的查询码。', 422);
            }
            $row = query("SELECT r.state,s.title,e.checked_in_at,e.result_text FROM service_requests r
                JOIN service_slots s ON r.slot_id=s.id LEFT JOIN event_records e ON e.request_id=r.id
                LEFT JOIN party_activity_slots p ON p.slot_id=s.id
                WHERE r.lookup_hash=? AND CASE WHEN p.slot_id IS NULL THEN s.kind ELSE 'party' END=?", [hash('sha256', $lookup), $kind])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new DomainException('未找到申请。', 404);
            }
            $states = ['pending'=>'待审核', 'approved'=>'已通过', 'rejected'=>'未通过', 'cancelled'=>'已取消'];
            $message = $row['title'] . ' · ' . $states[$row['state']];
            if ($row['checked_in_at']) {
                $message .= ' · 已签到 ' . $row['checked_in_at'];
            }
            if ($row['result_text'] !== null) {
                $message .= ' · 成绩 ' . $row['result_text'];
            }
        } else {
            if (!isset($_COOKIE['fitness_signup']) || $_COOKIE['fitness_signup'] !== $browser) {
                throw new DomainException('请重新打开报名页并允许使用 Cookie。', 422);
            }
            $code = serviceRequest($_POST, $kind, $browser, $_SERVER['REMOTE_ADDR'] ?? '');
            $message = '已找到您的申请，请保存查询码查看当前状态。';
        }
    } catch (DomainException $error) {
        http_response_code($error->getCode());
        $message = $error->getMessage();
    }
}
?>
<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= escape($title) ?></title><link rel="stylesheet" href="/assets/style.css"></head>
<body><main class="container section"><p><a href="/">返回首页</a></p><h1><?= escape($title) ?></h1>
<?php if ($message !== ''): ?><p role="status"><?= escape($message) ?></p><?php endif ?>
<?php if ($code !== ''): ?><p><strong><?= escape($code) ?></strong></p><?php endif ?>
<?php if ($kind === 'party'): ?><p><a href="/programs.php?channel=party">查看党建活动公告</a></p><?php endif ?>
<?php if ($available): ?>
<form method="post" class="card card-body">
<input type="hidden" name="form_id" value="<?= bin2hex(random_bytes(16)) ?>">
<p><label>活动或时段 <select name="slot_id" required>
<?php foreach ($available as $slot): ?>
<option value="<?= (int)$slot['id'] ?>"><?= escape($slot['title'] . ' · ' . $slot['starts_at'] . ($slot['ends_at'] ? ' 至 ' . $slot['ends_at'] . ' · ' . $slot['venue_name'] : '')) ?></option>
<?php endforeach ?>
</select></label></p>
<p><label>申请人姓名 <input name="applicant" required maxlength="80"></label></p>
<button class="btn" name="operation" value="apply">提交申请</button></form>
<?php else: ?><p>当前没有开放的活动或时段。</p><?php endif ?>
<form method="post" class="card card-body">
<label>申请查询码 <input name="lookup" required maxlength="48" autocomplete="off"></label>
<button class="btn" name="operation" value="lookup">查询申请</button></form>
</main></body></html>
