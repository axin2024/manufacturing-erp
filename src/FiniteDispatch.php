<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class FiniteDispatch extends Service
{
    public function schedule(int $site, ?string $from = null, ?string $to = null): array
    {
        (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
        if ($from !== null && $to !== null) {
            Value::assert(Value::timestamp($from) < Value::timestamp($to), '派工查询的开始时间须早于结束时间。');
        }
        return $this->db->rows("SELECT d.*,s.starts_at,s.ends_at,m.code AS machine,w.number,w.qty_milli,o.label,o.work_id,o.sequence_no,
            c.time_zone FROM finite_dispatch d JOIN finite_plans p ON p.id=d.plan_id AND p.state='published'
            JOIN finite_calendars c ON c.id=p.calendar_id JOIN operation_slots s ON s.id=d.slot_id AND s.active=1
            JOIN machines m ON m.id=s.machine_id JOIN work_operations o ON o.id=d.operation_id JOIN work_orders w ON w.id=o.work_id
            WHERE d.org_id=? AND d.site_id=? AND (? IS NULL OR s.ends_at>?) AND (? IS NULL OR s.starts_at<?)
            ORDER BY s.starts_at,s.machine_id,o.sequence_no LIMIT 501", [$this->scope->org, $site, $from, $from, $to, $to]);
    }

    public function act(string $key, int $site, int $plan, int $operation, string $action, string $at,
        int $good = 0, int $scrap = 0, int $labor = 0, int $overhead = 0): array
    {
        $time = FiniteCalendar::localTime($at, 'UTC');
        Value::assert(in_array($action, ['start', 'pause', 'report'], true), '请选择开工、暂停或报工。');
        Value::assert($good >= 0 && $scrap >= 0 && $good <= 1_000_000_000 && $scrap <= 1_000_000_000, '合格量和报废量超出范围。');
        Value::unitPrice($labor);
        Value::unitPrice($overhead);
        return $this->mutate(function (int $org) use ($key, $site, $plan, $operation, $action, $at, $time, $good, $scrap, $labor, $overhead): array {
            (new FiniteCalendar($this->db, $this->scope))->requireSite($site);
            return $this->replay('capacity.dispatch.' . $action, $key, [$site, $plan, $operation, $at, $good, $scrap, $labor, $overhead],
                function () use ($key, $org, $site, $plan, $operation, $action, $at, $time, $good, $scrap, $labor, $overhead): array {
                    $entry = $this->active($site, $plan, $operation);
                    $ledger = new WorkOrderLedger($this->db, $this->scope);
                    $work = $ledger->order((int) $entry['work_id']);
                    Value::assert(in_array($work['state'], ['released', 'active'], true), '工单须已下达且可执行。', 409);
                    $lastAt = $entry['state_at'] ?? $entry['starts_at'];
                    Value::assert($at >= $lastAt, '实绩时间早于派工或上一次操作。', 409);
                    $state = $entry['state'];
                    $totalGood = (int) $entry['good_milli'];
                    $totalScrap = (int) $entry['scrap_milli'];
                    $seconds = (int) $entry['active_seconds'];
                    $started = $entry['started_at'];
                    if ($action === 'start') {
                        Value::assert(in_array($state, ['ready', 'paused'], true), '此工序当前不能开工。', 409);
                        $this->checkMachine($entry, $operation);
                        $this->checkPredecessors($entry, $at);
                        $state = 'running';
                        $started ??= $at;
                        $ledger->markStarted($work);
                    } elseif ($action === 'pause') {
                        Value::assert($state === 'running', '只能暂停正在运行的工序。', 409);
                        $seconds += $time - FiniteCalendar::localTime($lastAt, 'UTC');
                        $state = 'paused';
                    } else {
                        Value::assert($state === 'running', '请先按当前派工开工。', 409);
                        $planned = (int) $work['qty_milli'];
                        Value::assert($good + $scrap > 0 && $totalGood + $totalScrap + $good + $scrap <= $planned, '合格量与报废量合计超过剩余数量或未填写。', 409);
                        $totalGood += $good;
                        $totalScrap += $scrap;
                        $seconds += $time - FiniteCalendar::localTime($lastAt, 'UTC');
                        if ($totalGood + $totalScrap === $planned) {
                            (new OperationExecution($this->db, $this->scope))->report($key, $operation, $started, $at, $labor, $overhead, $plan, $seconds);
                            $state = 'completed';
                        }
                    }
                    $this->db->run('UPDATE finite_dispatch SET state=?,started_at=?,state_at=?,good_milli=?,scrap_milli=?,active_seconds=?
                        WHERE org_id=? AND plan_id=? AND operation_id=?', [$state, $started, $at, $totalGood, $totalScrap, $seconds, $org, $plan, $operation]);
                    $result = ['plan_id' => $plan, 'site_id' => $site, 'operation_id' => $operation, 'state' => $state,
                        'good_milli' => $totalGood, 'scrap_milli' => $totalScrap, 'started_at' => $started, 'state_at' => $at];
                    $this->audit('capacity.dispatch.' . $action, $operation, $result);
                    return $result;
                });
        }, 'production');
    }

    private function active(int $site, int $plan, int $operation): array
    {
        $entry = $this->db->row("SELECT d.*,s.starts_at,s.machine_id,p.work_id,p.sequence_no FROM finite_dispatch d
            JOIN finite_plans f ON f.id=d.plan_id AND f.state='published' JOIN operation_slots s ON s.id=d.slot_id AND s.active=1
            JOIN work_operations p ON p.id=d.operation_id WHERE d.org_id=? AND d.site_id=? AND d.plan_id=? AND d.operation_id=?",
            [$this->scope->org, $site, $plan, $operation]);
        Value::assert($entry !== null, '派工版本已变化或工序不属于本厂，请刷新当前派工。', 409);
        return $entry;
    }

    private function checkMachine(array $entry, int $operation): void
    {
        $busy = $this->db->row("SELECT d.operation_id FROM finite_dispatch d JOIN finite_plans f ON f.id=d.plan_id AND f.state='published'
            JOIN operation_slots s ON s.id=d.slot_id AND s.active=1 WHERE d.org_id=? AND s.machine_id=? AND d.operation_id<>?
            AND d.state IN ('running','paused') LIMIT 1", [$this->scope->org, $entry['machine_id'], $operation]);
        Value::assert($busy === null, '机台上还有未完工的工序。', 409);
    }

    private function checkPredecessors(array $entry, string $at): void
    {
        $blocking = $this->db->row('SELECT p.id FROM work_operations p LEFT JOIN operation_actuals a
            ON a.org_id=p.org_id AND a.operation_id=p.id WHERE p.org_id=? AND p.work_id=? AND p.sequence_no<?
            AND (a.id IS NULL OR a.ends_at>?) LIMIT 1', [$this->scope->org, $entry['work_id'], $entry['sequence_no'], $at]);
        Value::assert($blocking === null, '前序工序尚未完工。', 409);
    }
}
