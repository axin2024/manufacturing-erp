<?php

declare(strict_types=1);

use ManufacturingErp\BatchWorker;
use ManufacturingErp\Database;
use ManufacturingErp\DemoScenario;
use ManufacturingErp\FinanceLedger;
use ManufacturingErp\Identity;
use ManufacturingErp\Inventory;
use ManufacturingErp\MasterData;
use ManufacturingErp\Planning;
use ManufacturingErp\ProductEngineering;
use ManufacturingErp\Scheduling;
use ManufacturingErp\Value;
use ManufacturingErp\WorkOrders;

require __DIR__ . '/bootstrap.php';

require __DIR__ . '/WebTestClient.php';

$base = (string) getenv('ERP_HTTP_URL');
if (!preg_match('#\Ahttp://127\.0\.0\.1:[0-9]{2,5}\z#', $base)) {
    throw new RuntimeException('Set ERP_HTTP_URL to the disposable ERP server on 127.0.0.1.');
}
$db = Database::connect();
$identity = new Identity($db);
$tag = bin2hex(random_bytes(5));
$password = 'Dedicated HTTP integration passphrase!';
$adminEmail = 'workspace-owner-' . $tag . '@example.test';
$fixture = (new DemoScenario($db))->install($adminEmail, $password);
$stock = $fixture['objects'];
$foreignEmail = 'workspace-outside-' . $tag . '@example.test';
$external = $identity->initialize('Unrelated HTTP group', 'UNRELATED', 'Unrelated factory', 'CNY', 'External administrator',
    $foreignEmail, $password);
$adminId = $identity->authenticate($adminEmail, $password);
$scope = $identity->scope($adminId, $fixture['org_id']);
$warehouseEmail = 'workspace-warehouse-' . $tag . '@example.test';
$master = new MasterData($db, $scope);
$master->addMember('<Warehouse operator>', $warehouseEmail, $password, 'warehouse');
$vendorName = 'Surface finishing plant';
$supplier = $master->addParty('SURFACE', $vendorName, 'supplier');
$raw = $master->addLocation('RAW-VENDOR', 'Vendor staging');
$input = $master->addItem('QA-RAW', 'Inspection blank', 'ea', 'purchase', 100, 0);
$tradeMaster = new MasterData($db, $identity->scope($adminId, $fixture['trade_org_id']));
$tradeMaster->addItem('QA-RAW', 'Inspection blank', 'ea', 'purchase', 100, 0);
$tradeWarehouse = $tradeMaster->addLocation('TRADE-HTTP', 'Inbound group transfers');
$output = $master->addItem('QA-COATED', 'Coated blank', 'ea', 'subcontract', 200, 0);
$day = $fixture['as_of'];
(new ProductEngineering($db, $scope))->publishBom($output, $day, [['item' => $input, 'quantity' => 1000, 'uom' => 'ea']]);
$vendorLot = (new Inventory($db, $scope))->openingBalance('http-vendor-stock', $input, $raw, 'HTTP-VENDOR-STOCK', 'ea', 3000, 100, $day)['lot_id'];
$works = new WorkOrders($db, $scope);

$client = new WebTestClient($base);
$guest = $client->get('/?page=session');
same(303, $client->get('/', false)['status'], 'Guests are sent to the login page');
same(401, $client->get('/?page=planning')['status'], 'Unauthenticated API access returns 401');
same(false, $guest['body']['authenticated'], 'Anonymous session can obtain an antiforgery token');
same(true, str_contains($guest['headers']['set-cookie'] ?? '', 'HttpOnly'), 'Session cookie is HttpOnly');
same(true, str_contains($guest['headers']['set-cookie'] ?? '', 'SameSite=Lax'), 'Session cookie has SameSite=Lax');
$login = ['email' => $adminEmail, 'password' => $password];
same(403, $client->post('login', $login, '')['status'], 'Login requires the session token');
same(401, $client->post('login', ['email' => $adminEmail, 'password' => 'wrong'], $guest['body']['csrf'])['status'], 'Bad credentials are rejected');
$authenticated = $client->post('login', $login, $guest['body']['csrf']);
same(200, $authenticated['status'], 'Valid credentials sign in');
$csrf = $authenticated['body']['csrf'];
same(true, $csrf !== $guest['body']['csrf'], 'Login rotates the antiforgery token');
same($fixture['org_id'], $authenticated['body']['organization_id'], 'Login enters the manufacturing ledger');
same(2, count($authenticated['body']['organizations']), 'UI offers both authorized organizations');
require_once __DIR__ . '/network-http-flows.php';
checkNetworkWorkbench($base,$db);
$html = $client->get('/', false);
same(200, $html['status'], 'Workspace renders an HTML page');
same(true, str_contains($html['body'], '合成数据回放'), 'Workspace identifies synthetic data');
same(true, str_contains($html['body'], '¥20.00'), 'Workspace renders the verified material variance');
same(true, str_contains($html['headers']['content-security-policy'], "frame-ancestors 'none'"), 'Authenticated pages disallow framing');
$sales = $client->get('/?page=sales&id=' . $stock['sales_order_id'], false);
same(200, $sales['status'], 'Sales details are available in the workspace');
same(true, str_contains($sales['body'], 'SO-DEVICE-100'), 'Workspace resolves the same sales instance');
$mrpPlannerEmail = 'workspace-mrp-' . $tag . '@example.test';
$master->addMember('Material planning operator', $mrpPlannerEmail, $password, 'planner');
$mrpPlanner = new WebTestClient($base);
$mrpPlanner->post('login', ['email' => $mrpPlannerEmail, 'password' => $password],
    $mrpPlanner->get('/?page=session')['body']['csrf']);
$mrpPath = '/?page=planning&id=' . $stock['planning_run_id'];
$net = $mrpPlanner->get($mrpPath)['body']['tables'][0];
same('net-requirements', $net['class'], 'Only the net requirements table pins the material column');
$netByCode = array_column($net['rows'], null, 'code');
same(100_000, $netByCode['PIN']['shortage_milli'], 'The original plan preserves the exact pin shortage');
same(0, $netByCode['MODULE']['shortage_milli'], 'The module is fully covered in the same plan');
same(false, isset($netByCode['MODULE']['_links']['shortage_milli']), 'Zero shortage remains a plain value');
$tracePath = explode('#', $netByCode['PIN']['_links']['shortage_milli'], 2)[0];
$trace = $mrpPlanner->get($tracePath)['body'];
same('100 件', $trace['planning_trace']['quantity'], 'Shortage details show the selected amount and base unit');
same('SO-DEVICE-100', $trace['planning_trace']['sources'][1]['label'], 'Shortage points to the original demand order');
same(200, $mrpPlanner->get($trace['planning_trace']['sources'][1]['url'])['status'], 'Planner can open the referenced demand');
$pegs = array_column($trace['tables'][0]['rows'], null, 'document');
same(70_000, $pegs['PIN-OPEN-70']['qty_milli'], 'The historical stock lot contributes precisely 70');
same(30_000, $pegs['PO-INCOMING-30']['qty_milli'], 'The original purchase order contributes precisely 30');
same(200, $mrpPlanner->get($pegs['PIN-OPEN-70']['_links']['document'])['status'], 'Planner can open the counted lot');
same(200, $mrpPlanner->get($pegs['PO-INCOMING-30']['_links']['document'])['status'], 'Planner can open the counted purchase order');
same(404, $mrpPlanner->get($mrpPath . '&ref=' . str_repeat('0', 64))['status'], 'Unknown requirements cannot resolve inside a valid run');
if ($evidence = getenv('ERP_TEST_SHORTAGE_BROWSER_EVIDENCE')) {
    $browser = proc_open(['python', '-B', __DIR__ . '/planning-shortage-browser.py', $evidence],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__),
        getenv() + ['ERP_BROWSER_EMAIL' => $mrpPlannerEmail, 'ERP_BROWSER_PASSWORD' => $password, 'ERP_BROWSER_MRP_PAGE' => $mrpPath]);
    same(true, is_resource($browser), 'Start the planning shortage browser check');
    same(0, proc_close($browser), 'Planner can identify the material through scrolling and open the exact shortage at both widths');
}
$csv = $client->get('/?page=export&kind=lot-trace&id=' . $stock['substitute_lot_id'], false);
same(200, $csv['status'], 'Browser can download the lot recall CSV');
same(true, str_starts_with($csv['body'], "\xEF\xBB\xBF"), 'Binary response preserves the CSV BOM');
same(true, str_contains($csv['body'], 'SHIP-DEVICE-98'), 'Downloaded recall file contains the actual shipment');
same('attachment; filename="lot-trace-' . $stock['substitute_lot_id'] . '.csv"', $csv['headers']['content-disposition'], 'The exported filename is stable');

$vendorWorkInput = ['number' => 'WO-COATING', 'item' => $output, 'quantity' => '2', 'engineering_on' => $day,
    'starts_on' => $day, 'due_on' => $day, 'request_key' => 'http-vendor-work'];
$vendorWork = $client->post('create-work', $vendorWorkInput, $csrf)['body']['work_id'];
$client->post('approve-work', ['id' => $vendorWork], $csrf);
same(409, $client->post('release-work', ['id' => $vendorWork], $csrf)['status'], 'Outside processing requires an approved vendor contract');
same(true, str_contains($client->get('/?page=vendors', false)['body'], 'WO-COATING'), 'Vendor picker shows the unsigned outside work order');
$contractResult = $client->post('create-vendor-contract', ['work' => $vendorWork, 'number' => 'OUT-COATING', 'supplier' => $supplier,
    'unit_fee' => '1.00', 'posted_on' => $day, 'request_key' => 'http-vendor-order'], $csrf);
same(201, $contractResult['status'], 'Buyer records the chosen outside supplier and fee');
$contract = $contractResult['body']['subcontract_id'];
same('released', $client->post('release-work', ['id' => $vendorWork], $csrf)['body']['state'], 'Contract makes outside production releasable');
$material = $works->details($vendorWork)['materials'][0]['id'];
$extra = $client->post('authorize-material', ['material' => $material, 'kind' => 'overage', 'use_item' => $input, 'quantity' => '0.5',
    'reason' => 'Additional setup blanks', 'request_key' => 'http-vendor-extra'], $csrf)['body']['authorization_id'];
same(true, str_contains($client->get('/?page=vendors&id=' . $contract, false)['body'], 'HTTP-VENDOR-STOCK'), 'Outside dispatch picks a real input lot');
$dispatchInput = ['id' => $contract, 'material' => $material, 'lot' => $vendorLot, 'location' => $raw, 'quantity' => '2.5',
    'posted_on' => $day, 'request_key' => 'http-vendor-send', 'overage' => $extra];
