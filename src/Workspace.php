<?php

declare(strict_types=1);

namespace ManufacturingErp;

final class Workspace extends WorkspaceScreen
{
    private const PILOT_PAGES = ['forecasts','scenarios','plant-inbox','transit','eliminations'];
    private const MENU = [
        'home' => ['工作台', '▦', []],
        'sales' => ['销售与交付', '↗', ['sales','planner','warehouse','finance']],
        'planning' => ['物料计划', '◇', ['planner','buyer','production']],
        'network' => ['工厂运输网络', '↔', ['planner','warehouse']],
        'forecasts' => ['周预测与订单消耗', '▤', ['planner','sales']],
        'scenarios' => ['集团供需情景', '◇', ['planner']],
        'plant-inbox' => ['分厂产能签认', '✓', ['planner','production']],
        'transit' => ['跨厂在途台账', '↔', ['warehouse','planner','finance']],
        'eliminations' => ['集团往来抵销', '¥', ['finance']],
        'purchases' => ['采购', '▤', ['buyer','planner','warehouse','finance']],
        'inventory' => ['批次库存', '□', ['warehouse','planner','buyer','production','quality','finance']],
        'work' => ['制造与委外', '⚙', ['planner','production','warehouse','quality','finance','buyer']],
        'quality' => ['质量检验', '✓', ['quality','warehouse','production','buyer','finance']],
        'recalls' => ['质量召回', '↺', ['quality','warehouse','production','sales','finance']],
        'shipments' => ['出库交付', '↗', ['sales','warehouse','finance','quality']],
        'finance' => ['财务与月结', '¥', ['finance']],
        'jobs' => ['批量任务', '≡', ['planner','warehouse']],
        'master' => ['主数据', '▤', []],
        'engineering' => ['BOM 与工艺', '◇', ['planner','production']],
        'capacity' => ['产能日历', '◷', ['planner','production']],
        'finite-schedule' => ['有限产能排程', '≡', ['planner','production']],
        'finite-dispatch' => ['车间派工', '✓', ['production']],
        'organizations' => ['组织与审计', '▦', ['admin']],
    ];

    public function menu(): array
    {
        $pages = self::MENU;
        if ((new NetworkPilot($this->db,$this->scope))->current()['state']==='setup') {
            $pages = array_diff_key($pages,array_flip(self::PILOT_PAGES));
        }
        return array_filter($pages, fn(array $entry): bool => $entry[2] === [] || $this->scope->can(...$entry[2]));
    }

    public function screen(string $page, array $parameters): array
    {
        if (in_array($page,self::PILOT_PAGES,true)) {
            Value::assert((new NetworkPilot($this->db,$this->scope))->current()['state']!=='setup','此集团尚未启用多厂业务。',404);
        }
        $id = isset($parameters['id']) ? WebInput::integer($parameters['id'], '对象编号') : null;
        $before = isset($parameters['before']) ? WebInput::integer($parameters['before'], '分页游标') : PHP_INT_MAX;
        $screen = match ($page) {
            'home' => $this->home($parameters),
            'recalls' => (new RecallWorkspace($this->db, $this->scope))->screen($id,$before),
            'network' => (new NetworkWorkspace($this->db, $this->scope))->sites($parameters),
            'network-ownership' => (new NetworkWorkspace($this->db, $this->scope))->ownership(),
            'forecasts' => (new NetworkWorkspace($this->db, $this->scope))->forecasts($id, $before),
            'scenarios' => (new GroupPlanWorkspace($this->db, $this->scope))->screen($id, $before, $parameters),
            'plant-inbox' => (new GroupPlanWorkspace($this->db, $this->scope))->inbox(),
            'finite-schedule', 'finite-dispatch' => (new FiniteWorkspace($this->db, $this->scope))->screen($page, $id, $parameters),
            'transit' => (new TransitWorkspace($this->db,$this->scope))->screen($id,$before),
            'eliminations' => (new TransitWorkspace($this->db,$this->scope))->finance($id,$parameters),
            'sales' => (new SalesWorkspace($this->db, $this->scope))->screen($id, $before, WebInput::optionalId($parameters, 'demand')),
            'planning' => $this->planning($id, $before, WebInput::stringParameter($parameters, 'ref'),
                WebInput::stringParameter($parameters, 'after'), WebInput::stringParameter($parameters, 'diff_after')),
            'jobs' => $this->jobs($id, $before, isset($parameters['row']) ? WebInput::integer($parameters['row'], '任务行号') : null,
                isset($parameters['after']) ? WebInput::integer($parameters['after'], '分页游标') : 0, $parameters),
            'purchases', 'sourcing', 'inbound', 'inventory', 'trace', 'work', 'vendors', 'quality', 'shipments'
                => (new OperationsWorkspace($this->db, $this->scope))->screen($page, $id, $before, $parameters),
            'finance', 'receivables', 'payables', 'bill', 'journals', 'trial', 'intercompany'
                => (new FinanceWorkspace($this->db, $this->scope))->screen($page, $id, $before, $parameters),
            'organizations', 'members', 'master', 'locations', 'parties', 'engineering', 'bom', 'route', 'capacity'
                => (new SetupWorkspace($this->db, $this->scope))->screen($page, $id, $before, $parameters),
            default => throw new BusinessError('找不到此页面。', 404),
        };
        $screen['navigation'] = match ($page) {
            'sourcing', 'inbound' => 'purchases',
            'trace' => 'inventory',
            'vendors' => 'work',
            'receivables', 'payables', 'bill', 'journals', 'trial', 'intercompany' => 'finance',
            'members' => 'organizations',
            'network-ownership' => 'network',
            'locations', 'parties' => 'master',
            'bom', 'route' => 'engineering',
            default => $page,
        };
        return $screen;
    }

