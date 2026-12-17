<?php

declare(strict_types=1);

// Checks the rule for switching responses back on: late is late, so once the due
// date has passed an admin reopens responses by extending the due date, not with
// the switch. A shipment set not to auto-close at the deadline keeps its switch.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/response-switch-deadline.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE global_config (name TEXT PRIMARY KEY, value TEXT)');

$failures = 0;
$check = function (string $label, bool $actual, bool $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
};

$past = date('Y-m-d', strtotime('-3 days'));
$future = date('Y-m-d', strtotime('+3 days'));

$check('before the due date', Application_Service_Shipments::canReopenResponses(['response_deadline' => $future, 'auto_close_at_deadline' => 'yes']), true);
$check('after the due date', Application_Service_Shipments::canReopenResponses(['response_deadline' => $past, 'auto_close_at_deadline' => 'yes']), false);
$check('after the due date, auto-close unset', Application_Service_Shipments::canReopenResponses(['response_deadline' => $past]), false);
$check('after the due date, takes late responses', Application_Service_Shipments::canReopenResponses(['response_deadline' => $past, 'auto_close_at_deadline' => 'no']), true);
$check('no due date', Application_Service_Shipments::canReopenResponses(['response_deadline' => null, 'auto_close_at_deadline' => 'yes']), true);

// The switch endpoint refuses "on" with the same rule before it changes anything.
$controller = (string) file_get_contents(dirname(__DIR__) . '/application/modules/admin/controllers/ShipmentController.php');
$guard = strpos($controller, "\$switchStatus === 'on' && !Application_Service_Shipments::canReopenResponses(\$shipment)");
$update = strpos($controller, '$shipmentService->responseSwitch($shipmentId, $switchStatus)');
$check('endpoint checks the due date before switching', $guard !== false && $update !== false && $guard < $update, true);

if ($failures > 0) {
    echo "$failures check(s) failed\n";
    exit(1);
}
echo "response-switch-deadline: all checks passed\n";
