<?php

declare(strict_types=1);

use ManufacturingErp\Database;
use ManufacturingErp\FactoryNetwork;
use ManufacturingErp\FactoryOwnership;
use ManufacturingErp\FiniteCalendar;
use ManufacturingErp\FiniteDispatch;
use ManufacturingErp\FinitePlans;
use ManufacturingErp\Identity;
use ManufacturingErp\Inventory;
use ManufacturingErp\MasterData;
use ManufacturingErp\OperationExecution;
use ManufacturingErp\PlantConfirmations;
use ManufacturingErp\ProductEngineering;
use ManufacturingErp\Scheduling;
use ManufacturingErp\WorkOrders;

require __DIR__ . '/bootstrap.php';

$db = Database::connect();
$identity = new Identity($db);
$suffix = bin2hex(random_bytes(5));
$email = "finite-$suffix@example.test";
$password = 'Synthetic operations fixture!';
$login = $identity->initialize('Finite Capacity Fixture', 'OP-TEST', 'Capacity planners', 'CNY', 'Plant head', $email, $password);
$scope = $identity->scope($login['user'], $login['org']);
$master = new MasterData($db, $scope);
$network = new FactoryNetwork($db, $scope);
$owners = new FactoryOwnership($db, $scope);
$engineering = new ProductEngineering($db, $scope);
$scheduling = new Scheduling($db, $scope);
$workOrders = new WorkOrders($db, $scope);
$calendar = new FiniteCalendar($db, $scope);
$plans = new FinitePlans($db, $scope);
$dispatch = new FiniteDispatch($db, $scope);
$day = '2030-07-15';
$date = static fn(string $time): string => "$day $time:00";
$utc = static fn(int $time): string => gmdate('H:i', $time);

$plant = $network->createSite('site-a', 'PLANT-A', '装配工厂')['site_id'];
$otherPlant = $network->createSite('site-b', 'PLANT-B', '另一工厂')['site_id'];
$operator = $master->addMember('Second plant operator', "operator-$suffix@example.test", $password, 'production');
(new PlantConfirmations($db, $scope))->authorize($otherPlant, $operator, true);
$outside = $identity->scope($operator, $scope->org, $otherPlant);
$outsideAdmin = $identity->scope($scope->user, $scope->org, $otherPlant);
$department = $master->createDepartment('FAB', '制造部');
$centerA = $engineering->addCenter($department, 'CUT', '切割');
$centerB = $engineering->addCenter($department, 'FINISH', '精加工');
$m0 = $scheduling->addMachine($centerA, 'M0', '切割一号');
$m1 = $scheduling->addMachine($centerB, 'M1', '精加工一号');
$m2 = $scheduling->addMachine($centerB, 'M2', '精加工备用');
$location = $master->addLocation('MATERIAL', '工厂备料');
$owners->assign('location', $location, $plant);
$raw = $master->addItem('RAW', '原料', 'ea', 'purchase', 100, 0);
$product = $master->addItem('FINISHED', '批量产品', 'ea', 'manufacture', 600, 1);
$network->mapItem($plant, $product);
$engineering->publishBom($product, $day, [['item' => $raw, 'quantity' => 1000, 'uom' => 'ea']]);
$routing = $engineering->publishRoute($product, $day, [
    ['center' => $centerA, 'label' => 'A', 'setup_minutes' => 0, 'run_seconds_per_unit' => 3600],
    ['center' => $centerB, 'label' => 'B', 'setup_minutes' => 0, 'run_seconds_per_unit' => 7200],
]);
$inventory = new Inventory($db, $scope);
$inventory->openingBalance('supply', $raw, $location, 'LOT-A', 'ea', 1000, 100, $day);
$work = $workOrders->create('work', 'WO-FINITE-1', $product, 1000, $day, $day, $day)['work_id'];
$workOrders->approve($work);
$owners->assign('work', $work, $plant);
[$opA, $opB] = array_map('intval', array_column($workOrders->details($work)['operations'], 'id'));
$plans->promise('commit', $plant, $work, $date('12:30'), 100);
$setup = [
    ['machine_id' => $m0, 'setup' => [$centerA => 0], 'shifts' => [[$date('09:00'), $date('17:00')]]],
    ['machine_id' => $m1, 'setup' => [$centerB => 0], 'shifts' => [[$date('08:00'), $date('17:00')]]],
    ['machine_id' => $m2, 'setup' => [$centerB => 1800], 'shifts' => [[$date('11:00'), $date('17:00')]]],
];
$calendarId = $calendar->publish('calendar', $plant, $day, 'UTC', $setup)['calendar_id'];
$preview = fn(string $key, string $reason) => $plans->preview($key, $plant, $date('08:00'), $date('17:00'), $date('10:00'), $reason)['plan_id'];
$baseline = $preview('baseline', '日计划');
$planned = $plans->detail($plant, $baseline);
$step = $planned['result'][$opB];
same([$m1, '10:00', '12:00', 0], [$step['machine_id'], $utc($step['start']), $utc($step['end']), $step['late_minutes']], 'ERP-01 baseline respects predecessor and open shifts');
same([$calendarId, $routing, 1000], [$planned['snapshot']['calendar_id'], $planned['snapshot']['works'][$work]['route_id'],
    $planned['snapshot']['materials']['stock'][$raw]], 'ERP-01 input snapshot contains actual resource, route, and material versions');
