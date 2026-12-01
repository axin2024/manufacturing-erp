<?php

declare(strict_types=1);

use ManufacturingErp\{Database,Identity,Inspection,MasterData,Purchasing,Value};

[$file,$repo,$mode,$manifest] = $argv;
require $repo . '/src/bootstrap.php';
if (getenv('ERP_TEST_DATABASE') !== '1') {
    exit(2);
}
$db = Database::connect();
if ($mode === 'seed') {
    $identity = new Identity($db);
    $group = $identity->initialize('Quality migration','PRE','Legacy Plant','CNY','Administrator','legacy-v5@example.test','Synthetic fixture only!');
    $scope = $identity->scope($group['user'],$group['org']);
    $master = new MasterData($db,$scope);
    $item = $master->addItem('LEGACY','Legacy part','ea','purchase',100,1);
    $supplier = $master->addParty('LEGACY','Supplier','supplier');
    $location = $master->addLocation('RECV','Receiving');
    $purchase = new Purchasing($db,$scope);
    $order = $purchase->create('legacy-order','LEGACY-PO',$supplier,'2030-01-01',[[
        'item'=>$item,'uom'=>'ea','quantity'=>1000,'unit_price_minor'=>100,'due_on'=>'2030-01-02',
    ]]);
    $purchase->issue($order['order_id']);
    $purchase->receive('legacy-receive',$order['order_id'],'LEGACY-RC','2030-01-02',[[
        'line_id'=>$order['line_ids'][0],'lot'=>'PRE-V5-LOT','location'=>$location,'quantity'=>1000,
    ]]);
    exit;
}
if ($mode === 'snapshot') {
    $spec = [];
    foreach ($db->rows("SELECT TABLE_NAME AS t,COLUMN_NAME AS c FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION") as $row) {
        $spec[$row['t']]['columns'][] = $row['c'];
    }
} else {
    $spec = Value::fromJson(file_get_contents($manifest));
}
$total = 0;
foreach ($spec as $table => &$entry) {
    $names = [$table, ...$entry['columns']];
    foreach ($names as $name) {
        if (!preg_match('/^[a-z0-9_]+$/iD', $name)) {
            throw new RuntimeException('Invalid identifier');
        }
    }
    $sql = 'SELECT ' . implode(',', array_map(static fn($col) => "`$col`", $entry['columns'])) . " FROM `$table`";
    if ($table === 'schema_migrations' && $mode !== 'snapshot') {
        $sql .= ' WHERE version IN (' . implode(',', array_fill(0,count($entry['versions']),'?')) . ')';
    }
    $rows = $db->rows($sql, $table === 'schema_migrations' && $mode !== 'snapshot' ? $entry['versions'] : []);
    if ($table === 'schema_migrations' && $mode === 'snapshot') {
        $entry['versions'] = array_column($rows,'version');
    }
    $hashes = array_map(static fn(array $row): string => hash('sha256',Value::json(array_values($row))), $rows);
    sort($hashes,SORT_STRING);
    $digest = hash('sha256',implode('',$hashes));
    if ($mode === 'snapshot') {
        $entry['count'] = count($rows);
        $entry['digest'] = $digest;
    } elseif ($digest !== $entry['digest'] || count($rows) !== $entry['count']) {
        throw new RuntimeException('Legacy record or permission changed in ' . $table);
    }
    $total += count($rows);
}
unset($entry);
if ($mode === 'snapshot') {
    file_put_contents($manifest,Value::json($spec));
}
echo $mode . ': ' . count($spec) . " legacy tables, $total rows verified\n";
if ($mode === 'resume') {
    $record = $db->row("SELECT c.id,c.org_id,c.version,c.qty_milli-c.accepted_milli-c.rejected_milli-c.rework_milli AS pending,
        l.received_on,o.created_by FROM inspection_cases c JOIN stock_lots l ON l.id=c.lot_id JOIN receipt_lines r ON r.id=c.source_id
        JOIN purchase_lines n ON n.id=r.purchase_line_id JOIN purchase_orders o ON o.id=n.order_id
        WHERE c.source_kind='purchase' AND c.state<>'completed' AND l.lot_code='PRE-V5-LOT' ORDER BY c.id LIMIT 1");
    if ($record === null) {
        throw new RuntimeException('Legacy backup lacks unfinished receipt');
    }
    $scope = (new Identity($db))->scope((int) $record['created_by'],(int) $record['org_id']);
    $result = (new Inspection($db,$scope))->decide('legacy-resume',(int) $record['id'],(int) $record['version'],
        (int) $record['pending'],0,0,'2090-12-01','Resume original receipt');
    if ($result['state'] !== 'completed') {
        throw new RuntimeException('Legacy receipt did not complete');
    }
    echo 'Resumed V4 inspection #' . $record['id'] . PHP_EOL;
}