$dispatchResponse = $client->post('send-vendor-material', $dispatchInput, $csrf);
same(201, $dispatchResponse['status'], 'Warehouse sends authorized stock to the contractor');
$dispatch = $dispatchResponse['body']['dispatch_id'];
$receiptResult = $client->post('receive-vendor-output', ['id' => $contract, 'location' => $raw, 'lot' => 'OUT-COATED', 'quantity' => '2',
    'posted_on' => $day, 'request_key' => 'http-vendor-receive', 'uses' => [['dispatch_id' => $dispatch, 'quantity' => '2']]], $csrf);
same(201, $receiptResult['status'], 'Subcontract output uses actual dispatched inputs');
same(400, $receiptResult['body']['actual_minor'], 'Input values and contract fee are both capitalized');
$pendingVendorLot = $receiptResult['body']['inspection_id'];
same('2', $client->get('/?page=quality&id=' . $pendingVendorLot)['body']['details']['待检'], 'Vendor output appears in quality');
$recoveryInput = ['dispatch' => $dispatch, 'location' => $raw, 'quantity' => '0.25', 'posted_on' => $day,
    'reason' => 'Unused material received from vendor', 'request_key' => 'http-vendor-recover'];
$recovery = $client->post('return-vendor-material', $recoveryInput, $csrf);
same(250, $recovery['body']['outside_milli'], 'Material physically returned reduces contractor custody');
$lossInput = ['dispatch' => $dispatch, 'quantity' => '0.25', 'posted_on' => $day, 'reason' => 'Supplier reported tooling loss',
    'request_key' => 'http-vendor-loss'];
$lost = $client->post('write-off-vendor-material', $lossInput, $csrf);
same(0, $lost['body']['outside_milli'], 'The separately posted loss clears remaining contractor custody');
same($lost['body']['recovery_id'], $client->get('/?page=receipt&operation=vendor.recover&request_key=http-vendor-loss')['body']['result']['recovery_id'],
    'Vendor reconciliation is recoverable by request key');
$feeResult = $client->post('match-vendor-fee', ['fee' => $receiptResult['body']['fee_id'], 'invoice' => 'VENDOR-COATING-01',
    'amount' => '1.75', 'posted_on' => $day, 'reason' => 'Approved supplier rebate', 'request_key' => 'http-vendor-fee'], $csrf);
same(-25, $feeResult['body']['variance_minor'], 'Confirmed fee difference remains signed');

$productionEmail = 'workspace-production-' . $tag . '@example.test';
$master->addMember('Workshop coordinator', $productionEmail, $password, 'production');
$production = new WebTestClient($base);
$production->post('login', ['email' => $productionEmail, 'password' => $password], $production->get('/?page=session')['body']['csrf']);
$workPath = '/?page=work&id=' . $stock['work_id'];
$workSteps = $production->get($workPath)['body']['tables'][0]['rows'];
same([1, 2], array_map('intval', array_column($workSteps, 'sequence_no')), 'Frozen work steps preserve their original order');
same(['总装工位', '负载检测工位'], array_column($workSteps, 'center_name'), 'Each step shows its designated work center');
same(['ASSEMBLY-1', 'TEST-1'], array_column($workSteps, 'machine_code'), 'Actual reservations still identify the machines separately');
$vendorPath = '/?page=vendors&id=' . $contract;
$balance = $production->get($vendorPath)['body']['tables'][0]['rows'][0];
same([2500, 250, 2250, 2000, 250, 0], array_map(static fn (string $key): int => (int) $balance[$key],
    ['sent_milli', 'returned_milli', 'send_return_gap_milli', 'used_milli', 'loss_milli', 'outside_milli']),
    'Physical send-return gap remains distinct from vendor custody after separate consumption and write-off');
same('ea', $balance['base_uom'], 'The material reconciliation uses the lot item base unit');
if ($workshopEvidence = getenv('ERP_TEST_WORKSHOP_BROWSER_EVIDENCE')) {
    $workshopBrowser = proc_open(['python', '-B', __DIR__ . '/workshop-browser.py', $workshopEvidence],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR], $workshopPipes, dirname(__DIR__),
        getenv() + ['ERP_BROWSER_EMAIL' => $productionEmail, 'ERP_BROWSER_PASSWORD' => $password,
            'ERP_BROWSER_WORK_PAGE' => $workPath, 'ERP_BROWSER_VENDOR_WORK_PAGE' => '/?page=work&id=' . $vendorWork,
            'ERP_BROWSER_VENDOR_PAGE' => $vendorPath]);
    same(true, is_resource($workshopBrowser), 'Start the workshop order and vendor reconciliation browser check');
    same(0, proc_close($workshopBrowser), 'Production can verify ordered stations and exact material differences at both widths');
}

$qualityEmail = 'workspace-quality-' . $tag . '@example.test';
$master->addMember('Inspection officer', $qualityEmail, $password, 'quality');
$qualityClient = new WebTestClient($base);
$qualityToken = $qualityClient->post('login', ['email' => $qualityEmail, 'password' => $password],
    $qualityClient->get('/?page=session')['body']['csrf'])['body']['csrf'];
$unshippedQualityPath = '/?page=quality&id=' . $pendingVendorLot;
same('0 ea', $qualityClient->get($unshippedQualityPath)['body']['quality_summary']['deliverable'], 'Pending stock cannot be delivered');
$partialDecision = $qualityClient->post('decide-inspection', ['id' => $pendingVendorLot, 'version' => 1, 'accepted' => '1',
    'rejected' => '0', 'rework' => '0', 'measured_on' => $day, 'reason' => 'One vendor piece passed, the other remains pending',
    'request_key' => 'http-vendor-partial-inspection'], $qualityToken);
same('partial', $partialDecision['body']['state'], 'Partial inspection releases only the accepted physical stock');
same(['status' => '部分完成', 'released' => '1 ea', 'deliverable' => '1 ea'], $qualityClient->get($unshippedQualityPath)['body']['quality_summary'],
    'A released and unshipped vendor piece appears immediately');
$inspectionPath = '/?page=quality&id=' . $stock['inspection_id'];
$inspectionView = $qualityClient->get($inspectionPath)['body'];
same(['status' => '已完成', 'released' => '98 台', 'deliverable' => '0 台'], $inspectionView['quality_summary'],
    'Historic acceptance is distinct from available stock after dispatch');
$reworkDecision = $inspectionView['tables'][0]['rows'][0];
$reworkPath = $reworkDecision['_links']['rework_order_id'];
same('/?page=work&id=' . $stock['rework_id'], $reworkPath, 'Quality decision identifies its own rework order');
$reworkView = $qualityClient->get($reworkPath)['body'];
same($inspectionPath . '#' . $reworkDecision['_anchor'], array_column($reworkView['links'], 'url', 'label')['原检验判定'],
    'Rework returns to its exact original versioned decision');
if ($qualityEvidence = getenv('ERP_TEST_QUALITY_BROWSER_EVIDENCE')) {
    $qualityBrowser = proc_open(['python', '-B', __DIR__ . '/quality-delivery-browser.py', $qualityEvidence],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR], $qualityPipes, dirname(__DIR__),
        getenv() + ['ERP_BROWSER_EMAIL' => $qualityEmail, 'ERP_BROWSER_PASSWORD' => $password,
            'ERP_BROWSER_QUALITY_PAGE' => $inspectionPath, 'ERP_BROWSER_PARTIAL_QUALITY_PAGE' => $unshippedQualityPath,
            'ERP_BROWSER_REWORK_PAGE' => $reworkPath]);
    same(true, is_resource($qualityBrowser), 'Start the quality and delivery browser check');
    same(0, proc_close($qualityBrowser), 'Quality can compare release and available quantities and trace rework at both widths');
}

$sourcing = $client->get('/?page=sourcing')['body']['tables'][0]['rows'][0];
$billId = $client->get('/?page=payables&id=' . $stock['payable_id'])['body']['links'][0]['url'];
$journals = $client->get('/?page=journals&period=' . $day)['body']['tables'][0]['rows'];
$journal = $journals[0]['id'];
$screens = [
    '/?page=purchases' => 'PO-PIN-SHORTAGE-100',
    '/?page=purchases&id=' . $stock['planned_order_id'] => 'RC-NET-SHORTAGE',
    '/?page=sourcing' => '已定标',
    '/?page=sourcing&id=' . $sourcing['id'] => 'BID-PIN',
    '/?page=inbound&id=' . $stock['planned_receipt_id'] => 'PIN-ORDERED-100',
    '/?page=inventory' => '批次库存',
    '/?page=inventory&id=' . $stock['substitute_lot_id'] => '加强定位销',
    '/?page=trace&direction=downstream&id=' . $stock['substitute_lot_id'] => 'SHIP-DEVICE-98',
    '/?page=trace&direction=upstream&id=' . $stock['finished_lot_id'] => 'PIN-R-10',
    '/?page=work' => 'WO-DEVICE-100',
    '/?page=work&id=' . $stock['work_id'] => '成本差异汇总',
    '/?page=vendors' => 'OUT-COATING',
    '/?page=vendors&id=' . $contract => 'VENDOR-COATING-01',
    '/?page=quality' => 'DEVICE-FINISHED-100',
    '/?page=quality&id=' . $stock['inspection_id'] => '判定记录',
    '/?page=shipments' => 'SHIP-DEVICE-98',
    '/?page=shipments&id=' . $stock['shipment_id'] => '6370.00',
    '/?page=finance' => '关期快照摘要',
    '/?page=finance&period=' . $day => '期末应收应付',
    '/?page=receivables&open=1' => '6370.00',
    '/?page=receivables&id=' . $stock['receivable_id'] => '关联交货单',
    '/?page=payables&id=' . $stock['payable_id'] => '1560.00',
    $billId => 'RC-NET-SHORTAGE',
    '/?page=journals&period=' . $day => '下载凭证 CSV',
    '/?page=journals&id=' . $journal => '借贷分录',
    '/?page=trial&cutoff=2037-06-30' => '6370.00',
    '/?page=intercompany' => '法人物流及对应金额',
];
foreach ($screens as $route => $expected) {
    $response = $client->get($route, false);
    same(200, $response['status'], 'Render ' . $route);
    same(true, str_contains($response['body'], $expected), 'Expected data on ' . $route);
}
$cost = $client->get('/?page=work&id=' . $stock['work_id'])['body'];
$summaries = array_values(array_filter($cost['tables'], static fn(array $table): bool => $table['title'] === '成本差异汇总'));
same(2000, (int) array_column($summaries[0]['rows'], 'variance_minor', 'element')['material'], 'Workbench reports actual material variance');
same(404, $client->get('/?page=payables&id=' . $stock['receivable_id'])['status'], 'AR cannot be read through the AP route');
$openReview = $client->get('/?page=finance&period=' . $day)['body'];
same('开放', $openReview['details']['状态'], 'Open fiscal review is distinguishable from archived snapshots');

