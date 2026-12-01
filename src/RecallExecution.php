<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class RecallExecution extends Service
{
    public function signDelivery(string $key, int $line, string $day, string $proof): array
    {
        Value::day($day);
        $proof = Value::text($proof, 200, '签收凭证');
        return $this->mutate(fn(int $org): array => $this->replay('delivery.signed', $key, [$line,$day,$proof],
            function () use ($org,$line,$day,$proof): array {
                $row = $this->db->row('SELECT s.dispatched_on FROM shipment_lines l JOIN shipments s ON s.id=l.shipment_id
                    WHERE l.org_id=? AND l.id=?', [$org,$line]);
                Value::assert($row !== null, '发运行不存在。', 404);
                Value::assert($day >= $row['dispatched_on'], '签收日期早于发运日。');
                Value::assert($this->db->row('SELECT line_id FROM delivery_signatures WHERE org_id=? AND line_id=?', [$org,$line]) === null,
                    '该发运行已有签收凭证。', 409);
                $this->db->run('INSERT INTO delivery_signatures VALUES (?,?,?,?,?)', [$org,$line,$day,$proof,$this->scope->user]);
                $this->audit('delivery.signed', $line, ['signed_on'=>$day,'proof'=>$proof]);
                return ['line_id'=>$line,'signed_on'=>$day];
            }), 'sales','warehouse');
    }

    public function open(string $key, int $lot, string $day, string $reason): array
    {
        Value::day($day);
        $reason = Value::text($reason, 255, '召回原因');
        return $this->mutate(fn(int $org): array => $this->replay('recall.open', $key, [$lot,$day,$reason],
            function () use ($org,$lot,$day,$reason): array {
                $trace = (new Genealogy($this->db, $this->scope))->trace($lot, 'downstream');
                $id = $this->db->insert('INSERT INTO quality_recalls (org_id,root_lot,opened_on,reason,opened_by) VALUES (?,?,?,?,?)',
                    [$org,$lot,$day,$reason,$this->scope->user]);
                foreach ($trace['lots'] as $affected) {
                    $batch = (int) $affected['id'];
                    Value::assert($day >= $affected['received_on'], '召回日期早于受影响批次的入库日。');
                    Value::assert($this->db->row('SELECT recall_id FROM recalled_lots WHERE org_id=? AND lot_id=?', [$org,$batch]) === null,
                        '受影响批次已经关联召回单，请从已有召回单续办。', 409);
                    $this->db->run('INSERT INTO recalled_lots VALUES (?,?,?)', [$org,$batch,$id]);
                    $this->freeze($org,$id,$batch,$day);
                }
                foreach ($trace['shipments'] as $shipment) {
                    Value::assert($day >= $shipment['dispatched_on'], '召回日期早于已发生的发运。');
                    $signed = $this->db->row('SELECT signed_on FROM delivery_signatures WHERE org_id=? AND line_id=? AND signed_on<=?',
                        [$org,$shipment['id'],$day]);
                    $this->db->run('INSERT INTO recall_tasks (org_id,recall_id,lot_id,line_id,kind,qty_milli) VALUES (?,?,?,?,?,?)',
                        [$org,$id,$shipment['lot_id'],$shipment['id'],$signed === null ? 'transit' : 'delivered',$shipment['qty_milli']]);
                }
                $this->audit('recall.opened', $id, ['lot_id'=>$lot,'lot_count'=>count($trace['lots'])]);
                return ['recall_id'=>$id,'root_lot'=>$lot];
            }), 'quality');
    }

    private function freeze(int $org, int $id, int $lot, string $day): void
    {
        foreach ($this->db->rows('SELECT id,demand_id,remaining_milli FROM stock_reservations WHERE org_id=? AND lot_id=? AND remaining_milli>0',
            [$org,$lot]) as $reservation) {
            $this->db->run('UPDATE sales_demands SET allocated_milli=allocated_milli-? WHERE org_id=? AND id=?',
                [$reservation['remaining_milli'],$org,$reservation['demand_id']]);
            $this->db->run('UPDATE stock_reservations SET remaining_milli=0 WHERE org_id=? AND id=?', [$org,$reservation['id']]);
            $this->audit('recall.reservation_released', (int) $reservation['id'], ['recall_id'=>$id,'qty_milli'=>$reservation['remaining_milli']]);
        }
        $stock = new StockLedger($this->db, $this->scope);
        foreach ($this->db->rows("SELECT location_id,qty_milli FROM stock_balances WHERE org_id=? AND lot_id=? AND quality='available' AND qty_milli>0",
            [$org,$lot]) as $row) {
            $qty = (int) $row['qty_milli'];
            $location = (int) $row['location_id'];
            $stock->post($lot, $location, 'available', -$qty, $day, 'recall_freeze', $id);
            $movement = $stock->post($lot, $location, 'recall', $qty, $day, 'recall_freeze', $id);
            $this->db->run("INSERT INTO recall_tasks (org_id,recall_id,lot_id,location_id,kind,qty_milli,freeze_movement,ack_by,ack_at)
                VALUES (?,?,?,?,'stock',?,?,?,UTC_TIMESTAMP())", [$org,$id,$lot,$location,$qty,$movement,$this->scope->user]);
        }
    }

    public function acknowledge(string $key, int $id, int $task, string $proof): array
    {
        $proof = Value::text($proof, 200, '通知回执');
        return $this->mutate(fn(int $org): array => $this->replay('recall.ack', $key, [$id,$task,$proof],
            function () use ($org,$id,$task,$proof): array {
                $row = $this->db->row('SELECT line_id,ack_at FROM recall_tasks WHERE org_id=? AND recall_id=? AND id=?', [$org,$id,$task]);
                Value::assert($row !== null && $row['line_id'] !== null, '发运通知任务不存在。', 404);
                Value::assert($row['ack_at'] === null, '此通知已登记回执。', 409);
                $this->db->run('UPDATE recall_tasks SET proof=?,ack_by=?,ack_at=UTC_TIMESTAMP() WHERE id=? AND org_id=?',
                    [$proof,$this->scope->user,$task,$org]);
                $this->audit('recall.acknowledged', $task, ['recall_id'=>$id,'line_id'=>$row['line_id']]);
                return ['recall_id'=>$id,'task_id'=>$task,'line_id'=>$row['line_id']];
            }), 'sales');
    }

    public function detail(int $id): array
    {
        $this->requireRole('quality','sales','warehouse','finance','production');
        $org = $this->scope->org;
        $row = $this->db->row('SELECT c.*,l.lot_code FROM quality_recalls c JOIN stock_lots l ON l.id=c.root_lot WHERE c.org_id=? AND c.id=?', [$org,$id]);
        Value::assert($row !== null, '召回单不存在。', 404);
        $row['tasks'] = $this->db->rows('SELECT t.*,l.lot_code,i.code AS item,i.base_uom,s.shipment_id,h.number AS shipment_number,
            d.number AS order_number,p.name AS customer,o.name AS owner FROM recall_tasks t JOIN stock_lots l ON l.id=t.lot_id JOIN items i ON i.id=l.item_id
            LEFT JOIN shipment_lines s ON s.id=t.line_id LEFT JOIN shipments h ON h.id=s.shipment_id LEFT JOIN parties p ON p.id=h.customer_id
            LEFT JOIN sales_demands v ON v.id=s.demand_id LEFT JOIN sales_lines n ON n.id=v.line_id LEFT JOIN sales_orders d ON d.id=n.order_id
            LEFT JOIN users o ON o.id=t.owner_id WHERE t.org_id=? AND t.recall_id=? ORDER BY t.id', [$org,$id]);
        $row['pending'] = array_values(array_filter($row['tasks'], static fn(array $t): bool => $t['ack_at'] === null));
        $row['costs'] = $this->db->rows('SELECT kind,currency,amount_minor,reference FROM recall_costs WHERE org_id=? AND recall_id=? ORDER BY id', [$org,$id]);
        $row['net'] = $this->db->rows("SELECT currency,SUM(CAST(amount_minor AS SIGNED)*IF(kind='recovery',-1,1)) AS net_minor
            FROM recall_costs WHERE org_id=? AND recall_id=? GROUP BY currency ORDER BY currency", [$org,$id]);
        return $row;
    }
}
