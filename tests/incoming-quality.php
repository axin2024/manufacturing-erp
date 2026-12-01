<?php

declare(strict_types=1);

use ManufacturingErp\{Database,Identity,Inspection,IncomingQuality,MasterData,Purchasing};
use ManufacturingErp\{Inventory,ProductEngineering,Scheduling,WorkOrders,WorkMaterials};
use ManufacturingErp\{FactoryNetwork,FactoryOwnership,QualityDisposition,OperationsWorkspace};
use ManufacturingErp\{Genealogy,OperationExecution,Completion};
use ManufacturingErp\{Shipping,Sales,RecallExecution,RecallAccounting,RecallWorkspace};

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/network-race.php';

$db = Database::connect();
$identity = new Identity($db);
$suffix = bin2hex(random_bytes(4));
$group = $identity->initialize('Precision ' . $suffix, 'QA', 'Inspection', 'CNY', 'Administrator',
    $suffix . '@example.test', 'Synthetic fixture only!');
$scope = $identity->scope($group['user'], $group['org']);
$master = new MasterData($db, $scope);
$item = $master->addItem('PIN', 'Pin', 'ea', 'purchase', 100, 1);
$supplier = $master->addParty('A', 'Parts A', 'supplier');
$location = $master->addLocation('IN', 'Inbound');
$plans = new IncomingQuality($db, $scope);
$inspection = new Inspection($db, $scope);
$purchasing = new Purchasing($db, $scope);
$controls = [
    ['name' => 'Diameter', 'unit' => 'mm', 'low' => '9.5', 'high' => '10.5'],
    ['name' => 'Temperature', 'unit' => '°C', 'low' => '-5', 'high' => '5'],
];
$first = $plans->publish('q1', $item, $supplier, 'Q1', '2030-01-01', $controls);
same($first['plan_id'], $plans->publish('q1', $item, $supplier, 'Q1', '2030-01-01', $controls)['plan_id'], 'Publish retry');
$order = $purchasing->create('order', 'PO-01', $supplier, '2030-01-01', [[
    'item' => $item, 'quantity' => 200_000, 'uom' => 'ea', 'unit_price_minor' => 100, 'due_on' => '2030-02-01',
]]);
$purchasing->issue($order['order_id']);
$receive = fn(string $key, string $day): int => $purchasing->receive($key, $order['order_id'], $key, $day, [[
    'line_id' => $order['line_ids'][0], 'lot' => $key, 'location' => $location, 'quantity' => 100_000,
]])['lines'][0]['inspection_id'];
$caseA = $receive('A', '2030-01-31');
$controls[0]['high'] = '10';
$plans->publish('q2', $item, $supplier, 'Q2', '2030-02-01', $controls);
$caseB = $receive('B', '2030-02-01');
rejects(409, fn() => $plans->publish('same-version', $item, $supplier, 'Q1', '2030-02-01', $controls), 'Published version is immutable');
same('Q1', $inspection->details($caseA)['plan']['revision'], 'ERP5-01 first receipt keeps Q1');
same('Q2', $inspection->details($caseB)['plan']['revision'], 'ERP5-01 next receipt has Q2');
$record = fn(int $case, string $key, array $values, int $accept, int $reject): array =>
    $inspection->decide($key, $case, 1, $accept, $reject, 0, '2030-02-02', 'Sampled', $values);
