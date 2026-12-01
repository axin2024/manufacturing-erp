<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class InspectionLedger extends Service
{
    public function register(int $lot, int $location, string $kind, int $source, int $quantity): int
    {
        $id = $this->db->insert('INSERT INTO inspection_cases (org_id,lot_id,location_id,source_kind,source_id,qty_milli)
            VALUES (?,?,?,?,?,?)', [$this->scope->org, $lot, $location, $kind, $source, $quantity]);
        $version = Extensions::load()->qualityVersion($kind);
        if ($kind === 'purchase') {
            $this->db->run('INSERT INTO incoming_case_plans (org_id,case_id,plan_id)
                SELECT r.org_id,?,p.id FROM receipt_lines l JOIN receipts r ON r.org_id=l.org_id AND r.id=l.receipt_id
                JOIN purchase_orders o ON o.org_id=r.org_id AND o.id=r.order_id
                JOIN purchase_lines i ON i.org_id=o.org_id AND i.order_id=o.id AND i.id=l.purchase_line_id
                JOIN incoming_quality_plans p ON p.org_id=r.org_id AND p.item_id=i.item_id AND p.supplier_id=o.supplier_id
                    AND p.effective_on<=r.received_on
                WHERE l.org_id=? AND l.id=? ORDER BY p.effective_on DESC,p.id DESC LIMIT 1', [$id,$this->scope->org,$source]);
        }
        if ($version !== Extensions::QUALITY_DEFAULT) {
            $this->db->run('INSERT INTO inspection_rule_versions (org_id,case_id,rule_version) VALUES (?,?,?)',
                [$this->scope->org, $id, $version]);
        }
        $this->audit('quality.submitted', $id, ['lot_id' => $lot, 'source_kind' => $kind, 'source_id' => $source, 'rule_version' => $version]);
        return $id;
    }
}
