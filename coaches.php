<?php
declare(strict_types=1);

const DISTRICTS = [
    '东城区', '西城区', '朝阳区', '海淀区', '丰台区', '石景山区', '门头沟区', '房山区',
    '通州区', '顺义区', '昌平区', '大兴区', '怀柔区', '平谷区', '密云区', '延庆区',
];

function saveCoach(array $input, ?string $scope = null): void
{
    $district = $scope ?? textField($input, 'district', 20);
    if (!in_array($district, DISTRICTS, true)) {
        throw new DomainException('请选择有效的行政区。', 422);
    }
    $fields = [
        textField($input, 'public_name', 80), $district, textField($input, 'specialty', 160),
        (int)(($input['active'] ?? '') === '1'),
    ];
    if (isset($input['coach_id'])) {
        $id = positiveId($input['coach_id']);
        if ($scope === null) {
            query('UPDATE coach_profiles SET public_name=?,district=?,specialty=?,active=? WHERE id=?', [...$fields, $id]);
        } elseif (query('UPDATE coach_profiles SET public_name=?,specialty=?,active=FALSE WHERE id=? AND district=?',
            [$fields[0], $fields[2], $id, $scope])->rowCount() === 0
            && !query('SELECT id FROM coach_profiles WHERE id=? AND district=?', [$id, $scope])->fetchColumn()) {
            throw new DomainException('找不到本区指导员。', 404);
        }
        return;
    }
    if ($scope !== null) {
        $fields[3] = 0;
    }
    query('INSERT INTO coach_profiles (public_name,district,specialty,active) VALUES (?,?,?,?)', $fields);
}

function recordCoachPoints(array $input, ?string $scope = null): void
{
    $coach = positiveId($input['coach_id'] ?? null);
    $reference = textField($input, 'reference_code', 80);
    $reason = textField($input, 'reason', 160);
    $delta = filter_var($input['delta'] ?? null, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => -10000, 'max_range' => 10000]]);
    if (!$delta || !preg_match('/^[A-Za-z0-9_-]+$/D', $reference)) {
        throw new DomainException('请输入非零积分和有效的业务编号。', 422);
    }
    try {
        $sql = 'INSERT INTO coach_points (coach_id,reference_code,delta,reason)
            SELECT id,?,?,? FROM coach_profiles WHERE id=?';
        $params = [$reference, $delta, $reason, $coach];
        if ($scope !== null) {
            $sql .= ' AND district=?';
            $params[] = $scope;
        }
        if (query($sql, $params)->rowCount() !== 1) {
            throw new DomainException('指导员不存在。', 404);
        }
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) === 1062) {
            throw new DomainException('该业务编号的积分已入账。', 409);
        }
        throw $error;
    }
}

function publicCoaches(bool $ranking): array
{
    if ($ranking) {
        return query('SELECT c.public_name,c.district,SUM(p.delta) AS total FROM coach_profiles c
            JOIN coach_points p ON p.coach_id=c.id WHERE c.active=TRUE
            GROUP BY c.id,c.public_name,c.district HAVING SUM(p.delta)>0 ORDER BY total DESC,c.id LIMIT 100')
            ->fetchAll(PDO::FETCH_ASSOC);
    }
    return query('SELECT public_name,district,specialty FROM coach_profiles WHERE active=TRUE
        ORDER BY district,id LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
}
