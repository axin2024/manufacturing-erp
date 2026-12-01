<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class RecallAccounting extends Service
{
    private function openCase(int $org, int $id): array
    {
        $case = $this->db->row('SELECT opened_on,closed_at FROM quality_recalls WHERE org_id=? AND id=?', [$org,$id]);
        Value::assert($case !== null, '召回单不存在。', 404);
        Value::assert($case['closed_at'] === null, '召回单已结案。', 409);
        return $case;
    }

    public function cost(string $key, int $id, string $kind, string $currency, int $amount, string $reference): array
    {
        Value::assert(in_array($kind, ['rework','scrap','freight','recovery'], true), '损失分类无效。');
        Value::assert($amount > 0 && $amount <= FinanceLedger::MAX_AMOUNT, '金额超出范围。');
        Value::assert($currency === $this->scope->currency, '请按本账套币种登记费用。');
        $reference = Value::text($reference, 120, '凭证编号');
        return $this->mutate(fn(int $org): array => $this->replay('recall.cost', $key, [$id,$kind,$currency,$amount,$reference],
            function () use ($org,$id,$kind,$currency,$amount,$reference): array {
                $this->openCase($org,$id);
                Value::assert($this->db->row('SELECT id FROM recall_costs WHERE org_id=? AND recall_id=? AND kind=? AND reference=?',
                    [$org,$id,$kind,$reference]) === null, '凭证已登记。', 409);
                $entry = $this->db->insert('INSERT INTO recall_costs (org_id,recall_id,kind,currency,amount_minor,reference,actor_id)
                    VALUES (?,?,?,?,?,?,?)', [$org,$id,$kind,$currency,$amount,$reference,$this->scope->user]);
                $this->audit('recall.cost', $entry, ['recall_id'=>$id,'amount_minor'=>$amount,'currency'=>$currency]);
                return ['recall_id'=>$id,'entry_id'=>$entry];
            }), 'quality','finance');
    }

    public function assign(string $key, int $id, int $task, int $owner, string $due): array
    {
        Value::day($due);
        return $this->mutate(fn(int $org): array => $this->replay('recall.assign', $key, [$id,$task,$owner,$due],
            function () use ($org,$id,$task,$owner,$due): array {
                $case = $this->openCase($org,$id);
                Value::assert($due >= $case['opened_on'], '期限须在召回日期或之后。');
                Value::assert((new Identity($this->db))->scope($owner,$org)->can('sales'), '责任人需要客服或销售权限。');
                $row = $this->db->row('SELECT ack_at FROM recall_tasks WHERE org_id=? AND recall_id=? AND id=?', [$org,$id,$task]);
                Value::assert($row !== null && $row['ack_at'] === null, '请选择本单未处理的任务。', 409);
                $this->db->run('UPDATE recall_tasks SET owner_id=?,due_on=? WHERE org_id=? AND id=?', [$owner,$due,$org,$task]);
                $this->audit('recall.assigned', $task, ['owner'=>$owner,'due_on'=>$due,'recall_id'=>$id]);
                return ['recall_id'=>$id,'task_id'=>$task,'owner_id'=>$owner];
            }), 'quality');
    }

    public function close(string $key, int $id): array
    {
        return $this->mutate(fn(int $org): array => $this->replay('recall.close', $key, [$id], function () use ($org,$id): array {
            $this->openCase($org,$id);
            Value::assert($this->db->row('SELECT id FROM recall_tasks WHERE org_id=? AND recall_id=? AND ack_at IS NULL
                AND (owner_id IS NULL OR due_on IS NULL) LIMIT 1', [$org,$id]) === null, '尚有未指定责任人和期限的任务。', 409);
            $this->db->run('UPDATE quality_recalls SET closed_at=UTC_TIMESTAMP(),closed_by=? WHERE org_id=? AND id=?', [$this->scope->user,$org,$id]);
            $this->audit('recall.closed', $id, []);
            return ['recall_id'=>$id];
        }), 'quality');
    }
}
