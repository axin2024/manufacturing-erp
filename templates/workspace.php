<?php
use ManufacturingErp\WebView;
?>
<div class="page-head">
    <?php if (isset($screen['parent'])): ?>
        <a class="breadcrumb" href="<?= WebView::e(WebView::url($screen['parent'][0])) ?>"><?= WebView::e($screen['parent'][1]) ?></a>
    <?php endif; ?>
    <h1><?= WebView::e($screen['title']) ?></h1>
    <?php if (isset($screen['header_details'])): ?>
        <dl class="record" aria-label="物料单位与归属">
            <?php foreach ($screen['header_details'] as $name => $value): ?>
                <div><dt><?= WebView::e($name) ?></dt><dd><?= WebView::e($value) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
</div>
<?php if (($screen['links'] ?? []) !== []): ?>
    <div class="toolbar" aria-label="相关页面">
        <?php foreach ($screen['links'] as $link): ?>
            <a class="button" href="<?= WebView::e($link['url']) ?>"><?= WebView::e($link['label']) ?></a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if (isset($screen['notification'])): ?>
    <p class="alert" role="status"><?= WebView::e($screen['notification']['message']) ?></p>
    <?php if (($screen['notification']['details'] ?? []) !== []): ?>
        <ul aria-label="选中行的处理结果">
            <?php foreach ($screen['notification']['details'] as $detail): ?>
                <li><?= WebView::e($detail) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php endif; ?>
<?php if (($screen['filters'] ?? []) !== []): ?>
    <form class="filters" method="get" action="/">
        <input type="hidden" name="page" value="<?= WebView::e($page) ?>">
        <?php foreach (($screen['filter_parameters'] ?? []) as $key => $value): ?>
            <input type="hidden" name="<?= WebView::e($key) ?>" value="<?= WebView::e($value) ?>">
        <?php endforeach; ?>
        <?php foreach ($screen['filters'] as $field): ?>
            <?php $fieldName = $field['name']; ?>
            <?php require __DIR__ . '/field.php'; ?>
        <?php endforeach; ?>
        <button class="button" type="submit">查询</button>
    </form>
<?php endif; ?>
<?php if (isset($screen['demo'])): ?>
    <section class="demo" aria-labelledby="demo-title">
        <div class="section-title"><h2 id="demo-title">合成数据回放</h2><span>计划基准 <?= WebView::e($screen['demo']['date']) ?></span></div>
        <div class="metric-grid">
            <?php foreach ($screen['demo']['metrics'] as $metric): ?>
                <div>
                    <span><?= WebView::e($metric['label']) ?></span>
                    <?php if (isset($metric['url'])): ?>
                        <a href="<?= WebView::e($metric['url']) ?>"><?= WebView::e($metric['value']) ?> <span aria-hidden="true">↗</span></a>
                    <?php else: ?>
                        <strong><?= WebView::e($metric['value']) ?></strong>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
<?php if (isset($screen['cards'])): ?>
    <h2>待办事项</h2>
    <?php if ($screen['cards'] === []): ?><p class="empty">当前角色没有待办入口。</p><?php endif; ?>
    <div class="summary-grid">
        <?php foreach ($screen['cards'] as $card): ?>
            <a class="summary-card" href="<?= WebView::e($card['url']) ?>">
                <span><?= WebView::e($card['label']) ?></span>
                <strong><?= WebView::e($card['value']) ?><span aria-hidden="true">↗</span></strong>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if (isset($screen['quality_summary'])): $qualitySummary = $screen['quality_summary']; ?>
    <section class="panel quality-summary" aria-labelledby="quality-summary-heading">
        <div class="section-title"><h2 id="quality-summary-heading">检验与可交库存</h2></div>
        <dl>
            <div><dt>检验结论</dt><dd><?= WebView::e($qualitySummary['status']) ?> · 累计放行 <?= WebView::e($qualitySummary['released']) ?></dd></div>
            <div><dt>当前可交数量</dt><dd><?= WebView::e($qualitySummary['deliverable']) ?></dd><dd>本批次各库位的放行余额，含已分配待发</dd></div>
        </dl>
    </section>
<?php endif; ?>
<?php if (isset($screen['details'])): ?>
    <dl class="record">
        <?php foreach (array_diff_key($screen['details'], $screen['header_details'] ?? []) as $name => $value): ?>
            <div><dt><?= WebView::e($name) ?></dt><dd><?= WebView::e($value ?? '—') ?></dd></div>
        <?php endforeach; ?>
    </dl>