    private function home(array $parameters): array
    {
        $queues = [];
        $org = $this->scope->org;
        if ($this->scope->can('sales')) {
            $queues['sales'] = ['待冻结销售单', $this->db->row("SELECT COUNT(*) AS total FROM sales_orders WHERE org_id=? AND state='draft'", [$org])];
        }
        if ($this->scope->can('planner')) {
            $queues['planning'] = ['待审核计划', $this->db->row("SELECT COUNT(*) AS total FROM mrp_runs WHERE org_id=? AND state='review'", [$org])];
        }
        if ($this->scope->can('buyer')) {
            $queues['purchases'] = ['待下单采购单', $this->db->row("SELECT COUNT(*) AS total FROM purchase_orders WHERE org_id=? AND state='draft'", [$org])];
        }
        if ($this->scope->can('production')) {
            $queues['work'] = ['待开工或执行中', $this->db->row("SELECT COUNT(*) AS total FROM work_orders WHERE org_id=? AND state IN ('released','active')", [$org])];
        }
        if ($this->scope->can('quality')) {
            $queues['quality'] = ['待判定检验单', $this->db->row("SELECT COUNT(*) AS total FROM inspection_cases WHERE org_id=? AND state<>'completed'", [$org])];
        }
        if ($this->scope->can('finance')) {
            $queues['finance'] = ['待关账期间', $this->db->row("SELECT COUNT(*) AS total FROM fiscal_periods WHERE org_id=? AND state='open'", [$org])];
        }
        if ($this->scope->can('planner', 'warehouse')) {
            $kinds = array_keys(array_filter(BatchJobs::ROLES, fn(string $role): bool => $this->scope->can($role)));
            $list = implode(',', array_fill(0, count($kinds), '?'));
            $queues['jobs'] = ['待执行任务', $this->db->row("SELECT COUNT(*) AS total FROM batch_jobs
                WHERE org_id=? AND kind IN ($list) AND state IN ('queued','running')", [$org, ...$kinds])];
        }

        $cards = [];
        foreach ($queues as $page => [$label, $row]) {
            $cards[] = ['label' => $label, 'value' => (int) $row['total'], 'url' => WebView::url($page)];
        }
        $screen = ['title' => '工作台', 'cards' => $cards, 'tables' => []];
        $approvals = new ApprovalWorkspace($this->db, $this->scope);
        foreach (['plan', 'work'] as $kind) {
            $before = WebInput::optionalId($parameters, $kind . '_before') ?? PHP_INT_MAX;
            $table = $approvals->inbox($kind, $before);
            if ($table['rows'] !== []) {
                $screen['tables'][] = $table;
            }
        }
        $demo = (new DemoScenario($this->db))->lookup($this->scope);
        if ($demo === null) {
            return $screen;
        }
        $facts = $demo['facts'];
        $objects = $demo['objects'];
        $screen['demo'] = [
            'date' => $demo['as_of'],
            'metrics' => [
                ['label' => '净缺定位销', 'value' => WebView::scaled($facts['pin_shortage_milli'], 3) . ' 件', 'url' => WebView::url('planning', $objects['planning_run_id'])],
                ['label' => '替代料成本差', 'value' => '¥' . WebView::scaled($facts['material_variance_minor'], 2), 'url' => WebView::url('work', $objects['work_id'])],
                ['label' => '首批已交付', 'value' => WebView::scaled($facts['shipped_milli'], 3) . ' 台', 'url' => WebView::url('shipments', $objects['shipment_id'])],
                ['label' => '待返工', 'value' => WebView::scaled($facts['outstanding_milli'], 3) . ' 台', 'url' => WebView::url('work', $objects['rework_id'])],
            ],
        ];
        return $screen;
    }

    private function planning(?int $id, int $before, string $ref, string $after, string $diffAfter): array
    {
        $planning = new Planning($this->db, $this->scope);
        if ($id === null) {
            $list = $this->paged($planning->runs($before), 'id', 'planning');
            $forms = $this->scope->can('planner') ? [$this->form('提交计划试算', 'calculate-plan', [
                ['name' => 'as_of', 'label' => '基准日期', 'type' => 'date', 'value' => gmdate('Y-m-d')],
                ['name' => 'horizon_on', 'label' => '需求截点', 'type' => 'date', 'value' => gmdate('Y-m-d', time() + 30 * 86_400)],
                ['name' => 'policy', 'label' => '策略版本', 'type' => 'select', 'options' => [Planning::POLICY => '按需用日净算 · dated-netting-v1']],
            ], ['request_key' => bin2hex(random_bytes(16))], '计划在后台计算。提交后可查看任务回执。')] : [];
            return ['title' => '物料需求计划', 'forms' => $forms, 'tables' => [
                $this->table('计划运行', ['id' => '运行号', 'as_of' => '基准日期', 'horizon_on' => '需求截点', 'state' => '状态',
                    'policy' => '策略', 'created_at' => '登记时间'], $list['rows'], 'planning', 'id', $list['next']),
            ]];
        }
        $run = $planning->run($id, $after, $diffAfter);
        $need = $this->paged($run['requirements'], 'ref', 'planning', $id, 'after', ['diff_after' => $diffAfter]);
        foreach ($need['rows'] as &$row) {
            $url = WebView::url('planning', $id, ['ref' => $row['ref'], 'after' => $after, 'diff_after' => $diffAfter]) . '#planning-trace';
            $row['_anchor'] = 'requirement-' . $row['ref'];
            $row['_links']['ref'] = $url;
            if ($row['shortage_milli'] > 0) {
                $row['_links']['shortage_milli'] = $url;
            }
            $row['ref'] = '查供需';
        }
        unset($row);
        $differences = $this->paged($run['differences'], 'requirement_ref', 'planning', $id, 'diff_after', ['after' => $after]);
        $tables = [
            $this->table('净需求与建议', ['code' => '物料', 'needed_on' => '需用日', 'gross_milli' => '总需求', 'stock_milli' => '现货',
                'incoming_milli' => '按期在途', 'shortage_milli' => '净缺口', 'kind' => '建议', 'proposal_id' => '建议号',
                'destination_id' => '已生成单据', 'ref' => '供需关联'], $need['rows'], null, null, $need['next']),
            $this->table('与上一次运行的差异', ['code' => '物料', 'change_kind' => '类型', 'previous_values' => '上次', 'current_values' => '本次'],
                $differences['rows'], null, null, $differences['next']),
        ];
        $tables[0]['class'] = 'net-requirements';
        $trace = [];
        if ($ref !== '') {
            [$requirement, $pegs] = $planning->trace($id, $ref);
            $sources = [];
            $root = $requirement['root_kind'] === 'work' ? '工单需求' : '销售交付需求';
            $sources[] = ['label' => $root . ' #' . $requirement['root_id']];
            if ($requirement['work_order'] !== null) {
                $sources[] = $this->link($requirement['work_number'], 'work', (int) $requirement['work_order']);
            }
            if ($requirement['sales_order'] !== null && $this->scope->can(...self::MENU['sales'][2])) {
                $sources[] = ['label' => $requirement['sales_number'], 'url' => WebView::url('sales',
                    (int) $requirement['sales_order'], ['demand' => $requirement['sales_demand_id']])];
            }
            foreach ($pegs as &$peg) {
                $page = ['stock' => 'inventory', 'purchase' => 'purchases', 'work' => 'work'][$peg['source_kind']];
                if ($this->scope->can(...self::MENU[$page][2]) && $peg['document_id'] !== null) {
                    $peg['_links']['document'] = WebView::url($page, (int) $peg['document_id']);
                } else {
                    $peg['document'] = null;
                }
                unset($peg['document_id']);
            }
            unset($peg);
            $trace = ['planning_trace' => [
                'code' => $requirement['code'], 'needed_on' => $requirement['needed_on'], 'sources' => $sources,
                'quantity' => WebView::scaled($requirement['shortage_milli'], 3) . ' ' . $requirement['base_uom'],
                'back' => WebView::url('planning', $id, ['after' => $after, 'diff_after' => $diffAfter]) . '#requirement-' . $ref,
            ]];
            array_unshift($tables, $this->table('供需关联详情', ['document' => '批次或单号',
                'qty_milli' => '冲抵数量（' . $requirement['base_uom'] . '）', 'source_kind' => '来源',
                'available_on' => '可用日期', 'source_id' => '记录号'], $pegs));
        }
        $approval = (new ApprovalWorkspace($this->db, $this->scope))->controls('plan', $id, '批准后可将未被占用的建议转成正式采购单或工单。');
        return ['title' => '计划运行 #' . $id, 'parent' => ['planning', '物料需求计划'], 'forms' => $approval['forms'], 'details' => [
            '状态' => WebView::state($run['state']), '基准日期' => $run['as_of'], '需求截点' => $run['horizon_on'],
            '策略' => $run['policy'], '根需求' => $run['stats']['roots'], '建议数' => $run['stats']['proposals'],
        ] + $approval['details'], 'tables' => $tables] + $trace;
    }

    private function jobs(?int $id, int $before, ?int $row, int $after, array $parameters): array
    {
        $this->requireRole('planner', 'warehouse');
        $jobs = new BatchJobs($this->db, $this->scope);
        if ($id === null) {
            $state = WebInput::stringParameter($parameters, 'state');
            $since = WebInput::stringParameter($parameters, 'changed_since');
            $beforeAt = WebInput::stringParameter($parameters, 'before_at');
            $rows = $jobs->jobs($before, $state, $since, $beforeAt);
            $next = null;
            if (count($rows) > 50) {
                array_pop($rows);
                $next = WebView::url('jobs', null, ['before' => $rows[49]['id'], 'before_at' => $rows[49]['updated_at'],
                    'state' => $state, 'changed_since' => $since]);
            }
            $states = array_combine(BatchJobs::STATES, array_map(WebView::state(...), BatchJobs::STATES));
            $filters = [
                $this->field('state', '任务状态', 'select', ['options' => $states, 'value' => $state, 'required' => false]),
                $this->field('changed_since', '更新日期从（UTC）', 'date', ['value' => $since, 'required' => false]),
            ];
            $kinds = array_filter(BatchJobs::ROLES,
                fn(string $role, string $kind): bool => in_array($kind, ['items','bom','opening'], true) && $this->scope->can($role), ARRAY_FILTER_USE_BOTH);
            $options = [];
            foreach (array_keys($kinds) as $kind) {
                $options[$kind] = WebView::state($kind);
            }
            $form = $this->form('提交批量导入', 'enqueue-job', [
                ['name' => 'kind', 'label' => '导入类型', 'type' => 'select', 'options' => $options],
                ['name' => 'rows', 'label' => 'JSON 数据（最多 1,000 行）', 'type' => 'textarea', 'placeholder' => '[{"code":"PIN","name":"标准销","uom":"件","sourcing":"purchase","standard_cost_minor":1200,"lead_days":2}]'],
            ], ['request_key' => bin2hex(random_bytes(16)), 'format_version' => 1], '每行单独记录结果。格式版本 1。');
            return ['title' => '批量任务', 'forms' => [$form], 'filters' => $filters, 'tables' => [
                $this->table('任务列表', ['id' => '任务号', 'kind' => '类型', 'state' => '状态', 'total_rows' => '行数',
                    'creator' => '提交人', 'updated_at' => '更新时间'], $rows, 'jobs', 'id', $next),
            ]];
        }
        $job = $jobs->details($id, $after);
        $list = $this->paged($job['rows'], 'row_no', 'jobs', $id, 'after');
        $links = [];
        foreach ($list['rows'] as &$line) {
            $line['_links']['row_no'] = WebView::url('jobs', $id, ['row' => $line['row_no'], 'after' => $after]);
            if ($job['kind'] === 'mrp' && $line['state'] === 'succeeded') {
                $run = Value::fromJson($line['result'])['run_id'];
                $line['_links']['result'] = WebView::url('planning', $run);
                $line['result'] = '计划运行 #' . $run;
            }
            if ($job['kind'] === 'receipt_match') {
                $order = (int) Value::fromJson($line['payload'])['order_id'];
                $links[] = $this->link('关联采购单', 'purchases', $order);
                if ($line['state'] === 'succeeded') {
                    $receipt = Value::fromJson($line['result']);
                    $line['_links']['result'] = WebView::url('inbound', (int) $receipt['receipt_id']);
                    $line['result'] = $receipt['number'];
                }
            }
        }
        unset($line);
        $tables = [
            $this->table('行回执', ['row_no' => '行号', 'state' => '状态', 'executor' => '执行人', 'attempts' => '尝试次数',
                'payload' => '输入', 'result' => '结果', 'error_text' => '失败原因'], $list['rows'], null, null, $list['next']),
        ];
        $forms = [];
        if ($row !== null) {
            array_unshift($tables, $this->table('第 ' . $row . ' 行的执行记录', ['ordinal' => '次数', 'actor' => '执行人', 'state' => '状态',
                'payload_digest' => '输入摘要', 'result' => '结果', 'error_text' => '失败原因', 'created_at' => '时间'], $jobs->attempts($id, $row)));
            $chosen = array_column($job['rows'], null, 'row_no')[$row] ?? null;
            if ($job['kind'] !== 'receipt_match' && $chosen !== null && $job['state'] !== 'cancelled'
                && in_array($chosen['state'], ['rejected','retryable'], true)) {
                $forms[] = $this->form('修正并重试第 ' . $row . ' 行', 'retry-job', [
                    ['name' => 'payload', 'label' => '修正后的输入', 'type' => 'textarea', 'value' => $chosen['payload']],
                ], ['id' => $id, 'row' => $row]);
            }
        }
        if ($job['state'] !== 'cancelled' && (isset($job['counts']['rejected']) || isset($job['counts']['retryable']))) {
            $options = [];
            foreach ($list['rows'] as $line) {
                if (in_array($line['state'], ['rejected', 'retryable'], true) && (int) $line['attempts'] < 100) {
                    $options[$line['row_no']] = '第 ' . $line['row_no'] . ' 行 · ' . $line['error_text'];
                }
            }
            if ($options !== []) {
                $forms[] = $this->requestForm('按原输入重试选中行', 'retry-job-selection', [
                    $this->field('rows', '本页可重试的失败行', 'select', ['options' => $options, 'multiple' => true]),
                ], ['id' => $id, 'after' => $after], '如需修正输入，先进入该行的执行记录。');
            }
            $forms[] = $this->form('按原输入重试全部失败行', 'retry-job', [], ['id' => $id], '已成功的行保留原结果。');
        }
        if (isset($job['counts']['pending']) || isset($job['counts']['waiting_external'])) {
            $forms[] = $this->form('取消等待中的行', 'cancel-job', [], ['id' => $id], '已成功的业务记录继续有效。');
        }
        $details = ['类型' => WebView::state($job['kind']), '状态' => WebView::state($job['state']), '总行数' => $job['total_rows'],
            '格式版本' => $job['format_version'], '提交人' => $job['creator']];
        foreach ($job['counts'] as $state => $count) {
            $details[WebView::state($state) . '行数'] = $count;
        }
        return ['title' => '批量任务 #' . $id, 'parent' => ['jobs', '批量任务'], 'details' => $details, 'forms' => $forms,
            'links' => $links, 'tables' => $tables];
    }

}
