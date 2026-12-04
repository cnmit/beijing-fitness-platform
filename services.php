<?php
declare(strict_types=1);

function chinaNow(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s');
}

function createSlot(array $input): void
{
    $kind = $input['kind'] ?? '';
    $capacity = positiveId($input['capacity'] ?? null);
    $start = $input['starts_at'] ?? '';
    $date = is_string($start)
        ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $start, new DateTimeZone('Asia/Shanghai'))
        : false;
    if (!in_array($kind, ['event', 'venue', 'party'], true) || $capacity > 100000
        || !$date || $date->format('Y-m-d\TH:i') !== $start || $date->format('Y-m-d H:i:s') <= chinaNow()) {
        throw new DomainException('请输入有效的业务类型、未来时间和名额。', 422);
    }
    $title = textField($input, 'title', 180);
    $venue = null;
    $end = null;
    if ($kind === 'venue') {
        $venue = positiveId($input['venue_id'] ?? null);
        $endInput = textField($input, 'ends_at', 16);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $endInput, new DateTimeZone('Asia/Shanghai'));
        if (!$end || $end->format('Y-m-d\TH:i') !== $endInput || $end <= $date) {
            throw new DomainException('场馆结束时间须晚于开始时间。', 422);
        }
    }
    db()->beginTransaction();
    try {
        if ($venue !== null) {
            if (!query('SELECT id FROM venue_resources WHERE id=? FOR UPDATE', [$venue])->fetchColumn()) {
                throw new DomainException('场馆资源不存在。', 422);
            }
            if (query('SELECT slot_id FROM venue_schedule WHERE venue_id=? AND starts_at<? AND ends_at>? LIMIT 1 FOR UPDATE',
                [$venue, $end->format('Y-m-d H:i:s'), $date->format('Y-m-d H:i:s')])->fetchColumn()) {
                throw new DomainException('该场馆已有重叠时段。', 409);
            }
        }
        query('INSERT INTO service_slots (kind,title,starts_at,capacity) VALUES (?,?,?,?)',
            [$kind === 'party' ? 'event' : $kind, $title, $date->format('Y-m-d H:i:s'), $capacity]);
        if ($venue !== null) {
            query('INSERT INTO venue_schedule (slot_id,venue_id,starts_at,ends_at) VALUES (?,?,?,?)',
                [db()->lastInsertId(), $venue, $date->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]);
        }
        if ($kind === 'party') {
            query('INSERT INTO party_activity_slots (slot_id) VALUES (?)', [db()->lastInsertId()]);
        }
        db()->commit();
    } catch (Throwable $error) {
        db()->rollBack();
        throw $error;
    }
}

function serviceRequest(array $input, string $kind): string
{
    $slot = positiveId($input['slot_id'] ?? null);
    $name = textField($input, 'applicant', 80);
    $code = bin2hex(random_bytes(24));
    $result = query("INSERT INTO service_requests (slot_id,applicant,lookup_hash)
        SELECT s.id,?,? FROM service_slots s LEFT JOIN party_activity_slots p ON p.slot_id=s.id
        WHERE s.id=? AND CASE WHEN p.slot_id IS NULL THEN s.kind ELSE 'party' END=? AND s.starts_at>?",
        [$name, hash('sha256', $code), $slot, $kind, chinaNow()]);
    if ($result->rowCount() !== 1) {
        throw new DomainException('此活动或场馆时段已结束或不存在。', 409);
    }
    return $code;
}

function reviewServiceRequest(int $id, string $newState): void
{
    db()->beginTransaction();
    try {
        $slotId = query('SELECT slot_id FROM service_requests WHERE id=?', [$id])->fetchColumn();
        if (!$slotId) {
            throw new DomainException('未找到申请。', 404);
        }
        $slot = query('SELECT capacity,starts_at FROM service_slots WHERE id=? FOR UPDATE', [$slotId])
            ->fetch(PDO::FETCH_ASSOC);
        $state = query('SELECT state FROM service_requests WHERE id=? FOR UPDATE', [$id])->fetchColumn();
        if (!in_array([$state, $newState], [['pending','approved'], ['pending','rejected'], ['approved','cancelled']], true)) {
            throw new DomainException('申请状态已变化。', 409);
        }
        if ($newState === 'approved') {
            $approved = query("SELECT id FROM service_requests WHERE slot_id=? AND state='approved' FOR UPDATE",
                [$slotId])->fetchAll(PDO::FETCH_COLUMN);
            if ($slot['starts_at'] <= chinaNow() || count($approved) >= (int)$slot['capacity']) {
                throw new DomainException('时段已结束或名额已满。', 409);
            }
        }
        if ($newState === 'cancelled' && query('SELECT request_id FROM event_records WHERE request_id=?', [$id])->fetchColumn()) {
            throw new DomainException('已签到的赛事报名不能取消。', 409);
        }
        query('UPDATE service_requests SET state=? WHERE id=?', [$newState, $id]);
        db()->commit();
    } catch (Throwable $error) {
        db()->rollBack();
        throw $error;
    }
}

function recordEventProgress(int $requestId, string $action, array $input): void
{
    db()->beginTransaction();
    try {
        $request = query(
            'SELECT r.state,s.kind FROM service_requests r JOIN service_slots s ON s.id=r.slot_id WHERE r.id=? FOR UPDATE',
            [$requestId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$request || $request['state'] !== 'approved' || $request['kind'] !== 'event') {
            throw new DomainException('只有已通过的赛事报名可以登记签到和成绩。', 409);
        }
        if ($action === 'event_checkin') {
            query('INSERT INTO event_records (request_id,checked_in_at) VALUES (?,?) ON DUPLICATE KEY UPDATE request_id=request_id',
                [$requestId, chinaNow()]);
        } else {
            if (!query('SELECT request_id FROM event_records WHERE request_id=?', [$requestId])->fetchColumn()) {
                throw new DomainException('请先登记签到。', 409);
            }
            query('UPDATE event_records SET result_text=? WHERE request_id=?',
                [textField($input, 'result_text', 160), $requestId]);
        }
        db()->commit();
    } catch (Throwable $error) {
        db()->rollBack();
        throw $error;
    }
}

function createVenueResource(array $input): void
{
    try {
        query('INSERT INTO venue_resources (name) VALUES (?)', [textField($input, 'venue_name', 180)]);
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) === 1062) {
            throw new DomainException('该场馆资源已存在。', 409);
        }
        throw $error;
    }
}