<?php endif; ?>
<?php if (isset($screen['plan_comparison'])): $compare = $screen['plan_comparison']; ?>
    <section class="panel plan-compare" id="plan-compare" aria-labelledby="plan-compare-heading" tabindex="-1">
        <div class="section-title"><h2 id="plan-compare-heading">比较所选缺料的三种供应路径</h2></div>
        <p>建议 #<?= WebView::e($compare['line']) ?> · <?= WebView::e($compare['plant']) ?> · <?= WebView::e($compare['material']) ?>
            · <?= WebView::e($compare['quantity']) ?> <?= WebView::e($compare['uom']) ?> · 试排交期 <?= WebView::e($compare['needed']) ?></p>
        <details><summary>冻结供需校验值</summary><code><?= WebView::e($compare['digest']) ?></code></details>
        <div class="plan-compare-methods">
            <?php foreach ($compare['methods'] as $method => $options): ?>
                <section>
                    <h3><?= WebView::e($method) ?></h3>
                    <?php if (!$options): ?><p class="empty">冻结供需中没有可用线路。</p><?php endif; ?>
                    <?php foreach ($options as $option): ?>
                        <dl>
                            <div><dt>供应工厂</dt><dd><?= WebView::e($option['site']) ?></dd></div>
                            <?php if ($option['reason'] !== null): ?><div><dt>限制</dt><dd><?= WebView::e($option['reason']) ?></dd></div>
                            <?php else: ?>
                                <div><dt>预计可用日</dt><dd><?= WebView::e($option['arrival']) ?></dd></div>
                                <div><dt>到货相对试排交期</dt><dd><?= WebView::e($option['delay']) ?> 天</dd></div>
                                <?php if ($option['available'] !== null): ?>
                                    <div><dt>可调量</dt><dd><?= WebView::e($option['available']) ?> <?= WebView::e($compare['uom']) ?></dd></div>
                                <?php endif; ?>
                                <div><dt>参考单价</dt><dd><?= WebView::e($option['cost']) ?> <?= WebView::e($compare['currency']) ?></dd></div>
                                <div><dt>较选中建议单价差</dt><dd><?= WebView::e($option['cost_change']) ?> <?= WebView::e($compare['currency']) ?></dd></div>
                            <?php endif; ?>
                        </dl>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
<?php if (isset($screen['plant_weeks'])): ?>
    <section class="panel plant-board" aria-labelledby="plant-board-heading">
        <div class="section-title"><h2 id="plant-board-heading">按工厂与周查看缺口</h2></div>
        <?php if (!$screen['plant_weeks']): ?><p class="empty">此情景没有待分配需求。</p><?php endif; ?>
        <?php foreach ($screen['plant_weeks'] as $weeks): ?>
            <?php foreach ($weeks as $week => $demand): ?>
                <?php $shortCount = count(array_filter($demand, static fn(array $row): bool => $row['shortage_milli'] > 0)); ?>
                <details class="plant-week">
                    <summary>
                        <strong><?= WebView::e($demand[0]['plant_code']) ?></strong>
                        <span><?= WebView::e($week) ?> 当周</span>
                        <span class="status" data-state="<?= $shortCount ? 'pending' : 'completed' ?>"><?= $shortCount ? $shortCount . ' 条缺料' : '无缺料' ?></span>
                    </summary>
                    <div class="plant-demand">
                    <?php foreach ($demand as $entry): ?>
                        <div class="demand-row">
                            <strong><?= WebView::e($entry['material_code']) ?></strong>
                            <span>需求日 <?= WebView::e($entry['needed_on']) ?></span>
                            <span>需求 <?= WebView::e(WebView::scaled($entry['demand_milli'], 3)) ?></span>
                            <span>可支配库存 <?= WebView::e(WebView::scaled($entry['available_milli'], 3)) ?></span>
                            <span>在途覆盖 <?= WebView::e(WebView::scaled($entry['transit_used_milli'], 3)) ?></span>
                            <span class="status" data-state="<?= $entry['shortage_milli'] > 0 ? 'pending' : 'completed' ?>">
                                <?= $entry['shortage_milli'] > 0 ? '缺料 −' : '缺口 ' ?><?= WebView::e(WebView::scaled($entry['shortage_milli'], 3)) ?> <?= WebView::e($entry['base_uom']) ?>
                            </span>
                            <?php if ($entry['compare_url'] !== null): ?>
                                <a href="<?= WebView::e($entry['compare_url']) ?>">比较 <?= WebView::e($entry['material_code']) ?> 的路径</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </details>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
