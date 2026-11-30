<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class FiniteActions extends Service
{
    public function execute(string $action, array $input): array
    {
        $key = WebInput::stringParameter($input, 'request_key');
        $site = WebInput::id($input, 'site');
        $plans = new FinitePlans($this->db, $this->scope);
        $id = WebInput::optionalId($input, 'plan');
        $revision = WebInput::optionalId($input, 'revision');
        if (in_array($action, ['move-finite-slot', 'decide-finite-plan'], true)) {
            Value::assert($id !== null && $revision !== null, '请选择排程及版本。');
        }
        $result = match ($action) {
            'publish-finite-calendar' => (new FiniteCalendar($this->db, $this->scope))->publish($key, $site,
                WebInput::stringParameter($input, 'effective_on'), WebInput::stringParameter($input, 'time_zone'), $this->resources($input)),
            'save-finite-promise' => $plans->promise($key, $site, WebInput::id($input, 'work'), WebInput::timestamp($input['due_at'] ?? null),
                WebInput::integer($input['priority'] ?? 0, '优先级', 0, 1000)),
            'preview-finite-plan' => $plans->preview($key, $site, WebInput::timestamp($input['starts_at'] ?? null),
                WebInput::timestamp($input['ends_at'] ?? null), WebInput::timestamp($input['freeze_until'] ?? null), WebInput::stringParameter($input, 'reason')),
            'move-finite-slot' => $plans->move($key, $site, $id, $revision, WebInput::id($input, 'operation'), WebInput::optionalId($input, 'machine'),
                WebInput::optionalId($input, 'machine') === null ? '' : WebInput::timestamp($input['starts_at'] ?? null)),
            'decide-finite-plan' => $plans->transition($key, $site, $id, $revision, WebInput::stringParameter($input, 'decision')),
            'act-finite-dispatch' => (new FiniteDispatch($this->db, $this->scope))->act($key, $site, WebInput::id($input, 'plan'),
                WebInput::id($input, 'operation'), WebInput::stringParameter($input, 'decision'), WebInput::timestamp($input['at'] ?? null),
                WebInput::decimal($input['good'] ?? 0, 3, Value::MAX_QUANTITY), WebInput::decimal($input['scrap'] ?? 0, 3, Value::MAX_QUANTITY),
                WebInput::decimal($input['labor'] ?? 0, 2, Value::MAX_UNIT_PRICE), WebInput::decimal($input['overhead'] ?? 0, 2, Value::MAX_UNIT_PRICE)),
            default => throw new BusinessError('找不到此排程操作。', 404),
        };
        $dispatch = $action === 'act-finite-dispatch';
        $target = WebView::url($dispatch ? 'finite-dispatch' : 'finite-schedule', $dispatch ? null : ($result['plan_id'] ?? null), ['site' => $site]);
        $message = isset($result['reason']) ? FiniteWorkspace::reason($result['reason']) : match ($action) {
            'publish-finite-calendar' => '工厂日历版本已发布。',
            'save-finite-promise' => '原交期和优先级已登记。',
            'preview-finite-plan' => '候选排程已生成。',
            'move-finite-slot' => '手调方案已重新校验。',
            'decide-finite-plan' => '方案状态已更新。',
            default => '派工实绩已保存。',
        };
        return ['target' => $target, 'result' => $result + ['url' => $target], 'message' => $message];
    }

    private function resources(array $input): array
    {
        if (isset($input['resources'])) {
            return WebInput::json($input['resources'], '设备日历');
        }
        $rows = WebInput::lines($input, 'equipment', static function (array $row): array {
            return [
                'machine_id' => WebInput::id($row, 'machine'), 'center' => WebInput::id($row, 'center'),
                'setup' => WebInput::integer($row['setup'] ?? 0, '换型分钟', 0, 480) * 60,
                'shift' => [WebInput::timestamp($row['starts_at'] ?? null), WebInput::timestamp($row['ends_at'] ?? null)],
                'downtime' => ($row['down_start'] ?? '') === '' && ($row['down_end'] ?? '') === '' ? null
                    : [WebInput::timestamp($row['down_start'] ?? null), WebInput::timestamp($row['down_end'] ?? null)],
            ];
        });
        $resources = [];
        foreach ($rows as $row) {
            $machine = $row['machine_id'];
            $resources[$machine] ??= ['machine_id' => $machine, 'setup' => [], 'shifts' => [], 'downtime' => []];
            $setup = $resources[$machine]['setup'][$row['center']] ?? $row['setup'];
            Value::assert($setup === $row['setup'], '同一设备和工作中心的换型时间须一致。');
            $resources[$machine]['setup'][$row['center']] = $setup;
            $resources[$machine]['shifts'][] = $row['shift'];
            if ($row['downtime'] !== null) {
                $resources[$machine]['downtime'][] = $row['downtime'];
            }
        }
        return array_values($resources);
    }
}
