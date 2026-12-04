<?php
declare(strict_types=1);

const ASSIGNMENT_STATES = [
    'assigned'=>'待接单', 'accepted'=>'已接单', 'declined'=>'已退单',
    'reported'=>'待确认', 'completed'=>'已完成', 'cancelled'=>'已取消',
];

function assignCoach(array $input, ?string $district): string
{
    $coachId = positiveId($input['coach_id'] ?? null);
    $schedule = textField($input, 'scheduled_at', 16);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $schedule, new DateTimeZone('Asia/Shanghai'));
    if (!$date || $date->format('Y-m-d\TH:i') !== $schedule || $date->format('Y-m-d H:i:s') <= chinaNow()) {
        throw new DomainException('请选择未来的服务时间。', 422);
    }
    $code = bin2hex(random_bytes(24));
    $sql = 'INSERT INTO coach_assignments (coach_id,district,title,details,scheduled_at,token_hash)
        SELECT id,district,?,?,?,? FROM coach_profiles WHERE id=? AND active=TRUE';
    $params = [textField($input, 'assignment_title', 180), textField($input, 'assignment_details', 500),
        $date->format('Y-m-d H:i:s'), hash('sha256', $code), $coachId];
    if ($district !== null) {
        $sql .= ' AND district=?';
        $params[] = $district;
    }
    if (query($sql, $params)->rowCount() !== 1) {
        throw new DomainException('请选择有权限管理且已核验的指导员。', 404);
    }
    return $code;
}

function manageAssignment(int $id, string $action, ?string $district): void
{
    [$state, $condition] = match ($action) {
        'assignment_complete' => ['completed', "state='reported'"],
        'assignment_cancel' => ['cancelled', "state IN ('assigned','accepted')"],
        default => throw new DomainException('操作无效。', 422),
    };
    $params = [$state, $id];
    $sql = "UPDATE coach_assignments SET state=? WHERE id=? AND $condition";
    if ($district !== null) {
        $sql .= ' AND district=?';
        $params[] = $district;
    }
    if (query($sql, $params)->rowCount() !== 1) {
        throw new DomainException('无权操作此派单，或派单状态已变化。', 409);
    }
}

function assignmentsFor(?string $district): array
{
    $sql = 'SELECT a.id,a.title,a.scheduled_at,a.state,a.report,a.district,c.public_name
        FROM coach_assignments a JOIN coach_profiles c ON c.id=a.coach_id';
    $params = [];
    if ($district !== null) {
        $sql .= ' WHERE a.district=?';
        $params[] = $district;
    }
    return query($sql . ' ORDER BY a.id DESC LIMIT 100', $params)->fetchAll(PDO::FETCH_ASSOC);
}
