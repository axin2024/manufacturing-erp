<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class Genealogy extends Service
{
    public function trace(int $lot, string $direction): array
    {
        $this->requireRole('quality', 'production', 'warehouse', 'planner', 'finance');
        Value::assert(in_array($direction, ['upstream', 'downstream'], true), '追溯方向无效。');
        $record = (new StockLedger($this->db, $this->scope))->lot($lot);
        $org = $this->scope->org;
        $current = [$lot];
        $seen = [$lot => true];
        $links = $lots = $shipments = $transfers = [];
        $forward = $direction === 'downstream';
        $from = $forward ? 'input_lot_id' : 'output_lot_id';
        $to = $forward ? 'output_lot_id' : 'input_lot_id';
        while ($current !== []) {
            $next = [];
            foreach (array_chunk($current, 250) as $layer) {
                $list = implode(',', array_fill(0, count($layer), '?'));
                $rows = $this->db->rows("SELECT g.*,a.lot_code AS input_lot,b.lot_code AS output_lot,i.base_uom,
                    o.work_id,w.number AS work_number FROM lot_genealogy g
                    JOIN stock_lots a ON a.id=g.input_lot_id JOIN stock_lots b ON b.id=g.output_lot_id
                    JOIN items i ON i.id=a.item_id LEFT JOIN work_outputs o ON o.org_id=g.org_id AND o.lot_id=b.id
                    LEFT JOIN work_orders w ON w.org_id=o.org_id AND w.id=o.work_id
                    WHERE g.org_id=? AND g.$from IN ($list) ORDER BY g.$from,g.$to,g.source_kind,g.source_id", [$org, ...$layer]);
                $endpoint = $forward ? 's.lot_id' : 'r.lot_id';
                array_push($rows, ...$this->db->rows("SELECT s.org_id,s.lot_id AS input_lot_id,r.lot_id AS output_lot_id,
                    'network_receipt' AS source_kind,r.id AS source_id,r.accepted_milli AS qty_milli,
                    a.lot_code AS input_lot,b.lot_code AS output_lot,i.base_uom,s.transfer_id,NULL AS work_id,NULL AS work_number
                    FROM network_receipts r JOIN network_shipments s ON s.id=r.shipment_id AND s.org_id=r.org_id
                    JOIN stock_lots a ON a.id=s.lot_id JOIN stock_lots b ON b.id=r.lot_id JOIN items i ON i.id=a.item_id
                    WHERE r.org_id=? AND $endpoint IN ($list) AND r.accepted_milli>0 ORDER BY r.id", [$org, ...$layer]));
                foreach ($rows as $link) {
                    $id = (int) $link[$to];
                    if (!isset($seen[$id])) {
                        $next[] = $id;
                        $seen[$id] = true;
                    }
                    $links[] = $link;
                }
            }
            Value::assert(count($seen) <= 10_000 && count($links) <= 50_000, '本次追溯范围超出在线查询上限，请按成品批号拆分排查。', 409);
            $current = $next;
        }
        foreach (array_chunk(array_keys($seen), 250) as $chunk) {
            $list = implode(',', array_fill(0, count($chunk), '?'));
            $endpoint = $forward ? 's.lot_id' : 'r.lot_id';
            $owner = $forward ? 's.org_id' : 'r.org_id';
            array_push($transfers, ...$this->db->rows("SELECT s.transfer_id,s.local_ref AS shipment_ref,r.local_ref AS receipt_ref,
                a.code AS source_site,b.code AS destination_site,r.accepted_milli,i.base_uom
                FROM network_receipts r JOIN network_shipments s ON s.id=r.shipment_id JOIN network_transfer_orders t ON t.id=s.transfer_id
                JOIN network_sites a ON a.id=t.source_site JOIN network_sites b ON b.id=t.destination_site JOIN items i ON i.id=t.item_id
                WHERE $owner=? AND $endpoint IN ($list) AND r.accepted_milli>0 ORDER BY r.id", [$org,...$chunk]));
            array_push($lots, ...$this->db->rows("SELECT l.id,l.lot_code,l.received_on,l.origin_kind,i.code,i.name
                FROM stock_lots l JOIN items i ON i.id=l.item_id WHERE l.org_id=? AND l.id IN ($list) ORDER BY l.id", [$org, ...$chunk]));
            if ($forward) {
                array_push($shipments, ...$this->db->rows("SELECT s.id,s.lot_id,s.qty_milli,h.id AS shipment_id,h.number,h.dispatched_on,
                    p.code AS customer_code,p.name AS customer FROM shipment_lines s JOIN shipments h ON h.id=s.shipment_id
                    JOIN parties p ON p.id=h.customer_id WHERE s.org_id=? AND s.lot_id IN ($list) ORDER BY s.id", [$org, ...$chunk]));
            }
        }
        return ['lot' => $record, 'direction' => $direction, 'lots' => $lots, 'links' => $links, 'shipments' => $shipments, 'transfers'=>$transfers];
    }
}