<?php if (isset($screen['bom_tree'])): ?>
    <section class="panel bom-tree" aria-labelledby="bom-tree-title" data-bom-tree="<?= WebView::e(\ManufacturingErp\Value::json($screen['bom_tree'])) ?>" hidden>
        <div class="section-title"><h2 id="bom-tree-title">BOM 物料树</h2></div>
        <p>版本 #<?= WebView::e($screen['bom_tree']['revision_id']) ?> · 生效日 <?= WebView::e($screen['bom_tree']['effective_on']) ?> · 展开基准日 <?= WebView::e($screen['bom_tree']['on']) ?></p>
    </section>
<?php endif; ?>
<?php if (isset($screen['finite_chart'])): require __DIR__ . '/finite-chart.php'; endif; ?>
<?php if (!empty($screen['forms_beside_tables'])): ?><div class="related-editor"><?php endif; ?>
<?php if (($screen['forms'] ?? []) !== []): ?>
    <?php
    $formGroups = [];
    foreach ($screen['forms'] as $form) {
        $formGroups[$form['plant_group'] ?? ''][] = $form;
    }
    ?>
    <section class="form-tray" aria-label="可用操作">
      <?php foreach ($formGroups as $plant => $groupForms): ?>
        <?php if ($plant !== ''): ?>
          <section class="plant-approval-group" aria-label="责任厂 <?= WebView::e($plant) ?>">
            <h2>责任厂 <?= WebView::e($plant) ?></h2>
        <?php endif; ?>
        <?php foreach ($groupForms as $form): ?>
            <details class="operation">
                <summary><?= WebView::e($form['title']) ?></summary>
                <form method="post" action="/?action=<?= WebView::e($form['action']) ?>" <?= !empty($form['upload']) ? 'enctype="multipart/form-data"' : '' ?>>
                    <input type="hidden" name="_workbench" value="1">
                    <input type="hidden" name="_csrf" value="<?= WebView::e($csrf) ?>">
                    <?php foreach ($form['hidden'] as $key => $value): ?>
                        <input type="hidden" name="<?= WebView::e($key) ?>" value="<?= WebView::e($value) ?>">
                    <?php endforeach; ?>
                    <?php if ($form['hint'] !== ''): ?><p class="note"><?= WebView::e($form['hint']) ?></p><?php endif; ?>
                    <?php foreach ($form['fields'] as $field): ?>
                        <?php if ($field['type'] === 'rows'): ?>
                            <?php $group = $field; ?>
                            <div class="line-group" data-line-group>
                                <fieldset class="document-line" data-line>
                                    <legend><?= WebView::e($group['label']) ?></legend>
                                    <?php foreach ($group['fields'] as $field): ?>
                                        <?php $fieldName = $group['name'] . '[0][' . $field['name'] . ']'; ?>
                                        <?php require __DIR__ . '/field.php'; ?>
                                    <?php endforeach; ?>
                                    <button class="quiet" type="button" data-remove-line hidden>删除此行</button>
                                </fieldset>
                                <button class="quiet" type="button" data-add-line hidden>添加一行</button>
                            </div>
                        <?php else: ?>
                            <?php $fieldName = $field['name']; ?>
                            <?php require __DIR__ . '/field.php'; ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if (in_array($form['action'], ['submit-network-plan', 'publish-network-plan'], true)): ?>
                        <div data-selected-plan-lines hidden>
                            <p role="status">尚未选择建议行。</p>
                            <ul aria-label="本次选中的建议行"></ul>
                        </div>
                    <?php endif; ?>
                    <input type="hidden" name="_complete" value="1">
                    <button class="primary" type="submit">提交</button>
                </form>
            </details>
        <?php endforeach; ?>
        <?php if ($plant !== ''): ?></section><?php endif; ?>
      <?php endforeach; ?>
    </section>
