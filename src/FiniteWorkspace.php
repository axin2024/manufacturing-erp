<?php

declare(strict_types=1);

namespace ManufacturingErp;

use DateTimeImmutable;
use DateTimeZone;

final class FiniteWorkspace extends WorkspaceScreen
{
    private const STATES = ['candidate' => '候选', 'approved' => '已批准', 'published' => '车间生效', 'superseded' => '历史版本', 'withdrawn' => '已撤回',
        'ready' => '待开工', 'running' => '执行中', 'paused' => '已暂停', 'completed' => '已完工'];

    public static function reason(?string $reason): string
    {
        return match ($reason) {
            'predecessor_unscheduled' => '前序工序未排定', 'predecessor_overlap' => '开始时间早于前序完工',
            'material_shortage' => '本厂可用物料不足', 'material_not_ready' => '开始时间早于物料可用时间',
            'no_open_shift' => '兼容设备没有可用时段', 'no_compatible_machine' => '设备能力未覆盖该工序',
            'machine_occupied' => '所选设备已被占用或正在停机', 'outside_shift' => '工序超出班次', 'outside_horizon' => '工序超出候选窗口', default => '—',
        };
    }

    public function screen(string $page, ?int $id, array $parameters): array
    {
        $dispatch = $page === 'finite-dispatch';
        $this->requireRole(...($dispatch ? ['production'] : ['planner', 'production']));
        $calendar = new FiniteCalendar($this->db, $this->scope);
        $sites = $calendar->sites();
        $site = WebInput::optionalId($parameters, 'site') ?? ($sites[0]['id'] ?? null);
        $screen = ['title' => $dispatch ? '车间派工' : '有限产能排程', 'forms' => [], 'tables' => [], 'links' => []];
        if ($site === null) {
            $screen['details'] = ['工厂' => '请在工厂网络登记工厂及本账号的工厂权限。'];
            return $screen;
        }
        $calendar->requireSite($site);
        $screen['filters'] = [$this->field('site', '工厂', 'select', ['options' => $this->options($sites, 'code', 'name'), 'value' => $site])];
        $screen['links'][] = $dispatch ? $this->link('排程版本', 'finite-schedule', null, ['site' => $site])
            : $this->link('查看车间生效派工', 'finite-dispatch', null, ['site' => $site]);
        if ($dispatch) {
            return $this->dispatch($screen, $site, $parameters);
        }
        $plans = new FinitePlans($this->db, $this->scope);
        if ($id !== null) {
            return $this->plan($screen, $plans->detail($site, $id));
        }
        $versions = $plans->list($site);
        foreach ($versions as &$version) {
            $version['_links']['id'] = WebView::url('finite-schedule', (int) $version['id'], ['site' => $site]);
            $version['state'] = self::STATES[$version['state']];
        }
        unset($version);
        $screen['tables'][] = $this->table('周排产方案', ['id' => '方案', 'revision' => '版本', 'state' => '状态', 'reason' => '排程原因',
            'horizon_start' => '开始（UTC）', 'horizon_end' => '结束（UTC）'], $versions);
        $screen['tables'][] = $this->table('工厂日历版本', ['id' => '日历', 'effective_on' => '当地生效日', 'time_zone' => '时区', 'published_at' => '发布时间（UTC）'],
            $calendar->versions($site));
        if ($this->scope->can('planner')) {
            $screen['forms'] = $this->setupForms($site);
            $recommendations = $plans->recommendations($site);
            if ($recommendations !== []) {
                array_unshift($screen['tables'], $this->table('建议生成重排候选', ['cause' => '触发原因', 'affected' => '受影响对象'], $recommendations));
            }
        }
        return $screen;
    }

