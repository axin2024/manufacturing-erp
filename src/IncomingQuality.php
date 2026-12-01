<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class IncomingQuality extends Service
{
    public function publish(string $key, int $item, int $supplier, string $revision, string $day, array $checks): array
    {
        $revision = Value::code($revision, '方案版本');
        Value::day($day);
        Value::assert(array_is_list($checks) && count($checks) >= 1 && count($checks) <= 32, '每个方案需要 1 至 32 个抽检项。');
        $standards = [];
        foreach ($checks as $check) {
            Value::assert(is_array($check), '抽检项格式无效。');
            $name = WebInput::text($check['name'] ?? null, '抽检项', 100);
            $unit = WebInput::text($check['unit'] ?? null, '测量单位', 24);
            $low = WebInput::decimal($check['low'] ?? null, 3, Value::MAX_QUANTITY, true);
            $high = WebInput::decimal($check['high'] ?? null, 3, Value::MAX_QUANTITY, true);
            Value::assert($low <= $high && !in_array($name, array_column($standards, 'name'), true), '请核对重复抽检项或倒置的界限。');
            $standards[] = compact('name', 'unit', 'low', 'high');
        }
        return $this->mutate(fn(int $org): array => $this->replay('incoming.plan', $key, [$item,$supplier,$revision,$day,$standards],
            function () use ($org,$item,$supplier,$revision,$day,$standards): array {
                $this->organizationItem($item);
                $this->party($supplier, 'supplier');
                $prior = $this->db->row('SELECT id FROM incoming_quality_plans WHERE org_id=? AND item_id=? AND supplier_id=? AND revision=?',
                    [$org,$item,$supplier,$revision]);
                Value::assert($prior === null, '此版本已经发布，请使用新的版本号。', 409);
                $id = $this->db->insert('INSERT INTO incoming_quality_plans (org_id,item_id,supplier_id,revision,effective_on,checks_json,published_by)
                    VALUES (?,?,?,?,?,?,?)', [$org,$item,$supplier,$revision,$day,Value::json($standards),$this->scope->user]);
                $this->audit('incoming.plan.published', $id, ['revision' => $revision, 'effective_on' => $day]);
                return ['plan_id' => $id, 'revision' => $revision];
            }), 'quality');
    }

    public function plan(int $case): ?array
    {
        $this->requireRole('quality','warehouse','production','buyer','finance');
        $row = $this->db->row('SELECT p.id,p.revision,p.effective_on,p.checks_json FROM incoming_case_plans c
            JOIN incoming_quality_plans p ON p.org_id=c.org_id AND p.id=c.plan_id WHERE c.org_id=? AND c.case_id=?',
            [$this->scope->org,$case]);
        if ($row !== null) {
            $row['checks'] = Value::fromJson($row['checks_json']);
            unset($row['checks_json']);
        }
        return $row;
    }

    public static function measure(?array $plan, array $values, int $accepted): array
    {
        $checks = $plan['checks'] ?? [];
        Value::assert(array_is_list($values) && count($values) === count($checks), '须按收货时的方案逐项填写实测值。');
        $measured = [];
        foreach ($checks as $position => $check) {
            $value = WebInput::decimal($values[$position], 3, Value::MAX_QUANTITY, true);
            Value::assert($accepted === 0 || ($value >= $check['low'] && $value <= $check['high']),
                $check['name'] . '超出接收界限，本组不能正常放行。', 409);
            $measured[] = $value;
        }
        return $measured;
    }
}
