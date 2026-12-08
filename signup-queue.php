<?php
declare(strict_types=1);

const SIGNUP_PAGE_SIZE = 50;
const SIGNUP_STATES = ['pending'=>'待审核', 'approved'=>'已通过', 'rejected'=>'未通过', 'cancelled'=>'已取消'];

function signupQueueFilter(array $input): array
{
    $state = $input['state'] ?? '';
    $filter = isset(SIGNUP_STATES[is_string($state) ? $state : '']) ? ['state'=>$state] : [];
    foreach (['slot', 'after', 'before'] as $key) {
        $id = filter_var($input[$key] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($id !== false) {
            $filter[$key] = $id;
        }
    }
    if (isset($filter['after'])) {
        unset($filter['before']);
    }
    return $filter;
}

function signupQueueUrl(array $filter): string
{
    return '/admin/index.php?' . http_build_query($filter) . '#signup-queue';
}

function signupQueuePage(array $filter): array
{
    $where = [];
    $params = [];
    foreach (['state'=>'r.state=?', 'slot'=>'r.slot_id=?', 'after'=>'r.id>?', 'before'=>'r.id<?'] as $key=>$condition) {
        if (isset($filter[$key])) {
            $where[] = $condition;
            $params[] = $filter[$key];
        }
    }
    $back = isset($filter['before']);
    $sql = 'SELECT r.id,r.applicant,r.state,s.title,s.starts_at,s.kind,e.checked_in_at,e.result_text
        FROM service_requests r JOIN service_slots s ON r.slot_id=s.id
        LEFT JOIN event_records e ON e.request_id=r.id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY r.id ' . ($back ? 'DESC' : 'ASC') . ' LIMIT ' . (SIGNUP_PAGE_SIZE + 1);
    $rows = query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > SIGNUP_PAGE_SIZE;
    if ($more) {
        array_pop($rows);
    }
    if ($back) {
        $rows = array_reverse($rows);
    }
    $base = array_diff_key($filter, ['before'=>true,'after'=>true]);
    return [
        'rows'=>$rows,
        'previous'=>$rows && ($back ? $more : isset($filter['after']))
            ? signupQueueUrl($base + ['before'=>$rows[0]['id']]) : null,
        'next'=>$rows && ($back ? true : $more)
            ? signupQueueUrl($base + ['after'=>$rows[array_key_last($rows)]['id']]) : null,
    ];
}

function signupBacklog(): array
{
    return query("SELECT s.id,s.title,COUNT(*) AS pending,
        TIMESTAMPDIFF(HOUR,MIN(r.created_at),CURRENT_TIMESTAMP) AS oldest_hours
        FROM service_requests r JOIN service_slots s ON s.id=r.slot_id
        WHERE r.state='pending' GROUP BY s.id,s.title
        HAVING pending>=20 OR oldest_hours>=24 ORDER BY pending DESC,s.id")->fetchAll(PDO::FETCH_ASSOC);
}
