<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class RecallWorkspace extends WorkspaceScreen
{
    public function screen(?int $id, int $before): array
    {
        $this->requireRole('quality','warehouse','sales','finance','production');
        $org = $this->scope->org;
        if ($id === null) {
            $rows = $this->db->rows('SELECT r.id,l.lot_code,r.reason,r.opened_on,r.closed_at FROM quality_recalls r
                JOIN stock_lots l ON l.id=r.root_lot WHERE r.org_id=? AND r.id<? ORDER BY r.id DESC LIMIT 51', [$org,$before]);
            $forms = [];
            if ($this->scope->can('quality')) {
                $forms[] = $this->requestForm('从缺陷批发起召回', 'open-recall', [
                    $this->field('id','原批库存记录号','number',['min'=>1]), $this->dateField('opened_on','召回日期'), $this->field('reason','缺陷原因'),
                ]);
            }
            return ['title'=>'质量召回','forms'=>$forms,'tables'=>[$this->listTable('召回记录',
                ['id'=>'召回号','lot_code'=>'原批号','reason'=>'缺陷','opened_on'=>'召回日期','closed_at'=>'结案时间'], $rows,'recalls')]];
        }
        $case = (new RecallExecution($this->db, $this->scope))->detail($id);
        $forms = [];
        $pending = [];
        $types = ['stock'=>'在库冻结','transit'=>'在途通知','delivered'=>'签收客户通知'];
        $tasks = $case['tasks'];
        foreach ($tasks as &$task) {
            $task['kind_label'] = $types[$task['kind']];
            if ($task['ack_at'] === null) {
                $pending[$task['id']] = $task['kind_label'] . ' · ' . $task['lot_code'] . ' · ' . $task['shipment_number'] . ' 行 #' . $task['line_id'];
            }
        }
        unset($task);
        if ($this->scope->can('sales','warehouse','quality','finance')) {
            $tasks = $this->scopeLinks($tasks, 'shipment_id', 'shipments');
        }
        if ($pending !== [] && $this->scope->can('sales')) {
            $forms[] = $this->requestForm('登记客户通知回执','ack-recall', [
                $this->field('task','待通知发运行','select',['options'=>$pending]), $this->field('proof','通知回执编号'),
            ], ['id'=>$id]);
        }
        if ($case['closed_at'] === null) {
            if ($this->scope->can('quality','finance')) {
                $forms[] = $this->requestForm('登记损失与追回','cost-recall', [
                    $this->field('kind','分类','select',['options'=>['rework'=>'返工费','scrap'=>'报废损失','freight'=>'物流费','recovery'=>'追回']]),
                    $this->field('amount','金额（' . $this->scope->currency . '）','number',['min'=>'0.01','step'=>'0.01']),
                    $this->field('reference','凭证编号'),
                ], ['id'=>$id]);
            }
            if ($this->scope->can('quality')) {
                if ($pending !== []) {
                    $owners = $this->db->rows("SELECT DISTINCT u.id,u.name,u.email FROM memberships m JOIN users u ON u.id=m.user_id
                        WHERE m.org_id=? AND m.enabled=1 AND u.enabled=1 AND m.role IN ('sales','admin') ORDER BY u.name,u.id", [$org]);
                    $forms[] = $this->requestForm('分派未处理数量','assign-recall', [
                        $this->field('task','待办','select',['options'=>$pending]), $this->field('owner','责任人','select',['options'=>$this->options($owners,'name','email')]),
                        $this->dateField('due_on','跟进期限'),
                    ], ['id'=>$id]);
                }
                $forms[] = $this->requestForm('结案','close-recall', [], ['id'=>$id]);
            }
        }
        $links = [];
        if ($this->scope->can('quality','warehouse','production','finance')) {
            $links[] = $this->link('追溯原批及关联工单','trace',(int) $case['root_lot']);
        }
        foreach ($case['costs'] as &$cost) {
            $cost['category'] = ['rework'=>'返工费','scrap'=>'报废损失','freight'=>'物流费','recovery'=>'追回'][$cost['kind']];
        }
        unset($cost);
        $workRows = $this->db->rows('SELECT DISTINCT w.id,w.number,l.lot_code,i.code FROM recalled_lots r
            JOIN work_outputs o ON o.org_id=r.org_id AND o.lot_id=r.lot_id JOIN work_orders w ON w.id=o.work_id
            JOIN stock_lots l ON l.id=r.lot_id JOIN items i ON i.id=l.item_id WHERE r.org_id=? AND r.recall_id=? ORDER BY w.id,l.lot_code', [$org,$id]);
        return ['title'=>'召回单 #' . $id,'parent'=>['recalls','质量召回'],'links'=>$links,'forms'=>$forms,
            'details'=>['原批号'=>$case['lot_code'],'召回原因'=>$case['reason'],'召回日期'=>$case['opened_on'],'待通知行数'=>count($pending),'结案时间'=>$case['closed_at'] ?? '办理中'],
            'tables'=>[$this->table('冻结与通知回执',['id'=>'任务号','kind_label'=>'任务','lot_code'=>'批次','shipment_number'=>'交货单','shipment_id'=>'交货记录','line_id'=>'发运行',
                'order_number'=>'销售订单','customer'=>'客户','qty_milli'=>'数量','base_uom'=>'单位','freeze_movement'=>'冻结流水','proof'=>'回执',
                'owner'=>'责任人','due_on'=>'期限','ack_at'=>'完成时间'], $tasks),
                $this->table('受影响工单',['number'=>'工单','lot_code'=>'产出批次','code'=>'物料'], $workRows),
                $this->table('损失明细',['category'=>'分类','currency'=>'币种','amount_minor'=>'金额','reference'=>'凭证'], $case['costs']),
                $this->table('净损失',['currency'=>'币种','net_minor'=>'金额'], $case['net'])]];
    }
}