$rfq = $client->post('create-rfq', ['number' => 'RFQ-HTTP', 'item' => $input, 'quantity' => '3.5', 'needed_on' => $day,
    'request_key' => 'http-rfq-' . $tag], $csrf);
same(201, $rfq['status'], 'Buyer can open an RFQ through HTTP');
$rfqId = $rfq['body']['request_id'];
$quote = $client->post('record-quote', ['id' => $rfqId, 'supplier' => $supplier, 'number' => 'QUOTE-HTTP',
    'unit_price' => '1.25', 'available_on' => $day, 'valid_until' => $day, 'request_key' => 'http-quote-' . $tag], $csrf);
same(201, $quote['status'], 'Quote form creates a supplier response');
$quoteId = $quote['body']['quote_id'];
same($quoteId, $client->post('award-rfq', ['id' => $rfqId, 'quote_id' => $quoteId, 'decision_on' => $day], $csrf)['body']['quote_id'],
    'Award selects the recorded quote');
$purchase = $client->post('create-purchase', ['number' => 'PO-HTTP', 'supplier' => $supplier, 'ordered_on' => $day,
    'request_key' => 'http-po-' . $tag, 'lines' => [
        ['item' => $input, 'uom' => 'ea', 'quantity' => '3.5', 'unit_price' => '1.25', 'due_on' => $day, 'quote_id' => $quoteId],
    ]], $csrf);
same(201, $purchase['status'], 'Buyer creates a purchase order against an accepted quote');
$orderId = $purchase['body']['order_id'];
$line = $purchase['body']['line_ids'][0];
same('issued', $client->post('issue-purchase', ['id' => $orderId], $csrf)['body']['state'], 'Purchase is issued from the workbench');
$purchaseScreen = $client->get('/?page=purchases&id=' . $orderId, false);
same(true, str_contains($purchaseScreen['body'], 'name="lines[0][line_id]"'), 'Purchase receipt form renders repeatable batch controls');
same(true, str_contains($purchaseScreen['body'], 'QA-RAW · 待收 3.5 ea'), 'Receipt can pick the item by name and remaining amount');
$notice = ['id' => $orderId, 'source' => 'SUPPLIER-PORTAL', 'external_number' => 'CONFIRM-42'];
$watch = $client->post('watch-receipt', $notice + ['request_key' => 'watch-receipt'], $csrf);
same(202, $watch['status'], 'Warehouse can register a supplier receipt tracking job');
$watchId = $watch['body']['job_id'];
$worker = new BatchWorker($db);
same('waiting_external', $worker->next()['state'], 'The tracked event is not complete before the supplier receipt exists');
same(null, $worker->next(), 'An unresolved external dependency is not reprocessed in a tight loop');
$waiting = $client->get('/?page=jobs&id=' . $watchId)['body'];
same('等待外部结果', $waiting['details']['状态'], 'The workbench reports that the job is waiting outside ERP');
same('/?page=purchases&id=' . $orderId, $waiting['links'][0]['url'], 'A waiting job links to its source purchase order');
same([$watchId], array_column($client->get('/?page=jobs&state=waiting_external')['body']['tables'][0]['rows'], 'id'),
    'The job list shows only waiting external matches in this ledger');
same([], $client->get('/?page=jobs&state=waiting_external&changed_since=2060-01-01')['body']['tables'][0]['rows'],
    'The job list respects the lower bound on update date');
$cancelWatch = $client->post('watch-receipt', [...$notice, 'external_number' => 'CONFIRM-CANCEL', 'request_key' => 'watch-cancel'], $csrf);
$cancelWatchId = $cancelWatch['body']['job_id'];
same('waiting_external', $worker->next()['state'], 'A second empty track request can wait independently');
same('cancelled', $client->post('cancel-job', ['id' => $cancelWatchId], $csrf)['body']['state'], 'Waiting external jobs can be cancelled');
$inboundBay = $master->addLocation('DOCK-2', 'Second inbound bay');
$receiptData = $notice + ['number' => 'RC-HTTP', 'received_on' => $day, 'request_key' => $watch['body']['event_key'], 'lines' => [
    0 => ['line_id' => $line, 'lot' => 'HTTP-LOT-A', 'location' => $raw, 'quantity' => '1.125'],
    2 => ['line_id' => $line, 'lot' => 'HTTP-LOT-B', 'location' => $inboundBay, 'quantity' => '2.375'],
]];
$client->submitAndDropResponse('receive-purchase', $receiptData, $csrf,
    fn(): bool => $db->row("SELECT 1 FROM operation_receipts WHERE org_id=? AND kind='purchase.receive' AND request_key=?",
        [$scope->org, $receiptData['request_key']]) !== null);
$recovered = $client->get('/?page=receipt&operation=purchase.receive&request_key=' . $receiptData['request_key']);
same(200, $recovered['status'], 'The receipt is discoverable after the client disconnects without reading the response');
$receiptId = $recovered['body']['result']['receipt_id'];
same(['SUPPLIER-PORTAL', 'CONFIRM-42'], [$recovered['body']['result']['source'], $recovered['body']['result']['external_number']],
    'The durable event identifies the originating system and external document number');
$form = $client->submit('receive-purchase', $receiptData, $csrf);
same(303, $form['status'], 'Retrying the browser form preserves the original receipt and supports a deleted middle row');
$receiptReplay = [...$receiptData, 'lines' => array_values($receiptData['lines'])];
$postedReceipt = $client->post('receive-purchase', $receiptReplay, $csrf);
same(201, $postedReceipt['status'], 'Repeating the same request after final receipt returns the stored result');
same($receiptId, $postedReceipt['body']['receipt_id'], 'JSON retry returns the durable receipt ID');
same('/?page=inbound&id=' . $receiptId, $form['headers']['location'], 'Browser lands on the original receipt');
same(1, (int) $db->row('SELECT COUNT(*) AS total FROM receipts WHERE org_id=? AND order_id=?', [$scope->org, $orderId])['total'],
    'There is only one posted receipt after both retries');
same($watchId, $worker->next()['job_id'], 'The original tracking job resumes when its exact event is durable');
$confirmed = $client->get('/?page=jobs&id=' . $watchId)['body'];
same('已完成', $confirmed['details']['状态'], 'The original job marks the external notice as matched');
same('/?page=inbound&id=' . $receiptId, $confirmed['tables'][0]['rows'][0]['_links']['result'], 'Matched notice links to the already posted receipt');
$result = Value::fromJson($db->row('SELECT result FROM batch_rows WHERE org_id=? AND job_id=?', [$scope->org, $watchId])['result']);
same($adminId, (int) $result['received_by'], 'The matched result preserves the person who posted the receipt');
same(64, strlen($result['payload_digest']), 'The matched result preserves the submitted payload digest');
same(null, $worker->next(), 'The receipt job finishes once and a cancelled job stays cancelled');
$wrongWatchId = $client->post('watch-receipt', [...$notice, 'id' => $stock['planned_order_id'], 'request_key' => 'notice-wrong-order'], $csrf)['body']['job_id'];
same('rejected', $worker->next()['state'], 'A notice cannot silently settle a different purchase order');
same('失败', $client->get('/?page=jobs&id=' . $wrongWatchId)['body']['details']['状态'], 'Mismatched notice is visible as a failed job');

$validItem = ['code' => 'SELECT-GOOD', 'name' => 'Good row', 'uom' => 'ea', 'sourcing' => 'purchase', 'standard_cost_minor' => 100, 'lead_days' => 1];
$badItem = ['lead_days' => 'invalid'] + $validItem;
$batch = $client->post('enqueue-job', ['kind' => 'items', 'request_key' => 'items-selected-retry', 'rows' => [
    $validItem, ['code' => 'SELECT-SECOND'] + $badItem, ['code' => 'SELECT-THIRD'] + $badItem, ['code' => 'SELECT-FOURTH'] + $badItem,
]], $csrf)['body']['job_id'];
for ($index = 0; $index < 4; $index++) {
    $worker->next();
}
$batchUrl = '/?page=jobs&id=' . $batch;
same(true, str_contains($client->get($batchUrl, false)['body'], 'name="rows[]"'), 'Batch detail has a multiple selection for retryable rows');
$retry = ['id' => $batch, 'request_key' => 'selected-retry-receipt', 'rows' => [4, 2, 1, 4, 99]];
$client->submitAndDropResponse('retry-job-selection', $retry, $csrf,
    fn(): bool => $db->row("SELECT 1 FROM operation_receipts WHERE org_id=? AND kind='jobs.retry_selection' AND request_key=?",
        [$scope->org, $retry['request_key']]) !== null);
$retryReceipt = $client->get('/?page=receipt&operation=jobs.retry_selection&request_key=' . $retry['request_key'])['body']['result'];
same(2, $retryReceipt['requeued_rows'], 'Lost HTTP response can be recovered for exactly the two eligible selected rows');
same([1, 2, 4, 99], array_column($retryReceipt['rows'], 'row_no'), 'Durable receipt deduplicates and lists the complete selection');
same(['skipped', 'requeued', 'requeued', 'skipped'], array_column($retryReceipt['rows'], 'outcome'), 'Receipt reports each accepted and skipped line');
same('行号不存在。', $retryReceipt['rows'][3]['reason'], 'Missing row includes the specific rejection reason');
same(['succeeded', 'pending', 'rejected', 'pending'], array_column($client->get($batchUrl)['body']['tables'][0]['rows'], 'state'),
    'Selected retry does not modify previously successful or unselected failed rows');
$worker->next();
$worker->next();
$retryForm = $client->submit('retry-job-selection', $retry, $csrf);
same(303, $retryForm['status'], 'Replaying the browser form lands on the same job');
$retryHtml = $client->get($retryForm['headers']['location'], false)['body'];
same(true, str_contains($retryHtml, '第 99 行 · 行号不存在。'), 'Browser shows the skipped selection with its reason');
same($retryReceipt, $client->get('/?page=receipt&operation=jobs.retry_selection&request_key=' . $retry['request_key'])['body']['result'],
    'Retrying with the original key returns the original result after both selected rows fail again');
same([1, 2, 1, 2], array_column($client->get($batchUrl)['body']['tables'][0]['rows'], 'attempts'),
    'The worker executed the two chosen rows only once more');
same(409, $client->post('retry-job-selection', ['rows' => [3]] + $retry, $csrf)['status'], 'Same request key rejects a changed selection');
same(null, $worker->next(), 'Duplicate response recovery does not re-enqueue rows');

