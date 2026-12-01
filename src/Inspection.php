<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class Inspection extends Service
{
    public function decide(string $key, int $id, int $version, int $accepted, int $rejected, int $rework,
        string $date, string $reason, array $measurements = [], int $quarantine = 0): array
    {
        Value::assert($accepted >= 0 && $accepted <= Value::MAX_QUANTITY && $rejected >= 0 && $rejected <= Value::MAX_QUANTITY
            && $rework >= 0 && $rework <= Value::MAX_QUANTITY, '合格、拒收及返工数量超出范围。');
        Value::assert($quarantine >= 0 && $quarantine <= Value::MAX_QUANTITY, '隔离数量超出范围。');
        $total = Value::quantity($accepted + $rejected + $rework + $quarantine);
        Value::day($date);
        $reason = Value::text($reason, 255, '判定说明');
        return $this->mutate(fn(int $org): array => $this->replay('quality.decide', $key,
            [$id, $version, $accepted, $rejected, $rework, $date, $reason, ...($measurements === [] ? [] : [$measurements]),
                ...($quarantine === 0 ? [] : ['quarantine' => $quarantine])],
            function () use ($org, $id, $version, $accepted, $rejected, $rework, $total, $date, $reason, $measurements, $quarantine): array {
                $case = $this->caseRecord($id);
                Value::assert((int) $case['version'] === $version, '检验单已经更新，请使用当前版本。', 409);
                $plan = (new IncomingQuality($this->db, $this->scope))->plan($id);
                $values = IncomingQuality::measure($plan, $measurements, $accepted);
                Value::assert($rework === 0 || $case['source_kind'] !== 'purchase', '来料检验只支持放行或拒收。', 409);
                Value::assert($quarantine === 0 || $case['source_kind'] === 'purchase', '仅来料可在收货检验时转入隔离库存。', 409);
                $left = (int) $case['pending_milli'] - $total;
                Value::assert($left >= 0 && $case['state'] !== 'completed', '判定数量超过检验单待检数量。', 409);
                $rule = $case['rule_version'] ?? Extensions::QUALITY_DEFAULT;
                if ($rule !== Extensions::QUALITY_DEFAULT) {
                    Extensions::load()->checkDecision($rule, [
                        'case_id' => $id, 'org_id' => $org, 'source_kind' => $case['source_kind'], 'item_code' => $case['code'],
                        'lot_code' => $case['lot_code'], 'pending_milli' => (int) $case['pending_milli'], 'version' => $version,
                    ], [
                        'accepted_milli' => $accepted, 'rejected_milli' => $rejected, 'rework_milli' => $rework,
                        'measured_on' => $date, 'reason' => $reason,
                    ]);
                }
                $decision = $this->db->insert('INSERT INTO inspection_decisions
                    (org_id,case_id,version,accepted_milli,rejected_milli,rework_milli,quarantine_milli,reason,measured_on,actor_id) VALUES (?,?,?,?,?,?,?,?,?,?)',
                    [$org, $id, $version, $accepted, $rejected, $rework, $quarantine, $reason, $date, $this->scope->user]);
                $stock = new StockLedger($this->db, $this->scope);
                if ($plan !== null) {
                    $this->db->run('INSERT INTO incoming_measurements (org_id,case_id,version,values_json) VALUES (?,?,?,?)',
                        [$org,$id,$version,Value::json($values)]);
                }
                $lot = (int) $case['lot_id'];
                $location = (int) $case['location_id'];
                $movements = ['pending' => $stock->post($lot, $location, 'pending', -$total, $date, 'inspection', $decision)];
                foreach (['available' => $accepted, 'rejected' => $rejected, 'rework' => $rework, 'quarantine' => $quarantine] as $quality => $quantity) {
                    if ($quantity > 0) {
                        $movements[$quality] = $stock->post($lot, $location, $quality, $quantity, $date, 'inspection', $decision);
                    }
                }
                $child = $rework === 0 ? null : (new ReworkLedger($this->db, $this->scope))->open($case, $decision, $rework, $date);
                $state = $left === 0 ? 'completed' : 'partial';
                $this->db->run('UPDATE inspection_cases SET accepted_milli=accepted_milli+?,rejected_milli=rejected_milli+?,
                    rework_milli=rework_milli+?,quarantine_milli=quarantine_milli+?,state=?,version=version+1 WHERE org_id=? AND id=?',
                    [$accepted, $rejected, $rework, $quarantine, $state, $org, $id]);
                $result = ['inspection_id' => $id, 'decision_id' => $decision, 'version' => $version + 1, 'state' => $state,
                    'pending_milli' => $left, 'movement_ids' => $movements, 'rework_order_id' => $child];
                $this->audit('quality.decided', $id, $result + ['rule_version' => $rule]);
                return $result;
            }), 'quality');
    }

    public function details(int $id): array
    {
        $this->requireRole('quality', 'warehouse', 'production', 'buyer', 'finance');
        $result = $this->caseRecord($id, true);
        $result['plan'] = (new IncomingQuality($this->db, $this->scope))->plan($id);
        $result['dispositions'] = $this->db->rows('SELECT d.id,d.action,d.qty_milli,d.posted_on,d.reason,d.samples_json,u.name AS approver
            FROM quality_dispositions d JOIN users u ON u.id=d.approved_by WHERE d.org_id=? AND d.case_id=? ORDER BY d.id',
            [$this->scope->org,$id]);
        $result['released_milli'] = (int) $result['accepted_milli'];
        foreach ($result['dispositions'] as &$disposition) {
            if (in_array($disposition['action'], ['conditional','reinspect'], true)) {
                $result['released_milli'] += (int) $disposition['qty_milli'];
            }
            $readings = [];
            foreach (Value::fromJson($disposition['samples_json']) as $index => $value) {
                $check = $result['plan']['checks'][$index];
                $readings[] = $check['name'] . ' ' . WebView::scaled($value, 3) . ' ' . $check['unit'];
            }
            $disposition['readings'] = implode('，', $readings);
            $disposition['label'] = ['rework'=>'转返工','scrap'=>'报废','conditional'=>'有条件放行','reinspect'=>'复检放行'][$disposition['action']];
        }
        unset($disposition);
        $result['held'] = $this->db->row("SELECT COALESCE(SUM(IF(quality='quarantine',qty_milli,0)),0) AS isolated,
            COALESCE(SUM(IF(quality='rework',qty_milli,0)),0) AS rework FROM stock_balances
            WHERE org_id=? AND lot_id=? AND location_id=?", [$this->scope->org,$result['lot_id'],$result['location_id']]);
        $result['samples'] = [];
        foreach ($this->db->rows('SELECT version,values_json FROM incoming_measurements WHERE org_id=? AND case_id=? ORDER BY version',
            [$this->scope->org,$id]) as $row) {
            foreach (Value::fromJson($row['values_json']) as $index => $value) {
                $check = $result['plan']['checks'][$index];
                $result['samples'][] = ['version' => $row['version'], 'name' => $check['name'], 'unit' => $check['unit'],
                    'low_milli' => $check['low'], 'high_milli' => $check['high'], 'value_milli' => $value,
                    'result' => $value >= $check['low'] && $value <= $check['high'] ? '合格' : '超限'];
            }
        }
        $result['decisions'] = $this->db->rows('SELECT d.*,u.name AS actor,w.id AS rework_order_id
            FROM inspection_decisions d JOIN users u ON u.id=d.actor_id
            LEFT JOIN work_orders w ON w.rework_decision_id=d.id AND w.org_id=d.org_id
            WHERE d.org_id=? AND d.case_id=? ORDER BY d.version', [$this->scope->org, $id]);
        return $result;
    }

    public function cases(int $before = PHP_INT_MAX): array
    {
        $this->requireRole('quality', 'warehouse', 'production', 'buyer', 'finance');
        return $this->db->rows('SELECT c.id,l.lot_code,c.source_kind,c.source_id,c.qty_milli,c.state,c.version,c.created_at,
            c.qty_milli-c.accepted_milli-c.rejected_milli-c.rework_milli-c.quarantine_milli AS pending_milli
            FROM inspection_cases c JOIN stock_lots l ON l.id=c.lot_id WHERE c.org_id=? AND c.id<? ORDER BY c.id DESC LIMIT 51',
            [$this->scope->org, $before]);
    }

    private function caseRecord(int $id, bool $withDeliverableStock = false): array
    {
        $deliverable = $withDeliverableStock ? ",COALESCE((SELECT SUM(b.qty_milli) FROM stock_balances b
            WHERE b.org_id=c.org_id AND b.lot_id=c.lot_id AND b.quality='available'),0) AS deliverable_milli" : '';
        $row = $this->db->row('SELECT c.*,v.rule_version,l.lot_code,i.code,i.name AS item_name,i.base_uom,w.code AS location_code,
            c.qty_milli-c.accepted_milli-c.rejected_milli-c.rework_milli-c.quarantine_milli AS pending_milli' . $deliverable . ' FROM inspection_cases c
            JOIN stock_lots l ON l.id=c.lot_id JOIN items i ON i.id=l.item_id JOIN locations w ON w.id=c.location_id
            LEFT JOIN inspection_rule_versions v ON v.org_id=c.org_id AND v.case_id=c.id
            WHERE c.org_id=? AND c.id=?', [$this->scope->org, $id]);
        Value::assert($row !== null, '检验单不存在。', 404);
        return $row;
    }
}
