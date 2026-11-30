<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class FinitePlans extends Service
{
    public function promise(string $key, int $site, int $work, string $due, int $priority): array
    {
        Value::timestamp($due);
        Value::assert($priority >= 0 && $priority <= 1000, '优先级须为 0 至 1000。');
        return $this->mutate(function (int $org) use ($key, $site, $work, $due, $priority): array {
            (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
            return $this->replay('capacity.promise', $key, [$site, $work, $due, $priority], function () use ($org, $site, $work, $due, $priority): array {
                $record = $this->db->row('SELECT w.starts_on,w.state FROM work_orders w JOIN network_work_sites s
                    ON s.org_id=w.org_id AND s.work_id=w.id WHERE w.org_id=? AND w.id=? AND s.site_id=?', [$org, $work, $site]);
                Value::assert($record !== null, '工单不属于本厂。', 404);
                Value::assert(in_array($record['state'], ['approved', 'released'], true), '只能登记已审核且未开工工单的交期。', 409);
                $this->db->run('INSERT INTO finite_demand_promises (org_id,work_id,due_at,priority) VALUES (?,?,?,?)
                    ON DUPLICATE KEY UPDATE priority=?', [$org, $work, $due, $priority, $priority]);
                $promise = $this->db->row('SELECT due_at FROM finite_demand_promises WHERE org_id=? AND work_id=?', [$org, $work]);
                Value::assert($promise['due_at'] === $due, '原承诺已登记，请在重排中保留。', 409);
                $this->audit('capacity.promise.recorded', $work, ['site_id' => $site, 'due_at' => $due, 'priority' => $priority]);
                return ['work_id' => $work, 'due_at' => $due, 'priority' => $priority];
            });
        }, 'planner');
    }

    public function preview(string $key, int $site, string $start, string $end, string $freeze, string $reason): array
    {
        $reason = Value::text($reason, 255, '排程原因');
        return $this->mutate(function (int $org) use ($key, $site, $start, $end, $freeze, $reason): array {
            (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
            return $this->replay('capacity.plan.preview', $key, [$site, $start, $end, $freeze, $reason],
                function () use ($org, $site, $start, $end, $freeze, $reason): array {
                    $inputs = (new FiniteSnapshot($this->db, $this->scope))->capture($site, $start, $end, $freeze);
                    $result = $this->solve($inputs, []);
                    Value::assert($result !== [], '此窗口没有已批准的生产工序。', 409);
                    $plan = $this->db->insert('INSERT INTO finite_plans (org_id,site_id,calendar_id,base_id,reason,horizon_start,horizon_end,
                        freeze_until,snapshot,manual_moves,result,actor_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [$org, $site,
                        $inputs['calendar_id'], $inputs['base_id'], $reason, $start, $end, $freeze, Value::json($inputs),
                        Value::json([]), Value::json($result), $this->scope->user]);
                    $this->audit('capacity.plan.previewed', $plan, ['site_id' => $site, 'base_id' => $inputs['base_id'], 'reason' => $reason]);
                    return ['plan_id' => $plan, 'revision' => 1];
                });
        }, 'planner');
    }

    public function move(string $key, int $site, int $id, int $revision, int $operation, ?int $machine, string $start): array
    {
        $at = $machine === null ? null : FiniteCalendar::localTime($start, 'UTC');
        return $this->mutate(function () use ($key, $site, $id, $revision, $operation, $machine, $at): array {
            (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
            return $this->replay('capacity.plan.move', $key, [$site, $id, $revision, $operation, $machine, $at],
                function () use ($site, $id, $revision, $operation, $machine, $at): array {
                    $plan = $this->read($site, $id);
                    $this->expect($plan, $revision, 'candidate');
                    $this->ensureCurrent($plan);
                    $line = $plan['result'][$operation] ?? null;
                    Value::assert($line !== null && !$line['locked'], '工序已开工、冻结或不属于当前方案。', 409);
                    $moves = $plan['manual_moves'];
                    if ($machine === null) {
                        unset($moves[$operation]);
                    } else {
                        $moves[$operation] = ['machine_id' => $machine, 'start' => $at];
                    }
                    $result = $this->solve($plan['snapshot'], $moves);
                    $this->db->run('UPDATE finite_plans SET revision=revision+1,manual_moves=?,result=? WHERE id=? AND org_id=?',
                        [Value::json($moves), Value::json($result), $id, $this->scope->org]);
                    $this->audit('capacity.plan.moved', $id, ['operation_id' => $operation, 'revision' => $revision + 1, 'reason' => $result[$operation]['reason']]);
                    return ['plan_id' => $id, 'revision' => $revision + 1, 'reason' => $result[$operation]['reason']];
                });
        }, 'planner');
    }

    public function transition(string $key, int $site, int $id, int $revision, string $decision): array
    {
        [$expected, $state] = match ($decision) {
            'approve' => ['candidate', 'approved'],
            'publish' => ['approved', 'published'],
            'withdraw' => [null, 'withdrawn'],
            default => throw new BusinessError('请选择审批、发布或撤回。'),
        };
        return $this->mutate(function (int $org) use ($key, $site, $id, $revision, $decision, $expected, $state): array {
            (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
            return $this->replay('capacity.plan.' . $decision, $key, [$site, $id, $revision],
                function () use ($org, $site, $id, $revision, $decision, $expected, $state): array {
                    $plan = $this->read($site, $id);
                    if ($expected === null) {
                        Value::assert(in_array($plan['state'], ['candidate', 'approved'], true), '只能撤回未发布方案。', 409);
                    }
                    $this->expect($plan, $revision, $expected ?? $plan['state']);
                    if ($decision !== 'withdraw') {
                        $this->ensureCurrent($plan);
                        $conflicts = array_values(array_filter($plan['result'], static fn(array $line): bool => $line['reason'] !== null));
                        Value::assert($conflicts === [], '存在待处理排程约束：' . ($conflicts[0]['reason'] ?? ''), 409);
                    }
                    if ($decision === 'publish') {
                        $this->publishSlots($plan);
                    }
                    $stamp = match ($decision) {
                        'approve' => ',approved_by=?,approved_at=UTC_TIMESTAMP(6)',
                        'publish' => ',published_by=?,published_at=UTC_TIMESTAMP(6)',
                        default => '',
                    };
                    $actors = $stamp === '' ? [] : [$this->scope->user];
                    $this->db->run("UPDATE finite_plans SET state=? $stamp WHERE id=? AND org_id=?", [$state, ...$actors, $id, $org]);
                    $this->audit('capacity.plan.' . $state, $id, ['site_id' => $site, 'revision' => $revision]);
                    return ['plan_id' => $id, 'revision' => $revision, 'state' => $state];
                });
        }, $decision === 'withdraw' ? 'planner' : 'admin');
    }

    public function list(int $site): array
    {
        (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
        return $this->db->rows("SELECT id,revision,state,reason,horizon_start,horizon_end,created_at FROM finite_plans WHERE org_id=? AND site_id=?
            AND (?=1 OR state IN ('published','superseded')) ORDER BY id DESC LIMIT 50", [$this->scope->org, $site, (int) $this->scope->can('planner')]);
    }

    public function recommendations(int $site): array
    {
        $this->requireRole('planner');
        (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
        $active = $this->db->row("SELECT id FROM finite_plans WHERE org_id=? AND site_id=? AND state='published' ORDER BY id DESC LIMIT 1",
            [$this->scope->org, $site]);
        if ($active === null) {
            return [];
        }
        $plan = $this->read($site, (int) $active['id']);
        $current = (new FiniteSnapshot($this->db, $this->scope))->capture($site, $plan['horizon_start'], $plan['horizon_end'], $plan['freeze_until']);
        $conditions = [];
        if ($current['calendar_versions'] !== $plan['snapshot']['calendar_versions']) {
            $conditions[] = ['cause' => '设备班次或停机日历已更新', 'affected' => '工厂 ' . $site];
        }
        $incomplete = [];
        foreach ($current['operations'] as $op) {
            if ($op['execution'] !== 'completed') {
                $incomplete[$op['work_id']] = true;
            }
        }
        foreach ($current['works'] as $work) {
            if ($work['material_ready'] === null && isset($incomplete[$work['id']])) {
                $conditions[] = ['cause' => '当前可用物料不足', 'affected' => $work['number']];
            }
        }
        $late = $this->db->rows("SELECT w.number,o.label FROM finite_dispatch d JOIN operation_slots s ON s.id=d.slot_id AND s.active=1
            JOIN work_operations o ON o.id=d.operation_id JOIN work_orders w ON w.id=o.work_id WHERE d.org_id=? AND d.plan_id=?
            AND d.state<>'completed' AND w.state IN ('approved','released','active','paused') AND s.ends_at<UTC_TIMESTAMP()
            ORDER BY s.ends_at,d.operation_id LIMIT 50", [$this->scope->org, $plan['id']]);
        foreach ($late as $op) {
            $conditions[] = ['cause' => '工序超过计划结束时间', 'affected' => $op['number'] . ' · ' . $op['label']];
        }
        return $conditions;
    }

    public function detail(int $site, int $id): array
    {
        (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
        $plan = $this->read($site, $id);
        Value::assert($this->scope->can('planner') || in_array($plan['state'], ['published', 'superseded'], true), '本厂没有已发布的该排程。', 404);
        $plan['comparison'] = $plan['base_id'] === null ? [] : $this->read($site, (int) $plan['base_id'])['result'];
        return $plan;
    }

    private function solve(array $inputs, array $moves): array
    {
        $operations = $inputs['operations'];
        foreach ($operations as &$operation) {
            $operation['manual'] = $moves[$operation['id']] ?? null;
        }
        unset($operation);
        return (new FiniteSchedule())->build($operations, $inputs['equipment'], $inputs['occupied'], $inputs['start'], $inputs['end']);
    }

    private function read(int $site, int $id): array
    {
        $plan = $this->db->row('SELECT * FROM finite_plans WHERE org_id=? AND site_id=? AND id=?', [$this->scope->org, $site, $id]);
        Value::assert($plan !== null, '本厂没有该方案。', 404);
        foreach (['snapshot', 'manual_moves', 'result'] as $column) {
            $plan[$column] = Value::fromJson($plan[$column]);
        }
        return $plan;
    }

    private function expect(array $plan, int $revision, string $state): void
    {
        Value::assert((int) $plan['revision'] === $revision && $plan['state'] === $state, '方案版本或状态已变化，请刷新。', 409);
    }

    private function ensureCurrent(array $plan): void
    {
        $current = (new FiniteSnapshot($this->db, $this->scope))->capture((int) $plan['site_id'], $plan['horizon_start'],
            $plan['horizon_end'], $plan['freeze_until']);
        Value::assert($current == $plan['snapshot'], '日历、物料、已发布方案或报工状态已变化，请重新生成排程。', 409);
    }

    private function publishSlots(array $plan): void
    {
        $org = $this->scope->org;
        $site = (int) $plan['site_id'];
        $id = (int) $plan['id'];
        $base = $plan['base_id'];
        $operations = array_column($plan['snapshot']['operations'], null, 'id');
        if ($base !== null) {
            $this->db->run("UPDATE finite_plans SET state='superseded' WHERE org_id=? AND site_id=? AND id=?", [$org, $site, $base]);
        }
        foreach ($plan['result'] as $line) {
            $operation = $line['operation_id'];
            $facts = $operations[$operation];
            $slot = $line['slot_id'] ?? null;
            if ($slot === null) {
                $this->db->run('UPDATE operation_slots SET active=0 WHERE org_id=? AND operation_id=? AND active=1', [$org, $operation]);
                $slot = $this->db->insert('INSERT INTO operation_slots (org_id,operation_id,machine_id,starts_at,ends_at,actor_id) VALUES (?,?,?,?,?,?)',
                    [$org, $operation, $line['machine_id'], gmdate('Y-m-d H:i:s', $line['start']), gmdate('Y-m-d H:i:s', $line['end']), $this->scope->user]);
            }
            $state = $facts['execution'] ?? ($facts['fixed'] !== null && $this->db->row('SELECT id FROM operation_actuals WHERE org_id=? AND operation_id=?',
                [$org, $operation]) !== null ? 'completed' : 'ready');
            $this->db->run('INSERT INTO finite_dispatch (org_id,site_id,plan_id,operation_id,slot_id,state,started_at,state_at,good_milli,scrap_milli,active_seconds)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$org, $site, $id, $operation, $slot, $state, $facts['started_at'], $facts['state_at'],
                $facts['good_milli'], $facts['scrap_milli'], $facts['active_seconds']]);
        }
        if ($base !== null) {
            $this->db->run("INSERT INTO finite_dispatch (org_id,site_id,plan_id,operation_id,slot_id,state,started_at,state_at,good_milli,scrap_milli,active_seconds)
                SELECT d.org_id,d.site_id,?,d.operation_id,d.slot_id,d.state,d.started_at,d.state_at,d.good_milli,d.scrap_milli,d.active_seconds
                FROM finite_dispatch d JOIN work_operations o ON o.org_id=d.org_id AND o.id=d.operation_id
                JOIN work_orders w ON w.org_id=o.org_id AND w.id=o.work_id AND w.state IN ('approved','released','active','paused')
                LEFT JOIN finite_dispatch replacement ON replacement.plan_id=? AND replacement.operation_id=d.operation_id
                WHERE d.org_id=? AND d.plan_id=? AND replacement.plan_id IS NULL", [$id, $id, $org, $base]);
        }
    }
}