rejects(422, fn() => $record($caseA, 'missing', ['10.5'], 100_000, 0), 'Missing second sample rejected');
$decision = $record($caseA, 'sample-a', ['10.5','-5'], 100_000, 0);
same($decision['decision_id'], $record($caseA, 'sample-a', ['10.5','-5'], 100_000, 0)['decision_id'], 'Decision retry');
rejects(409, fn() => $record($caseA, 'sample-a', ['10.4','-5'], 100_000, 0), 'Changed sample on replay rejected');
rejects(409, fn() => $record($caseB, 'sample-b', ['10.5','-5'], 100_000, 0), 'Same boundary fails tighter Q2');
same(100_000, (int) $inspection->details($caseB)['pending_milli'], 'Failed release preserves pending stock');
$inspection->decide('isolate', $caseB, 1, 0, 0, 0, '2030-02-02', 'Diameter exceeds Q2', ['10.5','-5'], 20_000);
$inspection->decide('pass', $caseB, 2, 80_000, 0, 0, '2030-02-02', 'Remaining packs pass', ['9.9','-5']);
$sampleA = $inspection->details($caseA)['samples'];
$sampleB = $inspection->details($caseB)['samples'];
same([10500, -5000], array_column($sampleA, 'value_milli'), 'Recorded positive and negative measurements');
same([10500, 10000], [$sampleA[0]['high_milli'], $sampleB[0]['high_milli']], 'Receipt-specific limits');
same(['合格', '超限'], [$sampleA[0]['result'], $sampleB[0]['result']], 'Decisions reflect effective revisions');
echo "ERP5-01 passed ($checks checks)\n";

$lot = (int) $inspection->details($caseB)['lot_id'];
$inventory = new Inventory($db, $scope);
$balances = fn(): array => array_map('intval', array_column($inventory->lot($lot)['balances'], 'qty_milli', 'quality'));
same(['available' => 80_000, 'quarantine' => 20_000], $balances(), 'ERP5-02 quarantine keeps its own stock');
$engineering = new ProductEngineering($db, $scope);
$scheduling = new Scheduling($db, $scope);
$work = new WorkOrders($db, $scope);
$product = $master->addItem('PRESS', 'Press', 'ea', 'manufacture', 1000, 1);
$center = $engineering->addCenter($master->createDepartment('PARTS', 'Parts'), 'BENCH', 'Assembly bench');
$machine = $scheduling->addMachine($center, 'B1', 'Bench 1');
$day = '2030-02-03';
$scheduling->addShift($center, "$day 08:00:00", "$day 16:00:00");
$engineering->publishBom($product, $day, [['item' => $item, 'quantity' => 1000, 'uom' => 'ea']]);
$engineering->publishRoute($product, $day, [['center' => $center, 'label' => 'Assembly', 'setup_minutes' => 1, 'run_seconds_per_unit' => 6]]);
$workId = $work->create('work', 'W1', $product, 100_000, $day, $day, '2030-02-04')['work_id'];
$work->approve($workId);
$snapshot = $work->details($workId);
$material = (int) $snapshot['materials'][0]['id'];
$scheduling->book('book', (int) $snapshot['operations'][0]['id'], $machine, "$day 08:00:00", "$day 10:00:00");
$work->release($workId);
$materials = new WorkMaterials($db, $scope);
$firstIssue = $materials->issue('first-79', $material, $lot, $location, 79_000, $day);
$request = compact('material','lot','location','day') + ['org' => $scope->org, 'user' => $scope->user];
$race = publishConcurrently($request + ['key' => 'one'], $request + ['key' => 'two'], __DIR__ . '/quality-issue-worker.php');
$statuses = array_column($race, 'status');
sort($statuses);
same([201,409], $statuses, 'Two simultaneous clients compete for the 80th and 81st piece');
same(['quarantine' => 20_000], $balances(), 'Failed issue cannot consume quarantined stock');
same(80_000, (int) $work->details($workId)['materials'][0]['issued_milli'], 'Exactly 80 issued');
echo "ERP5-02 passed ($checks cumulative checks)\n";