$inboundTable = $client->get('/?page=inbound&id=' . $receiptId)['body']['tables'][0];
$receivedLines = $inboundTable['rows'];
same(['收货库位', '批次', '实收数量'], array_slice(array_values($inboundTable['columns']), 0, 3),
    'The inbound workbench prioritizes the posted location, lot, and quantity');
same([['RAW-VENDOR', 'HTTP-LOT-A', '1.125 ea'], ['DOCK-2', 'HTTP-LOT-B', '2.375 ea']], array_map(
    static fn(array $row): array => [$row['location_code'], $row['lot_code'], $row['received_quantity']], $receivedLines),
    'Receipt lines retain their own posted location and exact base-unit quantity');
if ($evidence = getenv('ERP_TEST_INBOUND_BROWSER_EVIDENCE')) {
    $browser = proc_open(['python', '-B', __DIR__ . '/inbound-browser.py', $evidence], [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes, dirname(__DIR__), getenv() + ['ERP_BROWSER_EMAIL' => $warehouseEmail, 'ERP_BROWSER_PASSWORD' => $password,
            'ERP_BROWSER_ORDER_ID' => (string) $orderId]);
    same(true, is_resource($browser), 'Start receiving browser check');
    same(0, proc_close($browser), 'Receipt location, lot and quantity are visible together on desktop and phone');
}
same([1125, 2375], array_column($receivedLines, 'pending_milli'), 'Each confirmed batch has its own pending inspection');
$inspectId = $receivedLines[0]['inspection_id'];
$qcInput = ['id' => $inspectId, 'version' => 1, 'accepted' => '1', 'rejected' => '0', 'measured_on' => $day,
    'reason' => 'Initial incoming sample released.', 'request_key' => 'http-qc-' . $tag];
$firstQC = $client->post('decide-inspection', $qcInput, $csrf);
same(201, $firstQC['status'], 'QC can approve whole and decimal quantities over HTTP');
same(125, $firstQC['body']['pending_milli'], 'Partial release retains the exact fractional balance');
same($firstQC['body']['decision_id'], $client->post('decide-inspection', $qcInput, $csrf)['body']['decision_id'],
    'Resubmitting the decision preserves its previous version and movement IDs');
same(409, $client->post('decide-inspection', [...$qcInput, 'request_key' => 'http-stale-' . $tag], $csrf)['status'],
    'A second actor with a stale inspection version cannot overwrite the first decision');
$finalQC = $client->post('decide-inspection', [...$qcInput, 'version' => 2, 'accepted' => '0', 'rejected' => '0.125',
    'request_key' => 'http-qc-final-' . $tag], $csrf);
same('completed', $finalQC['body']['state'], 'Latest version disposes of the remaining quantity');

$apScreen = $client->get('/?page=payables', false);
same(true, str_contains($apScreen['body'], 'RC-HTTP / HTTP-LOT-A'), 'Invoice matching can select the unmatched receipt by lot');
$invoiceInput = ['supplier' => $supplier, 'number' => 'AP-HTTP', 'posted_on' => $day, 'due_on' => '2037-06-30',
    'request_key' => 'http-invoice-' . $tag, 'lines' => [
        ['receipt_line_id' => $receivedLines[0]['id'], 'amount' => '1.50'],
        ['receipt_line_id' => $receivedLines[1]['id'], 'amount' => '3.00'],
    ]];
$invoice = $client->post('post-purchase-bill', $invoiceInput, $csrf);
same(201, $invoice['status'], 'Accounts payable matches both receipt lines');
same(12, $invoice['body']['variance_minor'], 'UI posts the actual procurement price difference');
same($invoice['body']['bill_id'], $client->post('post-purchase-bill', $invoiceInput, $csrf)['body']['bill_id'], 'Invoice replay keeps its original journal');
$settleInput = ['id' => $invoice['body']['payable_id'], 'reference' => 'AP-HTTP-PAYMENT', 'amount' => '2.20',
    'posted_on' => $day, 'request_key' => 'http-settlement-' . $tag];
$settled = $client->post('settle-open-item', $settleInput, $csrf);
same(201, $settled['status'], 'Finance can partially settle an open item');
same(230, $settled['body']['open_minor'], 'Partial settlement preserves outstanding cents');
same($settled['body']['journal_id'], $client->post('settle-open-item', $settleInput, $csrf)['body']['journal_id'],
    'Settlement replay cannot deduct twice');

$adjustInput = ['number' => 'ADJUST-HTTP', 'posted_on' => $day, 'reason' => 'Month-end freight correction',
    'request_key' => 'http-adjustment-' . $tag, 'corrects_journal_id' => $journal,
    'lines' => [['account' => 'GENERAL_EXPENSE', 'amount' => '1.18'], ['account' => 'BANK', 'amount' => '-1.18']]];
$adjusted = $client->post('post-adjustment', $adjustInput, $csrf);
same(201, $adjusted['status'], 'Balanced signed decimal adjustment can be posted');
same(118, $client->get('/?page=journals&id=' . $adjusted['body']['journal_id'])['body']['tables'][0]['rows'][1]['credit_minor'],
    'Adjustment view preserves the financial credit');
same(422, $client->post('post-adjustment', [...$adjustInput, 'lines' => [
    ['account' => 'GENERAL_EXPENSE', 'amount' => '999999999999999999.99'], ['account' => 'BANK', 'amount' => '-1.18'],
]], $csrf)['status'], 'Out-of-range decimal is rejected before integer conversion');

$transferPage = $client->get('/?page=intercompany&target=' . $fixture['trade_org_id'], false);
same(true, str_contains($transferPage['body'], 'TRADE-HTTP'), 'Transfer form can select target warehouse from the authorized ledger');
same(403, $client->get('/?page=intercompany&target=' . $external['org'])['status'], 'Target picker cannot disclose a foreign ledger’s locations');
$transferInput = ['number' => 'TRANSFER-HTTP', 'destination' => $fixture['trade_org_id'], 'lot' => $vendorLot,
    'from' => $raw, 'to' => $tradeWarehouse, 'destination_code' => 'HTTP-TRADE-BATCH', 'quantity' => '0.250', 'posted_on' => $day,
    'request_key' => 'http-transfer-' . $tag];
$transfer = $client->post('transfer-between-organizations', $transferInput, $csrf);
same(201, $transfer['status'], 'Operator posts both intercompany sides');
same(25, $transfer['body']['amount_minor'], 'Transfer uses exact carrying value');
same($transfer['body']['destination_lot_id'], $client->post('transfer-between-organizations', $transferInput, $csrf)['body']['destination_lot_id'],
    'Intercompany retry reuses the destination inventory batch');

$dock = $master->addLocation('SHIP-DOCK', 'Shipping dock');
$customer = $master->addParty('BUYER-HTTP', 'Outbound HTTP customer', 'customer');
$opening = $client->post('open-stock', ['item' => $input, 'location' => $raw, 'code' => 'HTTP-OUTBOUND', 'uom' => 'ea',
    'quantity' => '5', 'unit_cost' => '1.00', 'posted_on' => $day, 'request_key' => 'open-outbound-' . $tag], $csrf);
same(201, $opening['status'], 'Warehouse records opening balance');
$outboundLot = $opening['body']['lot_id'];
$moved = $client->post('move-stock', ['id' => $outboundLot, 'from' => $raw, 'to' => $dock, 'quality' => 'available',
    'quantity' => '2', 'posted_on' => $day, 'request_key' => 'move-outbound-' . $tag], $csrf);
same(201, $moved['status'], 'Warehouse transfers a batch to the dispatch dock');
$sale = $client->post('create-sale', ['number' => 'SO-HTTP-OUTBOUND', 'customer' => $customer, 'request_key' => 'sale-outbound-' . $tag,
    'deliveries' => [
        ['line' => 1, 'item' => $input, 'unit_price' => '3.50', 'due_on' => $day, 'quantity' => '2'],
        ['line' => 1, 'item' => $input, 'unit_price' => '3.50', 'due_on' => '2037-06-25', 'quantity' => '1'],
    ]], $csrf);
same(201, $sale['status'], 'Sales can split one line into two confirmed dates');
[$firstDemand, $secondDemand] = $sale['body']['demand_ids'];
$saleOrder = $sale['body']['order_id'];
$saleCommitment = '/?page=sales&id=' . $saleOrder . '&demand=' . $firstDemand;
same('草稿', $client->get($saleCommitment)['body']['details']['承诺量'], 'Draft quantity is not a published sales commitment');
same([$firstDemand, $secondDemand], $client->post('freeze-sale', ['id' => $saleOrder], $csrf)['body']['demand_ids'], 'Both sales installments freeze together');
$demandScreen = $client->get($saleCommitment, false);
same(true, str_contains($demandScreen['body'], 'HTTP-OUTBOUND / SHIP-DOCK · 2'), 'Worklist shows the unallocated balance by batch and bin');
$holdInput = ['demand' => $firstDemand, 'stock_bin' => $outboundLot . ':' . $dock, 'quantity' => '1', 'request_key' => 'hold-outbound-' . $tag];
$reserved = $client->post('reserve-stock', $holdInput, $csrf);
same(201, $reserved['status'], 'Stock is reserved against the chosen frozen demand');
$released = $client->post('release-reservation', ['id' => $reserved['body']['reservation_id'], 'reason' => 'Regroup physical picking',
    'request_key' => 'release-outbound-' . $tag], $csrf);
same(1000, $released['body']['released_milli'], 'Releasing a reservation returns the unshipped quantity');
$reserveAgain = $client->post('reserve-stock', [...$holdInput, 'request_key' => 'hold-again-outbound-' . $tag], $csrf);
$outboundReservation = $reserveAgain['body']['reservation_id'];
$dispatchScreen = $client->get('/?page=shipments&customer=' . $customer, false);
same(true, str_contains($dispatchScreen['body'], 'SO-HTTP-OUTBOUND / HTTP-OUTBOUND'), 'Shipment form shows customer-specific allocations');
$sentInput = ['number' => 'SHIP-HTTP-OUTBOUND', 'customer' => $customer, 'dispatched_on' => $day,
    'request_key' => 'shipped-outbound-' . $tag, 'lines' => [['reservation_id' => $outboundReservation, 'quantity' => '1']]];
$sent = $client->post('dispatch-delivery', $sentInput, $csrf);
same(201, $sent['status'], 'Delivery uses the active reservation');
same(350, $sent['body']['lines'][0]['revenue_minor'], 'Dispatch posts the sales amount from the frozen order');
same(100, $sent['body']['lines'][0]['cogs_minor'], 'Dispatch posts the exact batch carrying cost');
same($sent['body']['shipment_id'], $client->post('dispatch-delivery', $sentInput, $csrf)['body']['shipment_id'], 'Dispatch replay does not ship a second time');
$commitment = $client->get($saleCommitment)['body'];
same(['来源订单' => 'SO-HTTP-OUTBOUND · 第 1 行 / 第 1 批', '承诺量' => '2 ea', '已交量' => '1 ea', '未交量' => '1 ea'],
    array_intersect_key($commitment['details'], array_flip(['来源订单', '承诺量', '已交量', '未交量'])),
    'Partial dispatch shows the source order, confirmed quantity, shipped volume, and open volume together');
same('/?page=sales&id=' . $saleOrder, $commitment['links'][0]['url'], 'The commitment points to its source order');
if ($evidence = getenv('ERP_TEST_SALES_BROWSER_EVIDENCE')) {
    $salesEmail = 'workspace-sales-' . $tag . '@example.test';
    $master->addMember('Sales representative', $salesEmail, $password, 'sales');
    $browser = proc_open(['python', '-B', __DIR__ . '/sales-browser.py', $evidence], [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes, dirname(__DIR__), getenv() + ['ERP_BROWSER_EMAIL' => $salesEmail, 'ERP_BROWSER_PASSWORD' => $password,
            'ERP_BROWSER_ORDER_ID' => (string) $saleOrder, 'ERP_BROWSER_DEMAND_ID' => (string) $firstDemand]);
    same(true, is_resource($browser), 'Start sales commitment browser check');
    same(0, proc_close($browser), 'Sales commitment and source-order navigation verified');
}
$cancelDemand = $client->post('cancel-demand', ['id' => $firstDemand, 'reason' => 'Customer cancelled the remainder'], $csrf);
same(200, $cancelDemand['status'], 'Sales can cancel the remaining volume after a partial delivery');
same('1 ea · 已取消', $client->get($saleCommitment)['body']['details']['未交量'], 'The cancelled remainder is identified explicitly');
$disposition = $cancelDemand['body']['dispositions'][0];
same('shipping', $disposition['source_kind'], 'Cancel preserves a traceable disposition for the already dispatched units');
same('resolved', $client->post('resolve-disposition', ['id' => $disposition['id'],
    'reason' => 'Keep the completed shipment and invoice'], $csrf)['body']['state'], 'A planner records the disposition');

$buildOn = '2037-06-18';
$dept = $master->createDepartment('SHOP-HTTP', 'HTTP engineering shop');
$engineering = new ProductEngineering($db, $scope);
$center = $engineering->addCenter($dept, 'SHOP-HTTP', 'Bench production');
$scheduling = new Scheduling($db, $scope);
$machine = $scheduling->addMachine($center, 'MACHINE-HTTP', 'HTTP fabrication bench');
$scheduling->addShift($center, $buildOn . ' 08:00:00', $buildOn . ' 17:00:00');
$product = $master->addItem('HTTP-PRODUCED', 'HTTP assembled part', 'ea', 'manufacture', 650, 0);
$engineering->publishBom($product, $day, [['item' => $input, 'quantity' => 1000, 'uom' => 'ea']]);
$engineering->publishRoute($product, $day, [['center' => $center, 'label' => 'HTTP Bench Assembly', 'setup_minutes' => 1, 'run_seconds_per_unit' => 5]]);
$workInput = ['number' => 'WO-HTTP-PRODUCTION', 'item' => $product, 'quantity' => '2', 'engineering_on' => $day,
    'starts_on' => $buildOn, 'due_on' => $buildOn, 'request_key' => 'new-web-work-' . $tag];
$newWork = $client->post('create-work', $workInput, $csrf);
same(201, $newWork['status'], 'Planning can create a shop order with a frozen routing by HTTP');
$workId = $newWork['body']['work_id'];
same('approved', $client->post('approve-work', ['id' => $workId], $csrf)['body']['state'], 'Shop order proceeds to capacity reservation');
same(409, $client->post('release-work', ['id' => $workId], $csrf)['status'], 'Workbench cannot release an unscheduled operation');
$bookPage = $client->get('/?page=work&id=' . $workId, false);
same(true, str_contains($bookPage['body'], 'MACHINE-HTTP'), 'Work screen lists machines in the frozen work centers');
$detail = $works->details($workId);
$operationId = $detail['operations'][0]['id'];
$lineId = $detail['materials'][0]['id'];
$booked = $client->post('book-operation', ['operation' => $operationId, 'machine' => $machine, 'starts_at' => $buildOn . 'T08:00',
    'ends_at' => $buildOn . 'T09:00', 'request_key' => 'work-book-' . $tag], $csrf);
same(201, $booked['status'], 'Planner reserves working time in the actual shift');
same('released', $client->post('release-work', ['id' => $workId], $csrf)['body']['state'], 'Reserved shop order can be released');
same('paused', $client->post('pause-work', ['id' => $workId, 'reason' => 'Machine setup check'], $csrf)['body']['state'],
    'Production can pause the released order');
same('released', $client->post('resume-work', ['id' => $workId], $csrf)['body']['state'], 'An unstarted paused order resumes as released');
$overage = $client->post('authorize-material', ['material' => $lineId, 'kind' => 'overage', 'use_item' => $input,
    'quantity' => '0.50', 'reason' => 'Extra physical blanks for setup', 'request_key' => 'work-overage-' . $tag], $csrf);
same(201, $overage['status'], 'Planner authorizes exact excess quantity');
$issueInput = ['material' => $lineId, 'lot' => $outboundLot, 'location' => $raw, 'quantity' => '2.50',
    'posted_on' => $buildOn, 'request_key' => 'work-issue-http-' . $tag];
same(409, $client->post('issue-material', $issueInput, $csrf)['status'], 'Warehouse cannot issue excess stock without the approval');
$issueResult = $client->post('issue-material', $issueInput + ['overage' => $overage['body']['authorization_id']], $csrf);
same(201, $issueResult['status'], 'Approved material issue posts the exact requested lot quantity');
$issueId = $issueResult['body']['issue_id'];
$actual = $client->post('report-operation', ['operation' => $operationId, 'starts_at' => $buildOn . 'T08:00',
    'ends_at' => $buildOn . 'T08:30', 'labor_rate' => '16', 'overhead_rate' => '4', 'request_key' => 'work-actual-http-' . $tag], $csrf);
same(1800, $actual['body']['actual_seconds'], 'Actual time remains separate from standard capacity');
$workComplete = $client->get('/?page=work&id=' . $workId, false);
same(true, str_contains($workComplete['body'], '完工并提交质检'), 'Actual completion form shows after operations are posted');
$completedWork = $client->post('complete-work', ['id' => $workId, 'location' => $dock, 'lot' => 'HTTP-MANUFACTURED',
    'quantity' => '2', 'posted_on' => $buildOn, 'request_key' => 'work-complete-http-' . $tag,
    'uses' => [['issue_id' => $issueId, 'quantity' => '2']]], $csrf);
same(201, $completedWork['status'], 'Production reports output and sends it to inspection');
same(1200, $completedWork['body']['actual_minor'], 'Completed lot values consumed material, labor and overhead');
$closeInput = ['id' => $workId, 'posted_on' => $buildOn];
$blockedWork = $client->post('close-work', $closeInput, $csrf);
same(409, $blockedWork['status'], 'Work order with pending inspection and unused material cannot close');
same(true, in_array('pending_inspection', array_column($blockedWork['body']['blockers'], 'kind'), true), 'Pending inspection is named in the close response');
$returnedStock = $client->post('return-material', ['issue' => $issueId, 'location' => $raw, 'quantity' => '0.50',
    'posted_on' => $buildOn, 'request_key' => 'work-return-http-' . $tag], $csrf);
same(201, $returnedStock['status'], 'Unused material is returned from the original issue');
same('completed', $client->post('decide-inspection', ['id' => $completedWork['body']['inspection_id'], 'version' => 1,
    'accepted' => '2', 'rejected' => '0', 'rework' => '0', 'measured_on' => $buildOn, 'reason' => 'Two units conform',
    'request_key' => 'work-inspection-http-' . $tag], $csrf)['body']['state'], 'Internal production output is released by quality');
same('closed', $client->post('close-work', $closeInput, $csrf)['body']['state'], 'Reconciled work order closes in the same ledger');

$financeEmail = 'workspace-close-finance-' . $tag . '@example.test';
$master->addMember('Closing accountant', $financeEmail, $password, 'finance');
$financeClient = new WebTestClient($base);
$financeSession = $financeClient->get('/?page=session')['body'];
same(200, $financeClient->post('login', ['email' => $financeEmail, 'password' => $password], $financeSession['csrf'])['status'],
    'Accountant signs in with the finance role');
$closePeriodPath = '/?page=finance&period=' . $day;
$followingMonth = date('Y-m-d', strtotime($day . ' +1 month'));
$earlierPeriod = array_values(array_filter($financeClient->get('/?page=finance&period=' . $followingMonth)['body']['tables'][0]['rows'],
    static fn (array $row): bool => $row['kind'] === 'earlier_period_open' && $row['period_start'] === $day))[0];
same($closePeriodPath, $earlierPeriod['_links']['evidence'], 'Earlier open period links to its own review');

$closingLedger = new FinanceLedger($db, $scope);
$scopeOrg = $scope->org;
$localDiscrepancy = $closingLedger->post('test_close', 1, $day, 'Synthetic close discrepancy', [
    $closingLedger->line('AR', 100), $closingLedger->line('AP', -20), $closingLedger->line('WIP', 30), $closingLedger->line('BANK', -110),
]);
$futureDiscrepancy = $closingLedger->post('test_close', 2, $followingMonth, 'Following month AR', [
    $closingLedger->line('AR', 50), $closingLedger->line('BANK', -50),
]);
$foreignCurrency = $closingLedger->post('test_close', 3, $day, 'Foreign currency AR', [
    $closingLedger->line('AR', 60, 'USD'), $closingLedger->line('BANK', -60, 'USD'),
]);
$remoteOrganization = $fixture['trade_org_id'];
$remoteJournal = $transfer['body']['destination_journal_id'];
$localJournal = $transfer['body']['source_journal_id'];
$transferId = $transfer['body']['transfer_id'];
$transferCasePath = '/?page=intercompany&id=' . $transferId;
$localJournalPath = '/?page=journals&id=' . $localJournal;
$db->run('UPDATE journal_lines SET debit_minor=debit_minor+1 WHERE org_id=? AND journal_id=? AND line_no=1', [$scopeOrg, $localDiscrepancy]);
$db->run('UPDATE journal_lines SET debit_minor=debit_minor+1 WHERE org_id=? AND journal_id=? AND line_no=1', [$remoteOrganization, $remoteJournal]);
try {
    $blockedReview = $financeClient->get($closePeriodPath)['body'];
    $blockers = array_column($blockedReview['tables'][0]['rows'], null, 'evidence');
    $directVoucher = $blockers['凭证借贷失衡 · ' . $localDiscrepancy]['_links']['evidence'];
    same('会计凭证 #' . $localDiscrepancy, $financeClient->get($directVoucher)['body']['title'], 'Unbalanced voucher opens exact entry');
    $ar = $blockers['往来余额与总账不符 · 应收']['_links']['evidence'];
    $ap = $blockers['往来余额与总账不符 · 应付']['_links']['evidence'];
    $wip = $blockers['在制子账与总账不符']['_links']['evidence'];
    foreach (['AR' => $ar, 'AP' => $ap, 'WIP' => $wip] as $account => $route) {
        $voucherList = $financeClient->get($route)['body'];
        same(true, str_starts_with($voucherList['details']['会计科目'], $account . ' · '), 'Close routes to the matching account');
        same('CNY', $voucherList['details']['币种'], 'Subledger comparison uses the organization currency');
        same(date('Y-m-t', strtotime($day)), $voucherList['details']['截止日期'], 'Evidence uses the same review cutoff');
        $ids = array_column($voucherList['tables'][0]['rows'], 'id');
        same(true, in_array($localDiscrepancy, $ids, true), 'Matching account journal appears in the ledger evidence');
        same([], array_values(array_intersect([$futureDiscrepancy, $foreignCurrency, $adjusted['body']['journal_id']], $ids)),
            'Evidence excludes future, wrong currency and unrelated accounts');
    }
    same($transferCasePath, $blockers['跨法人出入账未配对 · TRANSFER-HTTP']['_links']['evidence'], 'Pairing failure opens the exact transfer');
    $transferCase = $financeClient->get($transferCasePath)['body'];
    same([$transferId], array_column($transferCase['tables'][0]['rows'], 'id'), 'Transfer detail contains only the requested transfer');
    same([$localJournalPath], array_column($transferCase['links'], 'url'), 'Transfer only links the active organization’s voucher');
    same(404, $financeClient->get('/?page=journals&id=' . $remoteJournal)['status'], 'Counterparty journals stay in the counterparty ledger');

    if ($financeEvidence = getenv('ERP_TEST_FISCAL_BROWSER_EVIDENCE')) {
        $financeBrowser = proc_open(['python', '-B', __DIR__ . '/fiscal-evidence-browser.py', $financeEvidence],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $financePipes, dirname(__DIR__),
            getenv() + ['ERP_BROWSER_EMAIL' => $financeEmail, 'ERP_BROWSER_PASSWORD' => $password, 'ERP_BROWSER_FISCAL_PAGE' => $closePeriodPath,
                'ERP_BROWSER_AR_LEDGER' => $ar, 'ERP_BROWSER_WIP_LEDGER' => $wip, 'ERP_BROWSER_BLOCKED_JOURNAL' => $directVoucher,
                'ERP_BROWSER_TRANSFER_PAGE' => $transferCasePath, 'ERP_BROWSER_TRANSFER_JOURNAL' => $localJournalPath]);
        same(true, is_resource($financeBrowser), 'Start the fiscal evidence browser check');
        same(0, proc_close($financeBrowser), 'Accountants can follow monthly close evidence by keyboard at both widths');
    }
} finally {
    $db->run('UPDATE journal_lines SET debit_minor=debit_minor-1 WHERE org_id=? AND journal_id=? AND line_no=1', [$remoteOrganization, $remoteJournal]);
    $db->run('DELETE FROM journal_lines WHERE org_id=? AND journal_id IN (?,?,?)', [$scopeOrg, $localDiscrepancy, $futureDiscrepancy, $foreignCurrency]);
    $db->run('DELETE FROM journals WHERE org_id=? AND id IN (?,?,?)', [$scopeOrg, $localDiscrepancy, $futureDiscrepancy, $foreignCurrency]);
}

$closed = $client->post('close-period', ['period' => $day], $csrf);
same(200, $closed['status'], 'Financial period closes through the authorized HTTP action');
same($closed['body']['digest'], $client->get('/?page=finance&period=' . $day)['body']['details']['快照摘要'],
    'Financial workspace renders the persisted snapshot digest');
same($closed['body']['digest'], $client->post('close-period', ['period' => $day], $csrf)['body']['digest'], 'Repeated closing preserves the archived snapshot');
same(409, $client->post('post-adjustment', [...$adjustInput, 'number' => 'ADJUST-POST-CLOSE',
    'request_key' => 'http-adjust-closed-' . $tag], $csrf)['status'], 'New posting is refused after closure');

$posted = ['as_of' => '2037-06-01', 'horizon_on' => '2037-06-15', 'request_key' => 'http-mrp-' . $tag];
$submission = $client->post('calculate-plan', $posted, $csrf);
same(202, $submission['status'], 'Material planning submits a durable asynchronous job');
$jobId = $submission['body']['job_id'];
same($jobId, $client->post('calculate-plan', $posted, $csrf)['body']['job_id'], 'A repeated action delivers the same HTTP job receipt');
$receipt = '/?page=receipt&operation=jobs.enqueue&request_key=' . $posted['request_key'];
same($jobId, $client->get($receipt)['body']['result']['job_id'], 'Durable receipt is queryable by the original request key');
same($jobId, (new BatchWorker($db))->next()['job_id'], 'Worker takes the job published through HTTP');
$response = $client->get('/?page=jobs&id=' . $jobId, false);
same(true, str_contains($response['body'], '计划运行 #'), 'Task view links its successful result to the plan');
$db->insertRows('INSERT INTO batch_jobs (org_id,kind,format_version,total_rows,created_by,state,updated_at)',
    array_fill(0, 52, [$scope->org, 'items', 1, 1, $adminId, 'completed', '2060-01-01 00:00:00.123456']));
$pageOne = $client->get('/?page=jobs&state=completed&changed_since=2060-01-01')['body']['tables'][0];
same(50, count($pageOne['rows']), 'The job screen limits a page of identically-timed updates');
$pageTwo = $client->get($pageOne['next'])['body']['tables'][0];
same(2, count($pageTwo['rows']), 'The composite cursor reaches the rest of the same update timestamp');
same([], array_values(array_intersect(array_column($pageOne['rows'], 'id'), array_column($pageTwo['rows'], 'id'))),
    'The stable job ID tie-breaker prevents repeat rows when update timestamps match');
same(null, $pageTwo['next'], 'Filtered job pagination ends after the last match');

$change = $client->post('switch-org', ['org_id' => $fixture['trade_org_id']], $csrf);
same($fixture['trade_org_id'], $change['body']['organization_id'], 'User can select their other approved organization');
$csrf = $change['body']['csrf'];
same(404, $client->get('/?page=sales&id=' . $stock['sales_order_id'])['status'], 'Selected trading ledger cannot read a manufacturing order');
same(404, $client->get($receipt)['status'], 'Same user receives no old receipt while in another organization');
same('HTTP-TRADE-BATCH', $client->get('/?page=inventory&id=' . $transfer['body']['destination_lot_id'])['body']['title'],
    'Switching ledgers shows the separately posted inventory batch');
same(403, $client->post('switch-org', ['org_id' => $external['org']], $csrf)['status'], 'Organization selection does not allow unrelated access');

$warehouse = new WebTestClient($base);
$whStart = $warehouse->get('/?page=session')['body']['csrf'];
$whSignIn = $warehouse->post('login', ['email' => $warehouseEmail, 'password' => $password], $whStart);
same($fixture['org_id'], $whSignIn['body']['organization_id'], 'Worker sees its assigned ledger');
same(403, $warehouse->post('calculate-plan', $posted, $whSignIn['body']['csrf'])['status'], 'Warehouse role cannot enqueue an MRP calculation');
same(403, $warehouse->get('/?page=jobs&id=' . $jobId)['status'], 'Warehouse role cannot read MRP task output');
same(403, $warehouse->get('/?page=payables&id=' . $stock['payable_id'])['status'], 'Warehouse role cannot read an AP document');
same(403, $warehouse->get('/?page=export&kind=journals', false)['status'], 'Warehouse role cannot export journal entries');
same(403, $warehouse->post('decide-inspection', $qcInput, $whSignIn['body']['csrf'])['status'], 'Warehouse role cannot release an inspection');
same(404, $warehouse->get('/?page=receipt&operation=purchase.receive&request_key=' . $receiptData['request_key'])['status'],
    'Warehouse role cannot obtain another operator’s receipt by key');
same(409, $warehouse->post('receive-purchase', $receiptReplay, $whSignIn['body']['csrf'])['status'],
    'A request key already claimed by another operator cannot return their receipt or post again');
same(true, str_contains($warehouse->get('/', false)['body'], '&lt;Warehouse operator&gt;'), 'Workspace escapes operator names');

$other = new WebTestClient($base);
$otherToken = $other->get('/?page=session')['body']['csrf'];
$other->post('login', ['email' => $foreignEmail, 'password' => $password], $otherToken);
same(404, $other->get('/?page=jobs&id=' . $jobId)['status'], 'Unrelated organization cannot query a task by its ID');
same(404, $other->get('/?page=jobs&id=' . $watchId)['status'], 'Unrelated organizations cannot read a matched supplier event');
same(404, $other->get($receipt)['status'], 'An unrelated organization cannot query a receipt');
same(404, $other->get($transferCasePath)['status'], 'An unrelated ledger cannot follow the exact intercompany evidence');
same(404, $other->get($tracePath)['status'], 'An unrelated organization cannot trace the plan shortage');
same(404, $other->get('/?page=export&kind=lot-trace&id=' . $stock['substitute_lot_id'], false)['status'], 'Cross-tenant CSV request is refused');
same(404, $other->get('/?page=vendors&id=' . $contract)['status'], 'Cross-tenant vendor order lookup is refused');
same(404, $other->get($inspectionPath)['status'], 'Outside ledgers cannot access the inspection or its deliverable quantity');
same(404, $other->get($reworkPath)['status'], 'Outside ledgers cannot access the rework trace');
same(404, $other->get('/?page=journals&id=' . $journal)['status'], 'Cross-tenant journal lookup is refused');

$newOrg = $client->post('create-organization', ['code' => 'HTTP-SETUP', 'name' => 'Engineering pilot', 'currency' => 'CNY'], $csrf);
same(201, $newOrg['status'], 'Administrator creates a new ledger through the workbench');
$pilot = $newOrg['body']['org_id'];
$switchPilot = $client->post('switch-org', ['org_id' => $pilot], $csrf);
same($pilot, $switchPilot['body']['organization_id'], 'New ledger is immediately selectable');
$csrf = $switchPilot['body']['csrf'];
$setupEmail = 'workspace-plan-' . $tag . '@example.test';
$member = $client->post('add-member', ['name' => 'Pilot planner', 'email' => $setupEmail, 'password' => $password, 'role' => 'planner'], $csrf);
same(201, $member['status'], 'Administrator registers a planner in the new ledger');
$memberId = $member['body']['user_id'];
same(true, str_contains($client->get('/?page=members', false)['body'], $setupEmail), 'Group member listing shows the new account');
same(404, $client->post('set-membership', ['user' => $external['user'], 'role' => 'admin', 'enabled' => 1], $csrf)['status'],
    'Administrators cannot grant roles to an unrelated tenant account');
$department = $client->post('add-department', ['code' => 'PILOT', 'name' => 'Pilot workshop'], $csrf)['body']['department_id'];
$planner = new WebTestClient($base);
$plannerStart = $planner->get('/?page=session')['body']['csrf'];
$plannerLogin = $planner->post('login', ['email' => $setupEmail, 'password' => $password], $plannerStart);
same($pilot, $plannerLogin['body']['organization_id'], 'Planner enters the assigned pilot ledger');
$plannerCsrf = $plannerLogin['body']['csrf'];
same(403, $planner->get('/?page=members')['status'], 'Planner cannot browse account email addresses');
same(403, $planner->post('add-location', ['code' => 'PILOT', 'name' => 'Pilot area'], $plannerCsrf)['status'],
    'Planner cannot create a warehouse location');
same(201, $client->post('add-location', ['code' => 'PILOT', 'name' => 'Pilot area'], $csrf)['status'], 'Warehouse location is posted by an administrator');
same(201, $client->post('add-party', ['code' => 'PILOT-SRC', 'name' => 'Pilot supplier', 'kind' => 'supplier'], $csrf)['status'],
    'Supplier is available from the party directory');

$itemData = ['name' => 'Fixture component', 'uom' => 'ea', 'sourcing' => 'purchase', 'standard_cost' => '1.25', 'lead_days' => '2'];
$component = $planner->post('add-item', ['code' => 'SET-PART'] + $itemData, $plannerCsrf)['body']['item_id'];
$alternative = $planner->post('add-item', ['code' => 'SET-ALT'] + $itemData, $plannerCsrf)['body']['item_id'];
$product = $planner->post('add-item', ['code' => 'SET-PRODUCT', 'name' => 'Fixture assembly', 'sourcing' => 'manufacture'] + $itemData,
    $plannerCsrf)['body']['item_id'];
$materialPage = '/?page=master&id=' . $component;
same(['基础单位' => 'ea', '归属工厂' => '未配置归属工厂'], $planner->get($materialPage)['body']['header_details'],
    'An unassigned legacy material identifies its base unit without inventing a factory');
foreach (['CELL-A' => 'Assembly factory', 'CELL-B' => 'Packing factory'] as $code => $name) {
    $site = $client->post('create-network-site', ['request_key' => 'material-' . $code, 'code' => $code, 'name' => $name], $csrf);
    same(200, $site['status'], 'Register the material factory');
    same(200, $planner->post('map-site-item', ['site' => $site['body']['site_id'], 'item' => $component], $plannerCsrf)['status'],
        'Assign the material through the workbench');
}
$tomorrow = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
same(201, $planner->post('publish-conversion', ['item' => $component, 'uom' => 'box', 'effective_on' => $day, 'factor' => '5'], $plannerCsrf)['status'],
    'Planner publishes a packaging conversion');
same(201, $planner->post('publish-conversion', ['item' => $component, 'uom' => 'box', 'effective_on' => $tomorrow, 'factor' => '6'], $plannerCsrf)['status'],
    'Future conversion can coexist with the current one');
$materialScreen = $planner->get($materialPage)['body'];
same(['基础单位' => 'ea', '归属工厂' => 'CELL-A · Assembly factory、CELL-B · Packing factory'], $materialScreen['header_details'],
    'The material header reads persisted factory ownership and base unit');
same([['1 box = 6 ea', $tomorrow], ['1 box = 5 ea', $day]], array_map(
    static fn(array $row): array => [$row['relationship'], $row['effective_on']], $materialScreen['tables'][0]['rows']),
    'The editor reference distinguishes the two published conversion versions');
same(404, $other->get($materialPage)['status'], 'An unrelated organization cannot query material factory ownership');
if ($evidence = getenv('ERP_TEST_MATERIAL_BROWSER_EVIDENCE')) {
    $browser = proc_open(['python', '-B', __DIR__ . '/material-browser.py', $evidence], [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes, dirname(__DIR__), getenv() + ['ERP_BROWSER_EMAIL' => $setupEmail, 'ERP_BROWSER_PASSWORD' => $password,
            'ERP_BROWSER_MATERIAL' => $materialPage, 'ERP_BROWSER_EFFECTIVE_ON' => $day]);
    same(true, is_resource($browser), 'Start material editor browser check');
    same(0, proc_close($browser), 'Material header, responsive editor and published conversion verified');
}
$center = $planner->post('add-center', ['department' => $department, 'code' => 'CELL', 'name' => 'Assembly cell'], $plannerCsrf)['body']['center_id'];
$machine = $planner->post('add-machine', ['center' => $center, 'code' => 'BENCH', 'name' => 'Bench press'], $plannerCsrf)['body']['machine_id'];
$shift = ['center' => $center, 'starts_at' => $day . 'T08:00', 'ends_at' => $day . 'T16:00'];
same(201, $planner->post('add-shift', $shift, $plannerCsrf)['status'], 'Planner publishes a UTC shift');
same(409, $planner->post('add-shift', $shift, $plannerCsrf)['status'], 'The workbench rejects overlapping capacity shifts');
$engineering = '/?page=engineering&id=' . $product;
$engineeringHtml = $planner->get($engineering . '&on=' . $day, false)['body'];
same(true, str_contains($engineeringHtml, 'name="lines[0][alternatives][]"'), 'BOM form provides a multiselect for substitution');
same(true, str_contains($engineeringHtml, 'name="id" value="' . $product . '"'), 'Changing the effective date preserves the selected item');
$bomData = ['item' => $product, 'effective_on' => $day, 'lines' => [
    2 => ['item' => $component, 'quantity' => '2', 'uom' => 'box', 'loss_percent' => '1.25', 'alternatives' => [$alternative]],
]];
same(413, $planner->submit('publish-bom', ['_workbench' => '1'] + $bomData, $plannerCsrf)['status'],
    'A workbench form missing its final field is refused rather than posting a partial document');
$bomPost = $planner->submit('publish-bom', ['_workbench' => '1'] + $bomData + ['_complete' => '1'], $plannerCsrf);
same(303, $bomPost['status'], 'HTML submits a BOM with an alternative and a noncontiguous row index');
$bomUrl = $bomPost['headers']['location'];
$firstBom = $planner->get($bomUrl)['body'];
same(10_000, $firstBom['tables'][0]['rows'][0]['qty_per_milli'], 'BOM preserves the published transaction conversion');
same(125, $firstBom['tables'][0]['rows'][0]['loss_bps'], 'Loss is stored in basis points');
same('SET-ALT', $firstBom['tables'][0]['rows'][0]['alternatives'], 'BOM detail resolves the alternative code');
$bomData['effective_on'] = $tomorrow;
$bomData['lines'] = array_values($bomData['lines']);
$nextBom = $planner->post('publish-bom', $bomData, $plannerCsrf)['body'];
same(12_000, $planner->get($nextBom['url'])['body']['tables'][0]['rows'][0]['qty_per_milli'], 'New BOM applies the new version of the conversion');
$bomAt = $planner->get($engineering . '&on=' . $tomorrow)['body'];
same($nextBom['bom_id'], $bomAt['details']['BOM版本'], 'Engineering inquiry selects the version effective on the requested date');
$treeItems = [];
foreach (['ROOT' => 'manufacture', 'ASSEMBLY' => 'manufacture', 'PACK' => 'manufacture', 'OLD' => 'purchase', 'NEXT' => 'purchase'] as $key => $sourcing) {
    $treeItems[$key] = $planner->post('add-item', ['code' => 'TREE-' . $key, 'sourcing' => $sourcing] + $itemData,
        $plannerCsrf)['body']['item_id'];
}
$treeVersions = [];
foreach ([['ROOT', 'ASSEMBLY', $day, '2'], ['ASSEMBLY', 'PACK', $day, '3'],
    ['PACK', 'OLD', $day, '1.25'], ['PACK', 'NEXT', $tomorrow, '1.75']] as [$parent, $child, $date, $quantity]) {
    $posted = $planner->post('publish-bom', ['item' => $treeItems[$parent], 'effective_on' => $date, 'lines' => [
        ['item' => $treeItems[$child], 'quantity' => $quantity, 'uom' => 'ea'],
    ]], $plannerCsrf);
    same(201, $posted['status'], 'The tree fixture revision is published normally');
    $treeVersions[$parent . '-' . $child] = $posted['body']['bom_id'];
}
$treeEngineering = '/?page=engineering&id=' . $treeItems['ROOT'];
$rootUrl = '/?page=bom&id=' . $treeVersions['ROOT-ASSEMBLY'];
$dayTrees = [];
foreach ([$day => ['OLD', '1.25 ea'], $tomorrow => ['NEXT', '1.75 ea']] as $date => [$leaf, $quantity]) {
    $rootTree = $planner->get($rootUrl . '&on=' . $date)['body']['bom_tree'];
    same([$treeVersions['ROOT-ASSEMBLY'], $day, $date], [$rootTree['revision_id'], $rootTree['effective_on'], $rootTree['on']],
        'The selected root revision and its own effective date stay fixed for this expansion date');
    $assemblyBranch = $rootTree['components'][0]['branch_url'];
    $assembly = $planner->get($assemblyBranch)['body']['bom_tree'];
    same($treeVersions['ASSEMBLY-PACK'], $assembly['revision_id'], 'The assembly branch uses the published component revision');
    $pack = $planner->get($assembly['components'][0]['branch_url'])['body']['bom_tree'];
    same([$treeVersions['PACK-' . $leaf], $date, 'TREE-' . $leaf, $quantity, null],
        [$pack['revision_id'], $pack['on'], $pack['components'][0]['code'], $pack['components'][0]['quantity'], $pack['components'][0]['branch_url']],
        'Deeper branches preserve the lookup date and choose the matching leaf and quantity');
    $dayTrees[$date] = $assemblyBranch;
}
same(404, $other->get($dayTrees[$day])['status'], 'An unrelated ledger cannot read a BOM branch by URL');
same(409, $planner->get($bomUrl . '&on=' . $tomorrow)['status'], 'A superseded root cannot be mixed with a later expansion date');
if ($evidence = getenv('ERP_TEST_BOM_TREE_EVIDENCE')) {
    $browser = proc_open(['python', '-B', __DIR__ . '/bom-tree-browser.py', $evidence], [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes, dirname(__DIR__), getenv() + ['ERP_BROWSER_EMAIL' => $setupEmail, 'ERP_BROWSER_PASSWORD' => $password,
            'ERP_BROWSER_BOM_ENGINEERING' => $treeEngineering, 'ERP_BROWSER_BOM_ROOT' => (string) $treeVersions['ROOT-ASSEMBLY'],
            'ERP_BROWSER_BOM_DATE' => $day, 'ERP_BROWSER_BOM_NEXT_DATE' => $tomorrow]);
    same(true, is_resource($browser), 'Start BOM tree browser check');
    same(0, proc_close($browser), 'BOM tree expands the requested historical material branches at both widths');
}
$route = $planner->post('publish-route', ['item' => $product, 'effective_on' => $day, 'steps' => [
    ['center' => $center, 'label' => 'Press fit', 'setup_minutes' => 2, 'run_seconds_per_unit' => 30],
]], $plannerCsrf)['body'];
same(2, $planner->get($route['url'])['body']['tables'][0]['rows'][0]['setup_minutes'], 'Route detail shows standard preparation time');
$pilotWork = $planner->post('create-work', ['item' => $product, 'quantity' => '2', 'number' => 'WO-PILOT', 'engineering_on' => $day,
    'starts_on' => $day, 'due_on' => $day, 'request_key' => 'http-pilot-work'], $plannerCsrf)['body']['work_id'];
$workUrl = '/?page=work&id=' . $pilotWork;
$delegateEmail = 'workspace-delegate-' . $tag . '@example.test';
$delegateId = $client->post('add-member', ['name' => 'Pilot buyer', 'email' => $delegateEmail, 'password' => $password, 'role' => 'buyer'],
    $csrf)['body']['user_id'];
$delegate = new WebTestClient($base);
$delegateCsrf = $delegate->post('login', ['email' => $delegateEmail, 'password' => $password],
    $delegate->get('/?page=session')['body']['csrf'])['body']['csrf'];
$delegatedApproval = ['id' => $pilotWork, 'acting_for' => '1'];
$assignment = ['id' => $pilotWork, 'kind' => 'work', 'delegate_id' => $delegateId, 'hours' => '24'];
same(403, $delegate->post('approve-work', ['id' => $pilotWork], $delegateCsrf)['status'], 'Object access never gives the buyer direct approval');
same(403, $delegate->post('approve-work', $delegatedApproval, $delegateCsrf)['status'], 'An unassigned buyer cannot submit a delegated approval');
same(403, $planner->post('delegate-approval', ['delegate_id' => $external['user']] + $assignment, $plannerCsrf)['status'],
    'Planner cannot assign an unrelated account');
same(403, $delegate->post('delegate-approval', ['delegate_id' => $memberId] + $assignment, $delegateCsrf)['status'],
    'Buyer cannot redelegate an approval');
same(200, $planner->post('delegate-approval', $assignment, $plannerCsrf)['status'], 'Planner delegates a draft work order for 24 hours');
same('Pilot buyer', $db->row('SELECT u.name FROM approval_delegations d JOIN users u ON u.id=d.assigned_to
    WHERE d.org_id=? AND d.kind=? AND d.object_id=?', [$pilot, 'work', $pilotWork])['name'], 'The assignment is durable in MySQL');
$inbox = $delegate->get('/?page=home')['body']['tables'][0];
same($workUrl, $inbox['rows'][0]['_links']['id'], 'Personal workbench links to the original delegated document');
same(true, str_contains($delegate->get($workUrl, false)['body'], '代办批准'), 'Assigned operator can open the delegated approval form');
same(false, str_contains($delegate->get($workUrl, false)['body'], $delegateEmail), 'Delegation does not expose account email addresses');
same(404, $other->get($workUrl)['status'], 'An unrelated tenant cannot read the delegated order');
same(403, $other->post('approve-work', $delegatedApproval, $other->get('/?page=session')['body']['csrf'])['status'],
    'An unrelated tenant cannot act on a delegated order');
same(200, $planner->post('revoke-approval', $assignment, $plannerCsrf)['status'], 'Planner can withdraw a pending delegation');
same(403, $delegate->post('approve-work', $delegatedApproval, $delegateCsrf)['status'], 'Withdrawn delegation denies further approval');
same([], $delegate->get('/?page=home')['body']['tables'], 'Withdrawn assignment disappears from the inbox');
$planner->post('delegate-approval', $assignment, $plannerCsrf);
$db->run("UPDATE approval_delegations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE org_id=? AND kind='work' AND object_id=?", [$pilot, $pilotWork]);
same(403, $delegate->post('approve-work', $delegatedApproval, $delegateCsrf)['status'], 'Expired assignment denies approval without a cleanup job');
same('已失效', $delegate->get($workUrl)['body']['details']['委托状态'], 'Expired assignment can still be read on the original document');
$planner->post('delegate-approval', $assignment, $plannerCsrf);
same(303, $delegate->submit('approve-work', $delegatedApproval, $delegateCsrf)['status'], 'Delegated approval submits through the HTML endpoint');
same('已代办', $delegate->get($workUrl)['body']['details']['委托状态'], 'Document retains the completed assignment');
same(403, $delegate->post('approve-work', $delegatedApproval, $delegateCsrf)['status'], 'An accepted delegation cannot be executed again');
$approvedEvent = $db->row("SELECT actor_id,details FROM audit_events WHERE org_id=? AND event_type='work.approved' AND entity_id=?", [$pilot, $pilotWork]);
same($delegateId, (int) $approvedEvent['actor_id'], 'Audit records the signed-in buyer as the actual decision maker');
same($memberId, Value::fromJson($approvedEvent['details'])['delegated_by'], 'Audit separately identifies the delegating planner');
same(403, $delegate->post('release-work', ['id' => $pilotWork], $delegateCsrf)['status'], 'Delegation does not grant releasing or other planner actions');

$pilotPlanning = new Planning($db, $identity->scope($memberId, $pilot));
$firstPlan = $pilotPlanning->calculate('pilot-delegate-first', $day, $day, Planning::POLICY)['run_id'];
$planner->post('delegate-approval', ['id' => $firstPlan, 'kind' => 'plan'] + $assignment, $plannerCsrf);
$latestPlan = $pilotPlanning->calculate('pilot-delegate-latest', $day, $day, Planning::POLICY)['run_id'];
same([], $delegate->get('/?page=home')['body']['tables'], 'A new MRP run removes an obsolete approval from the inbox');
same(409, $delegate->post('approve-plan', ['id' => $firstPlan, 'acting_for' => '1'], $delegateCsrf)['status'],
    'Open delegation cannot bypass the latest-plan constraint');
same(200, $planner->post('delegate-approval', ['id' => $latestPlan, 'kind' => 'plan'] + $assignment, $plannerCsrf)['status'],
    'Scoped delegation also supports the latest material plan');
$approvedPlan = $delegate->post('approve-plan', ['id' => $latestPlan, 'acting_for' => '1'], $delegateCsrf);
same('approved', $approvedPlan['body']['state'], 'Buyer can approve the assigned MRP run');
same($delegateId, (int) $db->row('SELECT approved_by FROM mrp_runs WHERE org_id=? AND id=?', [$pilot, $latestPlan])['approved_by'],
    'MRP approval persists the actual operator in addition to the audit event');

$pendingPlan = $pilotPlanning->calculate('pilot-delegate-pending', $day, $day, Planning::POLICY)['run_id'];
$planner->post('delegate-approval', ['id' => $pendingPlan, 'kind' => 'plan'] + $assignment, $plannerCsrf);
$pilotRecord = $planner->get($workUrl)['body'];
same(180, $pilotRecord['tables'][0]['rows'][0]['standard_seconds'], 'Work order snapshots standard engineering time');
same(true, in_array($bomUrl, array_column($pilotRecord['links'], 'url'), true), 'Work order links to its original BOM revision');
same(true, in_array($route['url'], array_column($pilotRecord['links'], 'url'), true), 'Work order links to its original route revision');
same(201, $planner->post('book-operation', ['operation' => $pilotRecord['tables'][0]['rows'][0]['id'], 'machine' => $machine,
    'starts_at' => $day . 'T09:00', 'ends_at' => $day . 'T09:05', 'request_key' => 'http-pilot-book'], $plannerCsrf)['status'],
    'Planner books a production operation inside the published shift');
$calendar = $planner->get('/?page=capacity&from=' . $day . '&to=' . $day)['body'];
same($workUrl, $calendar['tables'][0]['rows'][0]['_links']['number'], 'Capacity calendar links to the booked work order');
same('BENCH', $calendar['tables'][0]['rows'][0]['machine'], 'Capacity calendar shows the assigned machine');
same('CELL', $calendar['tables'][1]['rows'][0]['code'], 'Capacity calendar shows the matching shift');
same(404, $other->get($bomUrl)['status'], 'Engineering version lookup is scoped to the ledger');
same(403, $warehouse->get($route['url'])['status'], 'Warehouse operators do not have engineering access');
$audit = $client->get('/?page=organizations')['body'];
same(true, in_array('bom.published', array_column($audit['tables'][2]['rows'], 'event_type'), true), 'Organization audit records the publication');
same(false, str_contains(Value::json($audit), $password), 'The audit excludes setup passwords');
same(200, $client->post('set-membership', ['user' => $memberId, 'role' => 'planner', 'enabled' => 0], $csrf)['status'],
    'An administrator can revoke a previously granted role');
same(401, $planner->get('/?page=capacity')['status'], 'Revoking the last ledger role invalidates the active session on the next request');
same(403, $delegate->post('approve-plan', ['id' => $pendingPlan, 'acting_for' => '1'], $delegateCsrf)['status'],
    'A delegation cannot outlive the delegating planner’s role');
same([], $delegate->get('/?page=home')['body']['tables'], 'Inactive grantors leave no actionable inbox entry');

$logout = $client->post('logout', [], $csrf);
same(false, $logout['body']['authenticated'], 'Logout invalidates current identity');
same(401, $client->get('/?page=sales')['status'], 'After logout protected content is inaccessible');
finish('HTTP session, workbench, asynchronous receipts and CSV isolation');
