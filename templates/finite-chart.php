<?php

use ManufacturingErp\WebView;

$chart = $screen['finite_chart'];
$origin = $chart['start'];
$duration = $chart['end'] - $origin;
$columns = 24;
$step = $duration / $columns;
$zone = new DateTimeZone($chart['zone']);
$format = static fn(int $time, string $pattern): string => (new DateTimeImmutable('@' . $time))->setTimezone($zone)->format($pattern);
$slots = [];
foreach ($chart['slots'] as $slot) {
    if ($slot['start'] < $chart['end'] && $slot['end'] > $origin) {
        $slots[$slot['machine']][] = $slot;
    }
}
$machines = $chart['machines'];
foreach (array_keys($slots) as $machine) {
    $machines[$machine] ??= '设备 #' . $machine;
}
?>
<section class="panel finite-chart" aria-labelledby="finite-chart-title" data-finite-chart>
    <div class="section-title"><h2 id="finite-chart-title">设备甘特图</h2><span><?= WebView::e($chart['zone']) ?></span></div>
    <?php if ($chart['editable']): ?><p>拖动工序到设备行的时段试排。也可使用下方手调表单输入精确时间。</p><?php endif; ?>
    <div class="table-scroll" tabindex="0" aria-label="设备排程时间轴">
        <table>
            <colgroup><col class="finite-machine"><col span="<?= $columns ?>"></colgroup>
            <thead><tr><th scope="col">设备</th>
                <?php for ($column = 0; $column < $columns; $column += 4): ?>
                    <th scope="col" colspan="4"><?= WebView::e($format((int) ($origin + $column * $step), 'm-d H:i')) ?></th>
                <?php endfor; ?>
            </tr></thead>
            <?php foreach ($machines as $machine => $name): ?>
                <tbody>
                <?php foreach ($slots[$machine] ?? [] as $slot):
                    $left = max(0, (int) floor(($slot['start'] - $origin) / $step));
                    $right = min($columns, (int) ceil(($slot['end'] - $origin) / $step));
                    $label = $slot['label'] . ' ' . $format($slot['start'], 'm-d H:i') . ' → ' . $format($slot['end'], 'm-d H:i');
                ?>
                    <tr><th scope="row"><?= WebView::e($name) ?></th>
                        <?php if ($left > 0): ?><td colspan="<?= $left ?>"></td><?php endif; ?>
                        <td colspan="<?= $right - $left ?>" class="finite-bar<?= $slot['locked'] ? ' finite-locked' : '' ?>" title="<?= WebView::e($label) ?>">
                            <span <?= $chart['editable'] && !$slot['locked'] ? 'draggable="true" data-operation="' . WebView::e($slot['key']) . '"' : '' ?>><?= WebView::e($label) ?></span>
                        </td>
                        <?php if ($right < $columns): ?><td colspan="<?= $columns - $right ?>"></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if ($chart['editable'] && isset($chart['machines'][$machine])): ?>
                    <tr class="finite-targets"><th scope="row"><?= WebView::e($name) ?> <small>试排</small></th>
                        <?php for ($column = 0; $column < $columns; ++$column): $at = (int) ($origin + $column * $step); ?>
                            <td data-machine="<?= WebView::e($machine) ?>" data-at="<?= gmdate('Y-m-d\TH:i:s', $at) ?>" title="<?= WebView::e($format($at, 'm-d H:i')) ?>"></td>
                        <?php endfor; ?>
                    </tr>
                <?php elseif (($slots[$machine] ?? []) === []): ?>
                    <tr><th scope="row"><?= WebView::e($name) ?></th><td colspan="<?= $columns ?>">窗口内无工序</td></tr>
                <?php endif; ?>
                </tbody>
            <?php endforeach; ?>
        </table>
    </div>
</section>
