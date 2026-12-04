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
    if (!in_array($kind, ['event', 'venue'], true) || $capacity > 100000
        || !$date || $date->format('Y-m-d\TH:i') !== $start || $date->format('Y-m-d H:i:s') <= chinaNow()) {
        throw new DomainException('请输入有效的业务类型、未来时间和名额。', 422);
    }
    query('INSERT INTO service_slots (kind,title,starts_at,capacity) VALUES (?,?,?,?)',
        [$kind, textField($input, 'title', 180), $date->format('Y-m-d H:i:s'), $capacity]);
}

function serviceRequest(array $input, string $kind): string
{
    $slot = positiveId($input['slot_id'] ?? null);
    $name = textField($input, 'applicant', 80);
    $code = bin2hex(random_bytes(24));
    $result = query('INSERT INTO service_requests (slot_id,applicant,lookup_hash)
        SELECT id,?,? FROM service_slots WHERE id=? AND kind=? AND starts_at>?',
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
        query('UPDATE service_requests SET state=? WHERE id=?', [$newState, $id]);
        db()->commit();
    } catch (Throwable $error) {
        db()->rollBack();
        throw $error;
    }
}
