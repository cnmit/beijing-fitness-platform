<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app.php';

header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; media-src 'self' https:; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
$labels = ['party'=>'党建与全民健身', 'university'=>'高校 AI 体育'];
$channel = $_GET['channel'] ?? '';
if (!is_string($channel) || !isset($labels[$channel])) {
    http_response_code(404);
    exit('栏目不存在。');
}
$items = query("SELECT a.title,a.body,a.media_kind,a.media_url,a.is_demo FROM articles a
    JOIN categories c ON c.id=a.category_id WHERE c.slug=? AND a.state='published'
    ORDER BY a.updated_at DESC,a.id DESC LIMIT 50", [$channel])->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= escape($labels[$channel]) ?></title><link rel="stylesheet" href="/assets/style.css">
</head><body><main class="container section"><a href="/">返回首页</a>
<h1><?= escape($labels[$channel]) ?></h1>
<?php if ($channel === 'party'): ?><p><a class="btn" href="/service.php?kind=party">活动报名与查询</a></p><?php endif ?>
<?php if (!$items): ?><p>暂无已发布内容。</p><?php endif ?>
<?php foreach ($items as $item): ?>
<article class="card card-body">
<?php if ($item['is_demo']): ?><small>演示数据（未核验）</small><?php endif ?>
<h2><?= escape($item['title']) ?></h2>
<p><?= nl2br(escape($item['body'])) ?></p>
<?php if ($item['media_kind'] === 'link'): ?>
<a href="<?= escape($item['media_url']) ?>" rel="noreferrer">打开相关服务</a>
<?php elseif ($item['media_kind'] === 'image'): ?>
<img src="<?= escape($item['media_url']) ?>" alt="<?= escape($item['title']) ?>" loading="lazy">
<?php elseif ($item['media_kind'] === 'video'): ?>
<video src="<?= escape($item['media_url']) ?>" controls preload="none"></video>
<?php endif ?>
</article>
<?php endforeach ?>
</main></body></html>