same([], $dispatch->schedule($plant), 'candidate cannot dispatch');
$plans->transition('approve-base', $plant, $baseline, 1, 'approve');
same([], $dispatch->schedule($plant), 'approval does not activate a plan');
$plans->transition('publish-base', $plant, $baseline, 1, 'publish');
$workOrders->release($work);
rejects(409, fn() => $dispatch->act('before-a', $plant, $baseline, $opB, 'start', $date('10:00')), 'predecessor must finish first', '前序');
$beforeA = $preview('before-actual', '未开工时的候选');
$dispatch->act('start-a', $plant, $baseline, $opA, 'start', $date('09:00'));
rejects(409, fn() => $plans->transition('stale-actual', $plant, $beforeA, 1, 'approve'), 'ERP-05 starting an operation invalidates previous proposal', '重新生成');
$dispatch->act('finish-a', $plant, $baseline, $opA, 'report', $date('10:00'), 1000);

$beforeFailure = $preview('before-failure', '停机前候选');
$setup[1]['downtime'] = [[$date('10:00'), $date('17:00')]];
$calendar->publish('failure', $plant, $day, 'UTC', $setup);
same(true, in_array('设备班次或停机日历已更新', array_column($plans->recommendations($plant), 'cause'), true),
    'ERP-02 changed downtime recommends replanning the published schedule');
rejects(409, fn() => $plans->transition('stale-calendar', $plant, $beforeFailure, 1, 'approve'), 'ERP-05 stale calendar invalidates approval', '重新生成');
$retry = $preview('replan', 'M1 设备故障');
$plan = $plans->detail($plant, $retry);
$step = $plan['result'][$opB];
same([$m2, '11:00', '13:30', 1800, 60], [$step['machine_id'], $utc($step['start']), $utc($step['end']), $step['setup_seconds'], $step['late_minutes']],
    'ERP-02 alternate machine spends 30 minutes on setup and finishes 60 minutes late');
same([$m1, $baseline, true], [$plan['comparison'][$opB]['machine_id'], $dispatch->schedule($plant)[1]['plan_id'], $plan['result'][$opA]['locked']],
    'ERP-02 published baseline stays live while completed A is locked in replan');