<?php endif; ?>
<?php if (isset($screen['planning_trace'])): ?>
    <?php $trace = $screen['planning_trace']; ?>
    <section class="panel planning-trace" id="planning-trace" aria-labelledby="planning-trace-heading" tabindex="-1">
        <div class="section-title">
            <h2 id="planning-trace-heading"><?= WebView::e($trace['code']) ?> · 净缺口 <?= WebView::e($trace['quantity']) ?></h2>
            <a href="<?= WebView::e($trace['back']) ?>">返回原需求行</a>
        </div>
        <p>需用日 <?= WebView::e($trace['needed_on']) ?></p>
        <p>需求来源
            <?php foreach ($trace['sources'] as $source): ?>
                · <?php if (isset($source['url'])): ?>
                    <a href="<?= WebView::e($source['url']) ?>"><?= WebView::e($source['label']) ?></a>
                <?php else: ?>
                    <?= WebView::e($source['label']) ?>
                <?php endif; ?>
            <?php endforeach; ?>
        </p>
    </section>
<?php endif; ?>
<?php if (!empty($screen['forecast_chart'])): ?>
    <section class="panel" aria-labelledby="forecast-chart-heading">
        <div class="section-title"><h2 id="forecast-chart-heading">每周需求</h2><a href="#forecast-values">按表格看数值</a></div>
        <ul class="forecast-chart">
            <?php foreach ($screen['forecast_chart'] as $forecast): ?>
                <li>
                    <a href="<?= WebView::e($forecast['_links']['id']) ?>">
                        <strong><?= WebView::e($forecast['week_start'] . ' · ' . $forecast['site'] . ' · ' . $forecast['item']) ?></strong>
                        <span>预测 <?= WebView::e(WebView::scaled($forecast['qty_milli'], 3) . ' ' . $forecast['base_uom']) ?></span>
                        <meter aria-hidden="true" min="0" max="<?= WebView::e($forecast['qty_milli']) ?>"
                               value="<?= WebView::e($forecast['consumed_milli']) ?>"></meter>
                        <span>已消耗 <?= WebView::e(WebView::scaled($forecast['consumed_milli'], 3)) ?> · 剩余 <?= WebView::e(WebView::scaled($forecast['remaining_milli'], 3)) ?> <?= WebView::e($forecast['base_uom']) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php foreach ($screen['tables'] as $table): ?>
    <section class="panel"<?php if (isset($table['anchor'])): ?> id="<?= WebView::e($table['anchor']) ?>" tabindex="-1"<?php endif; ?>>
        <div class="section-title"><h2><?= WebView::e($table['title']) ?></h2></div>
        <?php if ($table['rows'] === []): ?>
            <p class="empty">暂无记录</p>
        <?php else: ?>
            <div class="table-scroll" tabindex="0" role="region" aria-label="<?= WebView::e($table['title']) ?>">
                <table<?php if (isset($table['class'])): ?> class="<?= WebView::e($table['class']) ?>"<?php endif; ?>>
                    <thead><tr><?php foreach ($table['columns'] as $name): ?><th scope="col"><?= WebView::e($name) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($table['rows'] as $row): ?>
                        <tr<?php if (isset($row['_anchor'])): ?> id="<?= WebView::e($row['_anchor']) ?>" tabindex="-1"<?php endif; ?>>
                            <?php foreach ($table['columns'] as $key => $name): ?>
                                <?php $value = WebView::display($key, $row[$key] ?? null); ?>
                                <td<?php if (str_ends_with($key, '_milli') || str_ends_with($key, '_minor')): ?> class="numeric"<?php endif; ?>>
                                    <?php if (isset($row['_links'][$key])): ?>
                                        <a href="<?= WebView::e($row['_links'][$key]) ?>"><?= WebView::e($value) ?></a>
                                    <?php elseif ($key === 'state'): ?>
                                        <span class="status" data-state="<?= WebView::e($row[$key] ?? '') ?>"><?= WebView::e($value) ?></span>
                                    <?php elseif (in_array($key, ['payload','result','previous_values','current_values','payload_digest'], true)): ?>
                                        <code><?= WebView::e($value) ?></code>
                                    <?php else: ?>
                                        <?= WebView::e($value) ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if ($table['next'] !== null): ?><a class="page-link" href="<?= WebView::e($table['next']) ?>">下一页 →</a><?php endif; ?>
    </section>
<?php endforeach; ?>
<?php if (!empty($screen['forms_beside_tables'])): ?></div><?php endif; ?>