$network = new FactoryNetwork($db, $scope);
$plant = $network->createSite('plant-A', 'PLANT-A', 'Plant A')['site_id'];
$otherPlant = $network->createSite('plant-B', 'PLANT-B', 'Plant B')['site_id'];
(new FactoryOwnership($db, $scope))->assign('location', $location, $plant);
$officer = $master->addMember('Inspector', 'qc-' . $suffix . '@example.test', 'Synthetic fixture only!', 'quality');
$officerScope = $identity->scope($officer, $scope->org);
$grants = new QualityDisposition($db, $scope);
$grants->authorize($otherPlant, $officer, true);
$disposition = new QualityDisposition($db, $officerScope);
rejects(403, fn() => $disposition->apply('foreign', $caseB, 'conditional', 20_000, $day, 'Wrong site'), 'ERP5-08 foreign officer blocked');
$grants->authorize($plant, $officer, true);
$disposition->apply('repair', $caseB, 'rework', 12_000, $day, 'Polish twelve pins');
rejects(409, fn() => $disposition->apply('bad-scrap', $caseB, 'scrap', 9000, $day, 'Nine'), 'No excess scrap');
$scrap = $disposition->apply('scrap', $caseB, 'scrap', 8000, $day, 'Discard the remaining pins');
same(true, $scrap['journal_id'] > 0, 'Scrap has a valuation journal');
rejects(409, fn() => $disposition->apply('reinspect', $caseB, 'reinspect', 12_000, $day, 'Check again', ['10.5','0']), 'Failing reinspection leaves goods in rework');
$released = $disposition->apply('reinspect', $caseB, 'reinspect', 12_000, $day, 'Polished batch in tolerance', ['10.0','0']);
same($released['disposition_id'], $disposition->apply('reinspect', $caseB, 'reinspect', 12_000, $day,
    'Polished batch in tolerance', ['10.0','0'])['disposition_id'], 'Reinspection retry');
$detail = $inspection->details($caseB);
same(92_000, $detail['released_milli'], 'ERP5-04 cumulative 92 pieces released');
same(['available' => 12_000], $balances(), '80 already issued, 12 now available, 8 scrapped');
same(3, count($detail['dispositions']), 'Failed and repeated submissions create no extra dispositions');
same('Diameter 10 mm，Temperature 0 °C', $detail['dispositions'][2]['readings'], 'Reinspection readings persisted');
same('质量检验', (new OperationsWorkspace($db, $officerScope))->screen('quality', null, PHP_INT_MAX, [])['title'], 'Quality-only officer can access workspace');
$grants->authorize($plant, $officer, false);
rejects(403, fn() => $disposition->apply('reinspect', $caseB, 'reinspect', 12_000, $day,
    'Polished batch in tolerance', ['10.0','0']), 'Revoked grant checked before replay');
echo "ERP5-04 passed ($checks cumulative checks)\n";

$execute = new OperationExecution($db, $scope);
$complete = new Completion($db, $scope);
$firstOp = (int) $snapshot['operations'][0]['id'];
$execute->report('actual-a', $firstOp, "$day 08:00:00", "$day 09:00:00", 0, 0);
$outputA = $complete->report('output-a', $workId, $location, 'DEVICE-A', 20_000, $day,
    [['issue_id' => $firstIssue['issue_id'], 'quantity' => 20_000]]);
$workB = $work->create('work-b', 'W2', $product, 10_000, $day, $day, '2030-02-04')['work_id'];
$work->approve($workB);
$snapshotB = $work->details($workB);
$opB = (int) $snapshotB['operations'][0]['id'];
$matB = (int) $snapshotB['materials'][0]['id'];
$scheduling->book('book-b', $opB, $machine, "$day 10:00:00", "$day 11:00:00");
$work->release($workB);
$lotA = (int) $inspection->details($caseA)['lot_id'];
$input1 = $materials->issue('issue-b1', $matB, $lot, $location, 8000, $day);
$input2 = $materials->issue('issue-b2', $matB, $lotA, $location, 2000, $day);
$execute->report('actual-b', $opB, "$day 10:00:00", "$day 10:30:00", 0, 0);
$outputB = $complete->report('output-b', $workB, $location, 'DEVICE-B', 10_000, $day, [
    ['issue_id'=>$input1['issue_id'], 'quantity'=>8000], ['issue_id'=>$input2['issue_id'], 'quantity'=>2000],
]);
$unused = $inventory->openingBalance('unused', $item, $location, 'UNUSED', 'ea', 1000, 100, $day)['lot_id'];
$genealogy = new Genealogy($db, $scope);
$forward = $genealogy->trace($lot, 'downstream');
same(['W1','W2'], array_column($forward['links'], 'work_number'), 'ERP5-03 traces both actual work orders');
same([$outputA['lot_id'],$outputB['lot_id']], array_column($forward['links'], 'output_lot_id'), 'Both finished lots traced');
$reverse = $genealogy->trace($outputB['lot_id'], 'upstream');
same([$lotA,$lot], array_column($reverse['links'], 'input_lot_id'), 'Merged output traces both inputs');
same([2000,8000], array_column($reverse['links'], 'qty_milli'), 'Actual consumption per lot');
same(false, in_array($unused, array_column($reverse['lots'], 'id'), true), 'Unused lot with same SKU excluded');
echo "ERP5-03 passed ($checks cumulative checks)\n";

