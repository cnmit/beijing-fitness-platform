<section class="section"><h2>指导员派单</h2>
<?php if ($assignmentCode): ?>
<p role="status">派单已创建。请私下将以下一次展示的查询码交给指定指导员：</p>
<p><strong><?= escape($assignmentCode) ?></strong></p>
<?php endif ?>
<p><a href="/assignment.php">指导员接单入口</a></p>
<?php if ($assignable): ?>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<p><label>指导员 <select name="coach_id"><?php foreach ($assignable as $coach): ?>
<option value="<?= (int)$coach['id'] ?>"><?= escape($coach['district'].' · '.$coach['public_name']) ?></option>
<?php endforeach ?></select></label></p>
<p><label>服务事项 <input required name="assignment_title" maxlength="180"></label></p>
<p><label>服务说明 <textarea required name="assignment_details" maxlength="500"></textarea></label></p>
<p><label>服务时间（北京时间） <input required name="scheduled_at" type="datetime-local"></label></p>
<button name="operation" value="assignment_create">创建派单</button>
</form>
<?php else: ?><p>暂无可派单的已核验指导员。</p><?php endif ?>
<?php foreach ($assignments as $job): ?>
<form method="post" class="card card-body">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<input type="hidden" name="assignment_id" value="<?= (int)$job['id'] ?>">
<p><?= escape($job['title'].' · '.$job['district'].' · '.$job['public_name'].' · '.$job['scheduled_at'].' · '.ASSIGNMENT_STATES[$job['state']]) ?></p>
<?php if ($job['report'] !== null): ?><p><?= escape($job['report']) ?></p><?php endif ?>
<?php if ($job['state'] === 'reported'): ?>
<button name="operation" value="assignment_complete">确认完成</button>
<?php elseif (in_array($job['state'], ['assigned','accepted'], true)): ?>
<button name="operation" value="assignment_cancel">取消派单</button>
<?php endif ?>
</form>
<?php endforeach ?>
</section>
