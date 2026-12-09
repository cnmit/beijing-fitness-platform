<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app.php';
require dirname(__DIR__, 2) . '/services.php';
require dirname(__DIR__, 2) . '/signup-queue.php';
$queueFilter = signupQueueFilter($_GET);
require dirname(__DIR__, 2) . '/coaches.php';
require dirname(__DIR__, 2) . '/assignments.php';

header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
session_set_cookie_params([
    'path' => '/admin', 'secure' => getenv('FITNESS_LOCAL_HTTP') !== '1',
    'httponly' => true, 'samesite' => 'Strict',
]);
ini_set('session.use_strict_mode', '1');
if (!session_start()) {
    http_response_code(503);
    exit('登录服务暂时不可用。');
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$settingsFields = [
    'site_title' => '网站名称', 'tagline' => '顶部标语', 'hero_title' => '首页主标题',
    'hero_intro' => '首页简介', 'footer' => '页脚说明', 'icp' => '备案信息',
    'nav_home' => '首页导航', 'nav_events' => '赛事导航', 'nav_venues' => '场馆导航',
    'nav_guidance' => '健身指导导航', 'nav_coaches' => '指导员导航', 'nav_ranking' => '积分导航',
    'nav_signup' => '报名导航', 'nav_admin' => '后台导航',
];

$errorMessage = '';
$assignmentCode = $_SESSION['assignment_code'] ?? '';
unset($_SESSION['assignment_code']);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new DomainException('表单已过期。', 403);
        }
        $operation = $_POST['operation'] ?? '';
        if ($operation === 'login') {
            $hash = getenv('FITNESS_ADMIN_PASSWORD_HASH');
            $password = $_POST['password'] ?? null;
            if (!$hash || !is_string($password) || strlen($password) > 1024 || !password_verify($password, $hash)) {
                throw new DomainException('登录失败。', 401);
            }
            session_regenerate_id(true);
            $_SESSION['reviewer'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        } elseif (!isset($_SESSION['reviewer']) || time() - $_SESSION['reviewer'] > 3600) {
            unset($_SESSION['reviewer']);
            throw new DomainException('请重新登录。', 401);
        } elseif ($operation === 'logout') {
            $_SESSION = [];
            session_destroy();
        } elseif ($operation === 'assignment_create') {
            $_SESSION['assignment_code'] = assignCoach($_POST, null);
        } elseif (in_array($operation, ['assignment_complete','assignment_cancel'], true)) {
            manageAssignment(positiveId($_POST['assignment_id'] ?? null), $operation, null);
        } elseif ($operation === 'save_coach') {
            saveCoach($_POST);
        } elseif ($operation === 'record_points') {
            recordCoachPoints($_POST);
        } elseif (in_array($operation, ['event_checkin','event_result'], true)) {
            recordEventProgress(positiveId($_POST['request_id'] ?? null), $operation, $_POST);
        } elseif ($operation === 'create_venue') {
            createVenueResource($_POST);
        } elseif ($operation === 'create_slot') {
            createSlot($_POST);
        } elseif ($operation === 'review_service') {
            reviewServiceRequest(positiveId($_POST['request_id'] ?? null), (string)($_POST['decision'] ?? ''));
        } elseif ($operation === 'settings') {
            $values = [];
            foreach ($settingsFields as $key => $label) {
                $values[$key] = textField($_POST, $key, $key === 'footer' ? 2000 : 300, false);
            }
            db()->beginTransaction();
            try {
                foreach ($values as $key => $value) {
                    query('INSERT INTO settings (name,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=?',
                        [$key, $value, $value]);
                }
                db()->commit();
            } catch (Throwable $error) {
                db()->rollBack();
                throw $error;
            }
        } elseif (in_array($operation, ['save', 'submit', 'publish', 'reject', 'withdraw'], true)) {
            changeArticle($_POST, $operation, 'reviewer', isset($_POST['id']) ? positiveId($_POST['id']) : null);
        } else {
            throw new DomainException('操作无效。', 422);
        }
        $returnUrl = in_array($operation, ['review_service','event_checkin','event_result'], true)
            ? signupQueueUrl($queueFilter) : '/admin/index.php';
        header('Location: ' . $returnUrl, true, 303);
        exit;
    }
} catch (DomainException $error) {
    http_response_code($error->getCode());
    $errorMessage = $error->getMessage();
}
$loggedIn = isset($_SESSION['reviewer']) && time() - $_SESSION['reviewer'] <= 3600;
$csrf = escape($_SESSION['csrf']);
$categories = $loggedIn ? categories() : [];
$settings = $loggedIn ? settings() : [];
$articles = $loggedIn ? query('SELECT * FROM articles ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) : [];
$queue = $loggedIn ? signupQueuePage($queueFilter) : [];
$alerts = $loggedIn ? signupBacklog() : [];
$coachProfiles = $loggedIn ? query('SELECT * FROM coach_profiles ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) : [];
$districtSummary = $loggedIn ? query('SELECT district,COUNT(*) AS active_coaches FROM coach_profiles WHERE active=TRUE GROUP BY district ORDER BY district')->fetchAll(PDO::FETCH_ASSOC) : [];
$venues = $loggedIn ? query('SELECT id,name FROM venue_resources ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) : [];
$venueSchedule = $loggedIn ? query('SELECT v.name,s.title,p.starts_at,p.ends_at FROM venue_schedule p
    JOIN venue_resources v ON p.venue_id=v.id JOIN service_slots s ON p.slot_id=s.id
    WHERE p.ends_at>? ORDER BY p.starts_at LIMIT 100', [chinaNow()])->fetchAll(PDO::FETCH_ASSOC) : [];
$serviceStates = SIGNUP_STATES;
$states = ['draft' => '草稿', 'pending' => '待审核', 'published' => '已发布', 'rejected' => '退回'];
?>
<!doctype html>
<html lang="zh-CN">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>运营后台</title><link rel="stylesheet" href="/assets/style.css"></head>
<body><main class="container section">
<h1>北京市全民健身公共服务管理平台 · 运营后台</h1>
<p><a href="/">返回首页</a> · <a href="/admin/district.php">区级工作人员入口</a></p>
<?php if ($errorMessage !== ''): ?><p role="alert"><?= escape($errorMessage) ?></p><?php endif ?>
<?php if (!$loggedIn): ?>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<label>审核员密码 <input type="password" name="password" required autocomplete="current-password"></label>
<button class="btn" name="operation" value="login">登录</button>
</form>
<?php else: ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>">
<button class="btn" name="operation" value="logout">退出</button></form>
<section class="section"><h2>首页、导航和页脚</h2>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<?php foreach ($settingsFields as $key => $label): ?>
<p><label><?= escape($label) ?>
<textarea name="<?= escape($key) ?>" rows="<?= $key === 'footer' ? 4 : 1 ?>"><?= escape($settings[$key] ?? '') ?></textarea>
</label></p>
<?php endforeach ?>
<button class="btn" name="operation" value="settings">保存网站设置</button>
</form></section>
<section class="section"><h2>赛事、场馆与党建活动</h2>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<label>场馆资源名称 <input name="venue_name" required maxlength="180"></label>
<button name="operation" value="create_venue">添加场馆资源</button>
</form>
<?php if ($venueSchedule): ?>
<h3>场馆排期（北京时间）</h3>
<ul><?php foreach ($venueSchedule as $entry): ?>
<li><?= escape($entry['name'].' · '.$entry['title'].' · '.$entry['starts_at'].' 至 '.$entry['ends_at']) ?></li>
<?php endforeach ?></ul>
<?php endif ?>

<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<p><label>类型 <select name="kind"><option value="event">赛事</option><option value="venue">场馆时段</option><option value="party">党建活动</option></select></label></p>
<p><label>名称 <input name="title" required maxlength="180"></label></p>
<p><label>开始时间（北京时间） <input name="starts_at" type="datetime-local" required></label></p>
<p><label>场馆资源（仅场馆时段） <select name="venue_id"><option value="">请选择</option>
<?php foreach ($venues as $venue): ?>
<option value="<?= (int)$venue['id'] ?>"><?= escape($venue['name']) ?></option>
<?php endforeach ?>
</select></label></p>
<p><label>结束时间（仅场馆时段） <input name="ends_at" type="datetime-local"></label></p>
<p><label>可批准名额 <input name="capacity" type="number" min="1" max="100000" required></label></p>
<button class="btn" name="operation" value="create_slot">开放报名或预约</button></form>
<h3 id="signup-queue">报名审核队列</h3>
<?php if ($alerts): ?>
<aside role="alert"><strong>待审核申请积压</strong><ul>
<?php foreach ($alerts as $alert): ?>
<li><a href="<?= escape(signupQueueUrl(['state'=>'pending','slot'=>$alert['id']])) ?>"><?= escape($alert['title']) ?></a>
 · 待审 <?= (int)$alert['pending'] ?> 件 · 最早已等待 <?= (int)$alert['oldest_hours'] ?> 小时</li>
<?php endforeach ?></ul></aside>
<?php endif ?>
<form method="get" action="/admin/index.php#signup-queue">
<label>状态 <select name="state"><option value="">全部状态</option>
<?php foreach ($serviceStates as $value=>$label): ?>
<option value="<?= $value ?>" <?= ($queueFilter['state'] ?? '') === $value ? 'selected' : '' ?>><?= $label ?></option>
<?php endforeach ?></select></label>
<label>时段编号 <input type="number" min="1" name="slot" value="<?= (int)($queueFilter['slot'] ?? 0) ?: '' ?>"></label>
<button>筛选</button> <a href="/admin/index.php#signup-queue">重置</a></form>
<?php if (!$queue['rows']): ?><p>当前页没有符合条件的申请。</p><?php endif ?>
<?php foreach ($queue['rows'] as $service): ?>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<input type="hidden" name="request_id" value="<?= (int)$service['id'] ?>">
<input type="hidden" name="operation" value="review_service">
<p><?= escape($service['title'] . ' · ' . $service['applicant'] . ' · ' . $serviceStates[$service['state']]) ?></p>
<?php if ($service['state'] === 'pending'): ?>
<button name="decision" value="approved">通过</button> <button name="decision" value="rejected">拒绝</button>
<?php elseif ($service['state'] === 'approved'): ?>
<?php if (!$service['checked_in_at']): ?><button name="decision" value="cancelled">取消</button><?php endif ?>
<?php endif ?>
</form>
<?php if ($service['kind'] === 'event' && $service['state'] === 'approved'): ?>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<input type="hidden" name="request_id" value="<?= (int)$service['id'] ?>">
<?php if ($service['checked_in_at']): ?>
<p>已签到 <?= escape($service['checked_in_at']) ?></p>
<label>成绩 <input name="result_text" required maxlength="160" value="<?= escape($service['result_text'] ?? '') ?>"></label>
<button name="operation" value="event_result">保存成绩</button>
<?php else: ?><button name="operation" value="event_checkin">登记签到</button><?php endif ?>
</form>
<?php endif ?>
<?php endforeach ?>
</section>
<nav aria-label="报名队列分页">
<?php if ($queue['previous']): ?><a href="<?= escape($queue['previous']) ?>">上一页</a><?php endif ?>
<?php if ($queue['next']): ?><a href="<?= escape($queue['next']) ?>">下一页</a><?php endif ?>
</nav>
<section class="section"><h2>指导员档案与积分台账</h2>
<p>核验指导员信息并确认可公开展示后，再勾选公开。积分业务编号按人去重，冲正使用新的业务编号。</p>
<?php foreach ([null, ...$coachProfiles] as $coach): ?>
<details class="card card-body" <?= $coach === null ? 'open' : '' ?>>
<summary><?= $coach ? escape($coach['public_name'] . ' · ' . $coach['district']) : '新增指导员' ?></summary>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<?php if ($coach): ?><input type="hidden" name="coach_id" value="<?= (int)$coach['id'] ?>"><?php endif ?>
<p><label>公开名称 <input name="public_name" required maxlength="80" value="<?= escape($coach['public_name'] ?? '') ?>"></label></p>
<p><label>行政区 <select name="district" required>
<?php foreach (DISTRICTS as $district): ?>
<option <?= ($coach['district'] ?? '') === $district ? 'selected' : '' ?>><?= escape($district) ?></option>
<?php endforeach ?>
</select></label></p>
<p><label>专业特长 <input name="specialty" required maxlength="160" value="<?= escape($coach['specialty'] ?? '') ?>"></label></p>
<p><label><input type="checkbox" name="active" value="1" <?= !empty($coach['active']) ? 'checked' : '' ?>>已核验，允许公开展示</label></p>
<button class="btn" name="operation" value="save_coach">保存档案</button>
</form>
<?php if ($coach): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<input type="hidden" name="coach_id" value="<?= (int)$coach['id'] ?>">
<p><label>业务编号 <input name="reference_code" required maxlength="80"></label></p>
<p><label>积分变动 <input name="delta" type="number" min="-10000" max="10000" required></label></p>
<p><label>入账依据 <input name="reason" required maxlength="160"></label></p>
<button name="operation" value="record_points">记录积分</button>
</form>
<?php endif ?>
</details>
<?php endforeach ?>
<h3>各区已公开指导员数</h3>
<?php if (!$districtSummary): ?><p>暂无已核验记录。</p><?php endif ?>
<ul><?php foreach ($districtSummary as $row): ?>
<li><?= escape($row['district']) ?>　<?= (int)$row['active_coaches'] ?> 人</li>
<?php endforeach ?></ul>
</section>
<section class="section"><h2>内容编辑与审核</h2>
<?php foreach ([null, ...$articles] as $row): ?>
<details class="card card-body" <?= $row === null ? 'open' : '' ?>>
<summary><?= $row ? escape($states[$row['state']] . ' · ' . $row['title']) : '新建内容' ?></summary>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<?php if ($row): ?>
<input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
<input type="hidden" name="version" value="<?= (int)$row['version'] ?>">
<?php endif ?>
<p><label>栏目 <select name="category_id">
<?php foreach ($categories as $category): ?>
<option value="<?= (int)$category['id'] ?>" <?= ($row['category_id'] ?? null) === $category['id'] ? 'selected' : '' ?>><?= escape($category['label']) ?></option>
<?php endforeach ?>
</select></label></p>
<p><label>标题 <input name="title" value="<?= escape($row['title'] ?? '') ?>" required maxlength="180"></label></p>
<p><label>正文 <textarea name="body" rows="5" required><?= escape($row['body'] ?? '') ?></textarea></label></p>
<p><label>媒体类型 <select name="media_kind">
<?php foreach (['none'=>'无', 'image'=>'图片', 'video'=>'视频', 'link'=>'网页'] as $kind => $label): ?>
<option value="<?= $kind ?>" <?= ($row['media_kind'] ?? 'none') === $kind ? 'selected' : '' ?>><?= $label ?></option>
<?php endforeach ?>
</select></label></p>
<p><label>HTTPS 媒体地址 <input name="media_url" type="url" value="<?= escape($row['media_url'] ?? '') ?>"></label></p>
<?php if (($row['state'] ?? '') !== 'published'): ?>
<button class="btn" name="operation" value="save">保存草稿</button>
<?php endif ?>
<?php if (in_array($row['state'] ?? '', ['draft', 'rejected'], true)): ?>
<button name="operation" value="submit">提交已保存版本</button>
<?php elseif (($row['state'] ?? '') === 'pending'): ?>
<label><input type="checkbox" name="verified" value="1">内容及统计来源已核验</label>
<button name="operation" value="publish">发布已提交版本</button>
<button name="operation" value="reject">退回</button>
<?php elseif (($row['state'] ?? '') === 'published'): ?>
<button name="operation" value="withdraw">撤回</button>
<?php endif ?>
</form></details>
<?php endforeach ?>
</section>
<?php endif ?>
<?php if ($loggedIn):
    $assignable = array_filter($coachProfiles, static fn(array $coach): bool => (bool)$coach['active']);
    $assignments = assignmentsFor(null);
    require dirname(__DIR__, 2) . '/assignment-panel.php';
endif ?>
</main></body></html>