$shipping = new Shipping($db, $scope);
$sales = new Sales($db, $scope);
$client = $master->addParty('CLIENT', 'Customer', 'customer');
$sale = $sales->create('sale', 'SO-RECALL', $client, [['item'=>$product,'quantity'=>30_000,'unit_price_minor'=>200,
    'deliveries'=>[['due_on'=>$day,'quantity'=>30_000]]]]);
$sales->freeze($sale['order_id']);
$demand = $sale['demand_ids'][0];
$inspection->decide('fg-pass-a',$outputA['inspection_id'],1,20_000,0,0,$day,'Finished quality passed');
$inspection->decide('fg-pass-b',$outputB['inspection_id'],1,10_000,0,0,$day,'Finished quality passed');
$dispatch = function (string $key, int $batch, int $qty) use ($shipping,$client,$demand,$location,$day): array {
    $reservation = $shipping->reserve('reserve-' . $key,$demand,$batch,$location,$qty);
    return $shipping->dispatch('ship-' . $key,$key,$client,$day,[['reservation_id'=>$reservation['reservation_id'],'quantity'=>$qty]]);
};
$onRoad = $dispatch('TRANSIT', $outputA['lot_id'], 8000);
$delivered = $dispatch('SIGNED', $outputB['lot_id'], 10_000);
$blocked = $shipping->reserve('not-yet-shipped', $demand, $outputA['lot_id'], $location, 12_000);
$recall = new RecallExecution($db, $scope);
$signedLine = $delivered['lines'][0]['shipment_line_id'];
$recall->signDelivery('signature', $signedLine, $day, 'POD-01');
$customerService = $master->addMember('Customer Service', 'cs-' . $suffix . '@example.test', 'Synthetic fixture only!', 'sales');
if (in_array('--recall-browser-fixture', $argv, true)) {
    $warehouseMail = 'wh-' . $suffix . '@example.test';
    $master->addMember('Warehouse', $warehouseMail, 'Synthetic fixture only!', 'warehouse');
    echo json_encode(['quality'=>'qc-' . $suffix . '@example.test','sales'=>'cs-' . $suffix . '@example.test','lot'=>$lot,
        'warehouse'=>$warehouseMail,'customer'=>$client,'reservation'=>$blocked['reservation_id'],
        'shipment'=>$delivered['shipment_id'],'root_code'=>'B','day'=>$day,'order'=>'SO-RECALL',
        'quality_case'=>$caseB,'work_id'=>$workId], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit;
}
$case = $recall->open('recall', $lot, $day, 'Incoming diameter defect')['recall_id'];
$detail = $recall->detail($case);
$amounts = [];
foreach ($detail['tasks'] as $task) {
    if ($task['item'] === 'PRESS') {
        $amounts[$task['kind']] = ($amounts[$task['kind']] ?? 0) + $task['qty_milli'];
    }
}
ksort($amounts);
same(['delivered'=>10_000,'stock'=>12_000,'transit'=>8000], $amounts, 'ERP5-05 finished units classified 12/8/10');
rejects(409, fn() => $shipping->dispatch('blocked','BLOCKED',$client,$day,[
    ['reservation_id'=>$blocked['reservation_id'],'quantity'=>12_000]]), 'Warehouse cannot ship a prior reservation');
same(2,count($detail['pending']),'Two shipment notices outstanding after freeze');
$stockTask = current(array_filter($detail['tasks'], fn(array $t): bool => $t['item'] === 'PRESS' && $t['kind'] === 'stock'));
same(12_000, (int) $db->row('SELECT delta_milli FROM stock_movements WHERE id=?', [$stockTask['freeze_movement']])['delta_milli'], 'Freeze receipt matches stock ledger');
echo "ERP5-05 passed ($checks cumulative checks)\n";
$resumed = new RecallExecution(Database::connect(), $identity->scope($customerService,$scope->org));
$next = $resumed->detail($case)['pending'];
same($case,$recall->open('recall', $lot, $day, 'Incoming diameter defect')['recall_id'], 'Resume returns the original frozen case');
rejects(403, fn() => $resumed->open('foreign-role', $lot, $day, 'Wrong role'), 'Customer service cannot freeze goods');
$notice = $resumed->acknowledge('ack-first',$case,(int) $next[0]['id'],'CS-001');
same($notice['task_id'], $resumed->acknowledge('ack-first',$case,(int) $next[0]['id'],'CS-001')['task_id'], 'Repeated notification records one acknowledgement');
$remaining = $resumed->detail($case)['pending'];
same([(int) $next[1]['id']],array_column($remaining,'id'),'Resume only missing notification');
same('SO-RECALL',$remaining[0]['order_number'],'Original sales order available to customer service');
same([(int) $stockTask['freeze_movement']],array_column(array_filter($recall->detail($case)['tasks'],
    fn(array $t): bool => $t['item'] === 'PRESS' && $t['kind'] === 'stock'),'freeze_movement'), 'Restart never refreezes stock');
$screen = (new RecallWorkspace($db, $identity->scope($customerService,$scope->org)))->screen($case,PHP_INT_MAX);
same(['W1','W2'], array_column($screen['tables'][1]['rows'],'number'), 'ERP5-07 shared recall shows original batch, work orders and shipping lines');
echo "ERP5-07/08 service handoff and restart passed ($checks cumulative checks)\n";
$accounts = new RecallAccounting($db, $scope);
foreach (['rework'=>12000,'scrap'=>8000,'freight'=>3000,'recovery'=>5000] as $kind=>$money) {
    $accounts->cost('cost-' . $kind,$case,$kind,'CNY',$money,'V-' . $kind);
}
same(18000,(int) $recall->detail($case)['net'][0]['net_minor'],'ERP5-06 net CNY 180.00');
rejects(409,fn() => $accounts->close('close',$case),'Missing responsibility blocks closure');
$accounts->assign('follow-up',$case,(int) $remaining[0]['id'],$customerService,'2030-02-10');
$accounts->close('close',$case);
same('2030-02-10',$recall->detail($case)['pending'][0]['due_on'],'Unresolved quantity retains a deadline after closure');
$resumed->acknowledge('final-ack',$case,(int) $remaining[0]['id'],'CS-002');
same([],$recall->detail($case)['pending'],'Assigned follow-up can be completed after accounting closure');
echo "ERP5-06 passed ($checks cumulative checks)\n";

if (in_array('--browser-fixture', $argv, true)) {
    $grants->authorize($plant, $officer, true);
    $warehouseEmail = 'warehouse-' . $suffix . '@example.test';
    $master->addMember('Receiver', $warehouseEmail, 'Synthetic fixture only!', 'warehouse');
    $orders = [];
    foreach ([1440,390] as $width) {
        $browserOrder = $purchasing->create('browser-' . $width, 'PO-' . $width, $supplier, $day, [[
            'item'=>$item,'quantity'=>100_000,'uom'=>'ea','unit_price_minor'=>100,'due_on'=>'2030-02-10',
        ]]);
        $purchasing->issue($browserOrder['order_id']);
        $orders[$width] = $browserOrder['order_id'];
    }
    echo json_encode(['quality'=>'qc-' . $suffix . '@example.test','receiver'=>$warehouseEmail,
        'item'=>$item,'supplier'=>$supplier,'location'=>$location,'orders'=>$orders], JSON_THROW_ON_ERROR) . PHP_EOL;
}
