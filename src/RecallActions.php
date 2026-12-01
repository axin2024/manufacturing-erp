<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class RecallActions extends Service
{
    public function execute(string $action, array $input): array
    {
        $key = WebInput::stringParameter($input, 'request_key');
        $recall = new RecallExecution($this->db, $this->scope);
        if ($action === 'sign-delivery') {
            $line = WebInput::id($input, 'line');
            $result = $recall->signDelivery($key, $line, WebInput::stringParameter($input,'signed_on'), WebInput::stringParameter($input,'proof'));
            $shipment = $this->db->row('SELECT shipment_id FROM shipment_lines WHERE org_id=? AND id=?', [$this->scope->org,$line]);
            return ['result'=>$result,'target'=>WebView::url('shipments',(int) $shipment['shipment_id']),'message'=>'签收凭证已登记。'];
        }
        $id = WebInput::id($input, 'id');
        $accounting = new RecallAccounting($this->db, $this->scope);
        $result = match ($action) {
            'open-recall' => $recall->open($key, $id, WebInput::stringParameter($input,'opened_on'), WebInput::stringParameter($input,'reason')),
            'ack-recall' => $recall->acknowledge($key, $id, WebInput::id($input,'task'), WebInput::stringParameter($input,'proof')),
            'assign-recall' => $accounting->assign($key, $id, WebInput::id($input,'task'), WebInput::id($input,'owner'), WebInput::stringParameter($input,'due_on')),
            'cost-recall' => $accounting->cost($key, $id, WebInput::stringParameter($input,'kind'), $this->scope->currency,
                WebInput::decimal($input['amount'] ?? null, 2, FinanceLedger::MAX_AMOUNT), WebInput::stringParameter($input,'reference')),
            'close-recall' => $accounting->close($key, $id),
        };
        return ['target'=>WebView::url('recalls',$result['recall_id']), 'message'=>'召回单已更新。', 'result'=>$result];
    }
}