    private function setupForms(int $site): array
    {
        $resources = (new Scheduling($this->db, $this->scope))->resources();
        $works = $this->db->rows("SELECT w.id,w.number FROM work_orders w JOIN network_work_sites s ON s.org_id=w.org_id AND s.work_id=w.id
            WHERE w.org_id=? AND s.site_id=? AND w.state IN ('approved','released') ORDER BY w.number LIMIT 500", [$this->scope->org, $site]);
        $hidden = ['site' => $site];
        return [
            $this->requestForm('发布产能日历', 'publish-finite-calendar', [
                $this->dateField('effective_on', '当地生效日'),
                $this->field('time_zone', '工厂时区', 'text', ['value' => 'Asia/Shanghai', 'maxlength' => 64]),
                ['name' => 'equipment', 'type' => 'rows', 'label' => '设备班次', 'fields' => [
                    $this->field('machine', '设备', 'select', ['options' => $this->options($resources['machines'], 'code', 'name')]),
                    $this->field('center', '设备可执行的工作中心', 'select', ['options' => $this->options($resources['centers'], 'code', 'name')]),
                    $this->field('setup', '换型分钟', 'number', ['min' => '0', 'max' => '480', 'value' => '0']),
                    $this->field('starts_at', '班次开始（当地）', 'datetime-local'), $this->field('ends_at', '班次结束（当地）', 'datetime-local'),
                    $this->field('down_start', '停机开始（当地）', 'datetime-local', ['required' => false]),
                    $this->field('down_end', '停机结束（当地）', 'datetime-local', ['required' => false]),
                ]],
            ], $hidden, '同一设备的不同班次或可替代工作中心可添加多行。日历发布后按生效日和版本号选取。'),
            $this->requestForm('登记工单原交期', 'save-finite-promise', [
                $this->field('work', '已批准工单', 'select', ['options' => $this->options($works, 'number')]),
                $this->field('due_at', '承诺完工（UTC）', 'datetime-local'),
                $this->field('priority', '优先级', 'number', ['min' => '0', 'max' => '1000', 'value' => '0']),
            ], $hidden),
            $this->requestForm('生成候选排程', 'preview-finite-plan', [
                $this->field('starts_at', '排程开始（UTC）', 'datetime-local'), $this->field('ends_at', '排程结束（UTC）', 'datetime-local'),
                $this->field('freeze_until', '冻结点（UTC）', 'datetime-local'), $this->field('reason', '排程或重排原因', 'text', ['maxlength' => 255]),
            ], $hidden),
        ];
    }

    private function plan(array $screen, array $plan): array
    {
        $site = (int) $plan['site_id'];
        $snapshot = $plan['snapshot'];
        $zone = $snapshot['time_zone'];
        $screen['title'] = '排程 #' . $plan['id'];
        $screen['links'][] = $this->link('本厂方案与日历', 'finite-schedule', null, ['site' => $site]);
        $screen['details'] = ['状态' => self::STATES[$plan['state']], '方案版本' => $plan['revision'], '当地时区' => $zone,
            '排程原因' => $plan['reason'], '日历版本' => implode(' / ', $snapshot['calendar_versions']), '对照已发布' => $plan['base_id'],
            '批准（UTC）' => $plan['approved_at'], '发布（UTC）' => $plan['published_at']];
        $machines = array_map(static fn(array $equipment): string => $equipment[0]['code'], $snapshot['equipment']);
        $historicalMachines = array_column((new Scheduling($this->db, $this->scope))->resources()['machines'], 'code', 'id');
        $rows = $slots = $operations = $usage = [];
        foreach ($snapshot['operations'] as $operation) {
            $op = $operation['id'];
            $line = $plan['result'][$op];
            $prior = $plan['comparison'][$op] ?? null;
            $label = $operation['number'] . ' · ' . $operation['label'];
            if (!$line['locked']) {
                $operations[$op] = $label;
            }
            if ($line['start'] !== null && $line['end'] !== null) {
                $slots[] = ['key' => $op, 'label' => $label, 'machine' => $line['machine_id'], 'start' => $line['start'], 'end' => $line['end'], 'locked' => $line['locked']];
                $usage[$line['machine_id']] = ($usage[$line['machine_id']] ?? 0) + max(0, min($line['end'], $snapshot['end']) - max($line['start'], $snapshot['start']));
            }
            $rows[] = ['operation' => $label, 'machine' => $historicalMachines[$line['machine_id']] ?? '—', 'start' => $this->local($line['start'], $zone),
                'end' => $this->local($line['end'], $zone), 'previous' => $this->local($prior['end'] ?? null, $zone),
                'previous_machine' => $historicalMachines[$prior['machine_id'] ?? 0] ?? '—', 'previous_start' => $this->local($prior['start'] ?? null, $zone),
                'setup' => $line['setup_seconds'] / 60, 'due' => $this->local($operation['due'], $zone), 'late' => $line['late_minutes'],
                'reason' => $line['locked'] ? '已锁定' : self::reason($line['reason']), '_links' => ['operation' => WebView::url('work', $operation['work_id'])]];
        }
        $screen['tables'][] = $this->table('工序、承诺和约束', ['operation' => '工单及工序', 'machine' => '设备', 'start' => '当地开始', 'end' => '当地完工',
            'previous_machine' => '原设备', 'previous_start' => '原方案开始', 'previous' => '原方案完工', 'setup' => '换型（分钟）',
            'due' => '原承诺', 'late' => '晚于承诺（分钟）', 'reason' => '约束'], $rows);
        $utilization = [];
        foreach ($snapshot['equipment'] as $machine => $versions) {
            $minutes = intdiv($usage[$machine] ?? 0, 60);
            $priorSeconds = array_sum(array_map(static fn(array $line): int => $line['machine_id'] === $machine
                ? max(0, min($line['end'], $snapshot['end']) - max($line['start'], $snapshot['start'])) : 0, $plan['comparison']));
            $utilization[] = ['machine' => $machines[$machine], 'minutes' => $minutes, 'previous' => intdiv($priorSeconds, 60),
                'change' => $minutes - intdiv($priorSeconds, 60)];
        }
        $screen['tables'][] = $this->table('设备工序占用', ['machine' => '设备', 'minutes' => '候选占用分钟', 'previous' => '原方案占用分钟', 'change' => '变化分钟'], $utilization);
        $hidden = ['site' => $site, 'plan' => $plan['id'], 'revision' => $plan['revision']];
        if ($plan['state'] === 'candidate' && $this->scope->can('planner') && $operations !== []) {
            $screen['forms'][] = $this->requestForm('手调工序时段', 'move-finite-slot', [
                $this->field('operation', '工序', 'select', ['options' => $operations]),
                $this->field('machine', '设备', 'select', ['options' => $machines, 'required' => false]),
                $this->field('starts_at', '开始（UTC）', 'datetime-local', ['required' => false, 'step' => '1']),
            ], $hidden, '选择设备和开始时间，作出调整后立即校验。设备留空可清除手动安排。');
        }
        foreach (['approve' => ['candidate', '批准方案'], 'publish' => ['approved', '发布车间派工'], 'withdraw' => [$plan['state'], '撤回未发布方案']] as $decision => [$state, $title]) {
            if (in_array($state, ['candidate', 'approved'], true) && $plan['state'] === $state && ($decision === 'withdraw' ? $this->scope->can('planner') : $this->scope->can('admin'))) {
                $screen['forms'][] = $this->requestForm($title, 'decide-finite-plan', [], $hidden + ['decision' => $decision]);
            }
        }
        $screen['finite_chart'] = ['start' => $snapshot['start'], 'end' => $snapshot['end'], 'zone' => $zone, 'slots' => $slots, 'machines' => $machines,
            'editable' => $plan['state'] === 'candidate' && $this->scope->can('planner')];
        return $screen;
    }

    private function dispatch(array $screen, int $site, array $parameters): array
    {
        $from = WebInput::stringParameter($parameters, 'starts_at');
        $to = WebInput::stringParameter($parameters, 'ends_at');
        $entries = (new FiniteDispatch($this->db, $this->scope))->schedule($site, $from === '' ? null : WebInput::timestamp($from), $to === '' ? null : WebInput::timestamp($to));
        $screen['filters'][] = $this->field('starts_at', '班次开始（UTC）', 'datetime-local', ['value' => $from, 'required' => false]);
        $screen['filters'][] = $this->field('ends_at', '班次结束（UTC）', 'datetime-local', ['value' => $to, 'required' => false]);
        $rows = [];
        $select = [];
        $plan = null;
        foreach ($entries as $entry) {
            $plan = (int) $entry['plan_id'];
            $label = $entry['number'] . ' · ' . $entry['label'];
            $rows[] = ['version' => $plan, 'operation' => $label, 'machine' => $entry['machine'], 'time' => $this->local(strtotime($entry['starts_at'] . ' UTC'), $entry['time_zone']),
                'end' => $this->local(strtotime($entry['ends_at'] . ' UTC'), $entry['time_zone']), 'state' => self::STATES[$entry['state']],
                'good' => WebView::scaled($entry['good_milli'], 3), 'scrap' => WebView::scaled($entry['scrap_milli'], 3),
                'remaining' => WebView::scaled($entry['qty_milli'] - $entry['good_milli'] - $entry['scrap_milli'], 3),
                '_links' => ['operation' => WebView::url('work', (int) $entry['work_id'])]];
            if ($entry['state'] !== 'completed') {
                $select[$entry['operation_id']] = $label . ' · ' . self::STATES[$entry['state']];
            }
        }
        $screen['tables'][] = $this->table('当前发布派工', ['version' => '方案', 'operation' => '工单及工序', 'machine' => '设备', 'time' => '当地开始', 'end' => '当地结束',
            'state' => '状态', 'good' => '合格量', 'scrap' => '报废量', 'remaining' => '剩余数量'], $rows);
        if ($select !== []) {
            $screen['forms'][] = $this->requestForm('开工、暂停或报工', 'act-finite-dispatch', [
                $this->field('operation', '工序', 'select', ['options' => $select]),
                $this->field('decision', '操作', 'select', ['options' => ['start' => '开工或继续', 'pause' => '暂停', 'report' => '报工']]),
                $this->field('at', '实际操作时间（UTC）', 'datetime-local', ['value' => gmdate('Y-m-d\TH:i')]),
                $this->quantityField('good', '本次合格量', true), $this->quantityField('scrap', '本次报废量', true),
                $this->field('labor', '每小时人工费', 'number', ['min' => '0', 'step' => '0.01', 'value' => '0']),
                $this->field('overhead', '每小时制造费用', 'number', ['min' => '0', 'step' => '0.01', 'value' => '0']),
            ], ['site' => $site, 'plan' => $plan], '累计合格量和报废量达到工序计划量后，系统登记完工实绩。');
        }
        return $screen;
    }

    private function local(?int $time, string $zone): string
    {
        return $time === null ? '—' : (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone($zone))->format('m-d H:i');
    }
}