rejects(409, fn() => $plans->move('cannot-move-a', $plant, $retry, 1, $opA, $m0, $date('12:00')), 'ERP-05 locked step cannot move', '冻结');
same('machine_occupied', $plans->move('downtime-move', $plant, $retry, 1, $opB, $m1, $date('10:00'))['reason'], 'ERP-04 machine downtime is shown as a move conflict');
rejects(409, fn() => $plans->transition('approve-occupied', $plant, $retry, 2, 'approve'), 'ERP-04 conflict prevents approval', 'machine_occupied');
$plans->move('undo-move', $plant, $retry, 2, $opB, null, '');
rejects(404, fn() => (new FinitePlans($db, $outsideAdmin))->transition('wrong-approval', $plant, $retry, 3, 'approve'), 'ERP-06 other site cannot approve');
rejects(404, fn() => (new FiniteDispatch($db, $outside))->act('wrong-start', $plant, $baseline, $opB, 'start', $date('10:00')), 'ERP-06 other site cannot report');
$plans->transition('approve-replan', $plant, $retry, 3, 'approve');
$plans->transition('publish-replan', $plant, $retry, 3, 'publish');
same([$retry, 'M2'], [$dispatch->schedule($plant)[1]['plan_id'], $dispatch->schedule($plant)[1]['machine']], 'ERP-03 dispatch switches after publication');
rejects(409, fn() => $dispatch->act('old-start', $plant, $baseline, $opB, 'start', $date('11:00')), 'old dispatch cannot start', '派工版本');
rejects(409, fn() => $scheduling->book('legacy-overwrite', $opB, $m1, $date('10:00'), $date('12:00')), 'legacy booking cannot bypass approved schedule', '后继方案');
$dispatch->act('start-b', $plant, $retry, $opB, 'start', $date('11:00'));
rejects(409, fn() => (new OperationExecution($db, $scope))->report('legacy-report', $opB, $date('11:00'), $date('12:00'), 0, 0),
    'original report action must use published dispatch', '通过当前发布');
$dispatch->act('pause-b', $plant, $retry, $opB, 'pause', $date('11:45'));
$dispatch->act('resume-b', $plant, $retry, $opB, 'start', $date('12:00'));
rejects(409, fn() => $dispatch->act('overreport', $plant, $retry, $opB, 'report', $date('13:30'), 900, 200), 'excess yield is rejected', '超过剩余');
$receipt = $dispatch->act('finish-b', $plant, $retry, $opB, 'report', $date('13:30'), 900, 100, 100, 50);
same(true, $receipt == $dispatch->act('finish-b', $plant, $retry, $opB, 'report', $date('13:30'), 900, 100, 100, 50),
    'ERP-03 report replay returns original receipt');
$actual = $dispatch->schedule($plant)[1];
same(['completed', 900, 100, 8100], [$actual['state'], $actual['good_milli'], $actual['scrap_milli'], $actual['active_seconds']],
    'ERP-03 persisted yield and active time excludes the pause');
same(1, (int) $db->row('SELECT COUNT(*) AS total FROM operation_actuals WHERE org_id=? AND operation_id=?', [$scope->org, $opB])['total'],
    'real workshop actuals ledger records one operation');

$shortWork = $workOrders->create('short', 'WO-SHORT', $product, 1000, $day, $day, $day)['work_id'];
$workOrders->approve($shortWork);
$owners->assign('work', $shortWork, $plant);
same(true, in_array(['cause' => '当前可用物料不足', 'affected' => 'WO-SHORT'], $plans->recommendations($plant), true),
    'ERP-02 material shortage identifies the affected work order for replanning');
$shortOperation = (int) $workOrders->details($shortWork)['operations'][0]['id'];
$shortPlan = $preview('shortage', '试排新增工单');
same('material_shortage', $plans->move('shortage-move', $plant, $shortPlan, 1, $shortOperation, $m0, $date('15:00'))['reason'],
    'ERP-04 manual move never bypasses shortage');
rejects(409, fn() => $plans->transition('no-shortage-publish', $plant, $shortPlan, 2, 'approve'), 'ERP-04 insufficient material blocks publishing');

finish('Finite capacity and dispatch');
if (in_array('--fixture', $argv, true)) {
    $inventory->openingBalance('second-batch', $raw, $location, 'LOT-B', 'ea', 1000, 100, $day);
    $editable = $preview('editable', '拖曳试排');
    echo json_encode(['email' => $email, 'password' => $password, 'site' => $plant, 'plan' => $retry,
        'editable' => $editable, 'operation' => $shortOperation, 'busy_machine' => $m0], JSON_THROW_ON_ERROR) . "\n";
}
