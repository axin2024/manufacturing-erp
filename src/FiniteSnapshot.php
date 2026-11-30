<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class FiniteSnapshot extends Service
{
    public function capture(int $site, string $start, string $end, string $freeze): array
    {
        $from = FiniteCalendar::localTime($start, 'UTC');
        $to = FiniteCalendar::localTime($end, 'UTC');
        $freezeAt = FiniteCalendar::localTime($freeze, 'UTC');
        Value::assert($to > $from && $to - $from <= 31 * 86_400 && $freezeAt <= $to, '排程窗口须在 31 天内，冻结点不能超过窗口。');
        $versions = (new FiniteCalendar($this->db, $this->scope))->forHorizon($site, $from, $to);
        $calendar = $versions[0];
        $equipment = [];
        foreach ($versions as $version) {
            foreach ($version['resources'] as $id => $machine) {
                $shifts = [];
                foreach ($machine['shifts'] as [$open, $close]) {
                    $open = max($open, $version['from']);
                    $close = min($close, $version['until']);
                    if ($open < $close) {
                        $shifts[] = [$open, $close];
                    }
                }
                $machine['shifts'] = $shifts;
                $equipment[$id][] = $machine + ['from' => $version['from'], 'until' => $version['until'], 'version_id' => $version['id']];
            }
        }
        $org = $this->scope->org;
        $published = $this->db->row("SELECT id FROM finite_plans WHERE org_id=? AND site_id=? AND state='published' ORDER BY id DESC LIMIT 1", [$org, $site]);
        $base = isset($published['id']) ? (int) $published['id'] : null;
        $works = $this->db->rows("SELECT w.id,w.number,w.qty_milli,w.produced_milli,w.state,w.route_id,w.bom_id,w.starts_on,w.due_on,
            p.due_at,COALESCE(p.priority,0) AS priority FROM work_orders w
            JOIN network_work_sites ws ON ws.org_id=w.org_id AND ws.work_id=w.id AND ws.site_id=?
            LEFT JOIN finite_demand_promises p ON p.org_id=w.org_id AND p.work_id=w.id
            WHERE w.org_id=? AND w.kind<>'subcontract' AND w.state IN ('approved','released','active','paused') AND w.starts_on<=?
            ORDER BY COALESCE(p.due_at,CONCAT(w.due_on,' 23:59:59')),COALESCE(p.priority,0) DESC,w.number,w.id LIMIT 501",
            [$site, $org, gmdate('Y-m-d', $to + 86_400)]);
        Value::assert(count($works) <= 500, '工单超过 500 张，请缩小排程窗口。', 409);
        $workFields = [];
        foreach ($works as $index => $work) {
            $work['due'] = $work['due_at'] === null ? FiniteCalendar::localTime($work['due_on'] . ' 23:59:59', $calendar['time_zone'])
                : FiniteCalendar::localTime($work['due_at'], 'UTC');
            $work['not_before'] = FiniteCalendar::localTime($work['starts_on'] . ' 00:00:00', $calendar['time_zone']);
            $works[$index] = $work;
        }
        usort($works, static fn(array $a, array $b): int => [$a['due'], -$a['priority'], $a['number'], $a['id']]
            <=> [$b['due'], -$b['priority'], $b['number'], $b['id']]);
        $works = array_values(array_filter($works, static fn(array $work): bool => $work['not_before'] < $to));
        $workIds = array_column($works, 'id');
        $materials = $this->materials($site, $workIds);
        $remaining = $materials['stock'];
        foreach ($works as $work) {
            $id = (int) $work['id'];
            $needs = $materials['needs'][$id] ?? [];
            $ready = $from;
            foreach ($needs as $item => $needed) {
                if ($needed > ($remaining[$item] ?? 0)) {
                    $ready = null;
                    break;
                }
            }
            if ($ready !== null) {
                foreach ($needs as $item => $needed) {
                    $remaining[$item] = ($remaining[$item] ?? 0) - $needed;
                }
            }
            $workFields[$id] = $work + ['material_ready' => $ready];
        }
        $operations = $this->operations($workFields, $base, $freezeAt);
        $occupied = $this->occupied(array_keys($equipment), array_column($operations, 'id'), $start, $end);
        return ['calendar_id' => (int) $calendar['id'], 'calendar_versions' => array_column($versions, 'id'), 'time_zone' => $calendar['time_zone'],
            'base_id' => $base, 'start' => $from, 'end' => $to, 'equipment' => $equipment, 'operations' => $operations,
            'occupied' => $occupied, 'works' => $workFields, 'materials' => $materials];
    }

    private function materials(int $site, array $workIds): array
    {
        if ($workIds === []) {
            return ['needs' => [], 'stock' => []];
        }
        $list = implode(',', array_fill(0, count($workIds), '?'));
        $needs = $this->db->rows("SELECT work_id,item_id,plan_milli,issued_milli,returned_milli FROM work_materials
            WHERE org_id=? AND work_id IN ($list) ORDER BY work_id,item_id", [$this->scope->org, ...$workIds]);
        $requirements = [];
        foreach ($needs as $need) {
            $requirements[$need['work_id']][$need['item_id']] = max(0, (int) $need['plan_milli'] - (int) $need['issued_milli'] + (int) $need['returned_milli']);
        }
        $items = array_values(array_unique(array_column($needs, 'item_id')));
        if ($items === []) {
            return ['needs' => $requirements, 'stock' => []];
        }
        $list = implode(',', array_fill(0, count($items), '?'));
        $stocks = $this->db->rows("SELECT l.item_id,SUM(GREATEST(0,CAST(b.qty_milli AS SIGNED)-COALESCE((SELECT SUM(r.remaining_milli)
            FROM stock_reservations r WHERE r.org_id=b.org_id AND r.lot_id=b.lot_id AND r.location_id=b.location_id),0))) AS qty FROM stock_balances b
            JOIN stock_lots l ON l.org_id=b.org_id AND l.id=b.lot_id JOIN network_location_sites s ON s.org_id=b.org_id AND s.location_id=b.location_id
            WHERE b.org_id=? AND s.site_id=? AND b.quality='available' AND l.item_id IN ($list) GROUP BY l.item_id ORDER BY l.item_id",
            [$this->scope->org, $site, ...$items]);
        return ['needs' => $requirements, 'stock' => array_map('intval', array_column($stocks, 'qty', 'item_id'))];
    }

    private function operations(array $works, ?int $base, int $freezeAt): array
    {
        if ($works === []) {
            return [];
        }
        $list = implode(',', array_fill(0, count($works), '?'));
        $rows = $this->db->rows("SELECT p.id,p.work_id,p.sequence_no,p.center_id,p.label,p.standard_seconds,
            s.id AS slot_id,s.machine_id,s.starts_at,s.ends_at,a.starts_at AS actual_start,a.ends_at AS actual_end,
            d.state AS execution,d.started_at,d.state_at,d.good_milli,d.scrap_milli,d.active_seconds
            FROM work_operations p LEFT JOIN operation_slots s ON s.org_id=p.org_id AND s.operation_id=p.id AND s.active=1
            LEFT JOIN operation_actuals a ON a.org_id=p.org_id AND a.operation_id=p.id
            LEFT JOIN finite_dispatch d ON d.org_id=p.org_id AND d.operation_id=p.id AND d.plan_id=?
            WHERE p.org_id=? AND p.work_id IN ($list) ORDER BY p.work_id,p.sequence_no,p.id LIMIT 2001",
            [$base, $this->scope->org, ...array_keys($works)]);
        Value::assert(count($rows) <= 2000, '工序超过 2000 道，请缩小排程窗口。', 409);
        $operations = [];
        foreach ($rows as $row) {
            $work = $works[$row['work_id']];
            $plannedStart = $row['starts_at'] === null ? null : FiniteCalendar::localTime($row['starts_at'], 'UTC');
            $fixed = null;
            if ($plannedStart !== null && ($row['actual_start'] !== null || $row['started_at'] !== null || $plannedStart < $freezeAt)) {
                $start = $row['actual_start'] === null ? $plannedStart : FiniteCalendar::localTime($row['actual_start'], 'UTC');
                $end = FiniteCalendar::localTime($row['actual_end'] ?? $row['ends_at'], 'UTC');
                $fixed = ['machine_id' => (int) $row['machine_id'], 'start' => $start, 'end' => $end, 'slot_id' => (int) $row['slot_id']];
            }
            $operations[] = ['id' => (int) $row['id'], 'work_id' => (int) $row['work_id'], 'center_id' => (int) $row['center_id'],
                'label' => $row['label'], 'sequence' => (int) $row['sequence_no'], 'seconds' => (int) $row['standard_seconds'],
                'fixed' => $fixed, 'slot_id' => $row['slot_id'], 'execution' => $row['execution'], 'state_at' => $row['state_at'],
                'started_at' => $row['started_at'], 'good_milli' => (int) $row['good_milli'], 'scrap_milli' => (int) $row['scrap_milli'],
                'active_seconds' => (int) $row['active_seconds']]
                + array_intersect_key($work, array_flip(['number', 'priority', 'due', 'not_before', 'material_ready']));
        }
        return $operations;
    }

    private function occupied(array $equipment, array $operations, string $start, string $end): array
    {
        if ($equipment === []) {
            return [];
        }
        $list = implode(',', array_fill(0, count($equipment), '?'));
        $slots = $this->db->rows("SELECT id,operation_id,machine_id,starts_at,ends_at FROM operation_slots
            WHERE org_id=? AND active=1 AND starts_at<? AND ends_at>? AND machine_id IN ($list) ORDER BY id LIMIT 10001",
            [$this->scope->org, $end, $start, ...$equipment]);
        Value::assert(count($slots) <= 10_000, '设备占用量超过 10000，请缩小排程窗口。', 409);
        $included = array_fill_keys($operations, true);
        $occupied = [];
        foreach ($slots as $slot) {
            if (!isset($included[$slot['operation_id']])) {
                $occupied[$slot['machine_id']][] = [FiniteCalendar::localTime($slot['starts_at'], 'UTC'), FiniteCalendar::localTime($slot['ends_at'], 'UTC')];
            }
        }
        return $occupied;
    }
}
