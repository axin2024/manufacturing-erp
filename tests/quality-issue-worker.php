<?php

declare(strict_types=1);

use ManufacturingErp\{BusinessError, Database, Identity, Value, WorkMaterials};

require __DIR__ . '/bootstrap.php';
$request = Value::fromJson(fgets(STDIN));
$db = Database::connect();
$scope = (new Identity($db))->scope($request['user'], $request['org']);
echo "ready\n";
fflush(STDOUT);
if (trim((string) fgets(STDIN)) === 'publish') {
    try {
        $result = (new WorkMaterials($db, $scope))->issue($request['key'], $request['material'], $request['lot'],
            $request['location'], 1000, $request['day']);
        echo Value::json(['status' => 201, 'issue_id' => $result['issue_id']]) . PHP_EOL;
    } catch (BusinessError $error) {
        echo Value::json(['status' => $error->status, 'message' => $error->getMessage()]) . PHP_EOL;
    }
}
