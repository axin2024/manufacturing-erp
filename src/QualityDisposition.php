<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class QualityDisposition extends Service
{
    public function authorize(int $site, int $user, bool $enabled): void
    {
        $this->mutate(function (int $org) use ($site, $user, $enabled): void {
            Value::assert($this->db->row('SELECT id FROM network_sites WHERE org_id=? AND id=?', [$org,$site]) !== null, '工厂不存在。', 404);
            if ($enabled) {
                Value::assert((new Identity($this->db))->scope($user, $org)->can('quality'), '需要质量岗位。', 409);
                $this->db->run('INSERT INTO quality_site_officers VALUES (?,?,?) ON DUPLICATE KEY UPDATE user_id=user_id', [$org,$site,$user]);
            } else {
                $this->db->run('DELETE FROM quality_site_officers WHERE org_id=? AND site_id=? AND user_id=?', [$org,$site,$user]);
            }
            $this->audit('quality.site.authorized', $site, ['user_id' => $user, 'enabled' => $enabled]);
        }, 'admin');
    }

    public function apply(string $key, int $id, string $action, int $quantity, string $day, string $reason, array $samples = []): array
    {
        Value::assert(in_array($action, ['rework','scrap','conditional','reinspect'], true), '处置方式无效。');
        Value::quantity($quantity);
        Value::day($day);
        $reason = Value::text($reason, 255, '处置依据');
        return $this->mutate(function (int $org) use ($key,$id,$action,$quantity,$day,$reason,$samples): array {
            $case = $this->db->row("SELECT c.lot_id,c.location_id,m.site_id FROM inspection_cases c
                LEFT JOIN network_location_sites m ON m.org_id=c.org_id AND m.location_id=c.location_id
                WHERE c.org_id=? AND c.id=? AND c.source_kind='purchase'", [$org,$id]);
            Value::assert($case !== null, '来料检验单不存在。', 404);
            $site = $case['site_id'] === null ? null : (int) $case['site_id'];
            Value::assert($this->scope->plant === null || $this->scope->plant === $site, '当前工厂无权处置此批。', 403);
            $actor = (new Identity($this->db))->scope($this->scope->user, $org);
            if (!$actor->can('admin')) {
                $authorized = $site === null
                    ? $this->db->row('SELECT id FROM network_sites WHERE org_id=? LIMIT 1', [$org]) === null
                    : $this->db->row('SELECT user_id FROM quality_site_officers WHERE org_id=? AND site_id=? AND user_id=?',
                        [$org,$site,$actor->user]) !== null;
                Value::assert($authorized, '未获得该库位所属工厂的质量处置权。', 403);
            }
            return $this->replay('quality.disposition', $key, [$id,$action,$quantity,$day,$reason,$samples],
                function () use ($org,$id,$case,$action,$quantity,$day,$reason,$samples): array {
                    $plan = $action === 'reinspect' ? (new IncomingQuality($this->db, $this->scope))->plan($id) : null;
                    $measured = IncomingQuality::measure($plan, $samples, $quantity);
                    $entry = $this->db->insert('INSERT INTO quality_dispositions (org_id,case_id,action,qty_milli,approved_by,posted_on,reason,samples_json)
                        VALUES (?,?,?,?,?,?,?,?)', [$org,$id,$action,$quantity,$this->scope->user,$day,$reason,Value::json($measured)]);
                    $lot = (int) $case['lot_id'];
                    $location = (int) $case['location_id'];
                    $stock = new StockLedger($this->db, $this->scope);
                    $loss = $action === 'scrap' ? (new StockValuation($this->db, $this->scope))->take($lot, $quantity) : 0;
                    $out = $stock->post($lot, $location, $action === 'reinspect' ? 'rework' : 'quarantine', -$quantity, $day, 'quality_disposition', $entry);
                    $in = null;
                    if ($action !== 'scrap') {
                        $in = $stock->post($lot, $location, $action === 'rework' ? 'rework' : 'available', $quantity, $day, 'quality_disposition', $entry);
                    }
                    $journal = (new FinanceLedger($this->db, $this->scope))->move('quality_scrap', $entry, $day, $reason, 'MATERIAL_LOSS', 'STOCK', $loss);
                    $result = ['inspection_id' => $id, 'disposition_id' => $entry, 'out_id' => $out, 'in_id' => $in, 'journal_id' => $journal];
                    $this->audit('quality.disposed', $entry, $result + ['action' => $action, 'quantity' => $quantity]);
                    return $result;
                });
        }, 'quality');
    }
}
