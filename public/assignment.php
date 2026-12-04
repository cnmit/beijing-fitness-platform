<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/assignments.php';

header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
$job = null;
$message = '';
$code = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $code = textField($_POST, 'code', 48);
        if (!preg_match('/^[a-f0-9]{48}$/D', $code)) {
            throw new DomainException('查询码无效。', 422);
        }
        $hash = hash('sha256', $code);
        $operation = $_POST['operation'] ?? '';
        if ($operation !== 'lookup') {
            [$from, $to] = match ($operation) {
                'accept'=>['assigned','accepted'], 'decline'=>['assigned','declined'],
                'report'=>['accepted','reported'],
                default=>throw new DomainException('操作无效。', 422),
            };
            $report = $operation === 'report' ? textField($_POST, 'report', 500) : null;
            if (query('UPDATE coach_assignments SET state=?,report=? WHERE token_hash=? AND state=?',
                [$to,$report,$hash,$from])->rowCount() !== 1) {
                throw new DomainException('查询码无效或派单状态已经变化，请重新查询。', 409);
            }
        }
        $job = query('SELECT title,details,scheduled_at,state,report FROM coach_assignments WHERE token_hash=?',
            [$hash])->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            throw new DomainException('找不到派单。', 404);
        }
    }
} catch (DomainException $error) {
    http_response_code($error->getCode());
    $message = $error->getMessage();
}
?>
<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>指导员接单</title><link rel="stylesheet" href="/assets/style.css">
</head><body><main class="container section">
<a href="/coaches.html">返回指导员名录</a><h1>指导员接单</h1>
<?php if ($message): ?><p role="alert"><?= escape($message) ?></p><?php endif ?>
<form method="post" class="card card-body">
<label>派单查询码 <input name="code" required maxlength="48" autocomplete="off"></label>
<button name="operation" value="lookup">查询派单</button>
</form>
<?php if ($job): ?>
<article class="card card-body">
<h2><?= escape($job['title']) ?></h2><p><?= escape($job['details']) ?></p>
<p><?= escape($job['scheduled_at'].' · '.ASSIGNMENT_STATES[$job['state']]) ?></p>
<?php if ($job['report'] !== null): ?><p><?= escape($job['report']) ?></p><?php endif ?>
<?php if (in_array($job['state'], ['assigned','accepted'], true)): ?>
<form method="post"><input type="hidden" name="code" value="<?= escape($code) ?>">
<?php if ($job['state'] === 'assigned'): ?>
<button name="operation" value="accept">接单</button><button name="operation" value="decline">退单</button>
<?php else: ?>
<label>服务记录 <textarea name="report" maxlength="500" required></textarea></label>
<button name="operation" value="report">提交服务记录</button>
<?php endif ?>
</form>
<?php endif ?>
</article>
<?php endif ?>
</main></body></html>
