<?php

declare(strict_types=1);

// Checks that participants cannot be added to a shipment after its due date, or
// once it is cancelled, through any of the three enrollment writers: Enroll
// (shipItNow), Manage Enrollment (enrollShipmentParticipant) and the older Add
// Enrollments form (addEnrollementDetails). Extending the due date reopens it.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/enrollment-deadline.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE global_config (name TEXT, value TEXT, context TEXT)');
$pdo->exec('CREATE TABLE shipment (shipment_id INTEGER PRIMARY KEY, shipment_code TEXT, response_deadline TEXT, cancelled_at TEXT, status TEXT)');
$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER PRIMARY KEY AUTOINCREMENT, shipment_id INTEGER, participant_id INTEGER,
    evaluation_status TEXT, created_by_admin TEXT, created_on_admin TEXT)');

$failures = 0;
$check = function (string $label, $actual, $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
};
$past = date('Y-m-d H:i:s', strtotime('-2 days'));
$future = date('Y-m-d H:i:s', strtotime('+2 days'));
$db->insert('shipment', ['shipment_id' => 1, 'shipment_code' => 'OPEN', 'response_deadline' => $future, 'status' => 'shipped']);
$db->insert('shipment', ['shipment_id' => 2, 'shipment_code' => 'LATE', 'response_deadline' => $past, 'status' => 'shipped']);
$db->insert('shipment', ['shipment_id' => 3, 'shipment_code' => 'GONE', 'response_deadline' => $future, 'cancelled_at' => $past, 'status' => 'shipped']);
$rows = fn(int $sid) => (int) $db->fetchOne('SELECT COUNT(*) FROM shipment_participant_map WHERE shipment_id = ?', [$sid]);
$map = new Application_Model_DbTable_ShipmentParticipantMap();

$check('open before the due date', Application_Model_DbTable_ShipmentParticipantMap::enrollmentClosedMessage($db, 1), null);
$check('closed after the due date', Application_Model_DbTable_ShipmentParticipantMap::enrollmentClosedMessage($db, 2) !== null, true);
$check('closed once cancelled', Application_Model_DbTable_ShipmentParticipantMap::enrollmentClosedMessage($db, 3) !== null, true);

// Manage Enrollment
$check('Manage Enrollment refuses after the due date', is_string($map->enrollShipmentParticipant(2, base64_encode('7'))), true);
$check('no row added after the due date', $rows(2), 0);
$map->enrollShipmentParticipant(1, base64_encode('7'));
$check('Manage Enrollment adds before the due date', $rows(1), 1);

// Add Enrollments form
$check('Add Enrollments refuses after the due date', $map->addEnrollementDetails(['shipmentId' => base64_encode('2'), 'participants' => [base64_encode('8')]]), false);
$check('Add Enrollments refuses a cancelled shipment', $map->addEnrollementDetails(['shipmentId' => base64_encode('3'), 'participants' => [base64_encode('8')]]), false);
$check('no rows added by Add Enrollments', $rows(2) + $rows(3), 0);

// Enroll (ship-it)
$alert = new Zend_Session_Namespace('alertSpace');
$alert->message = null;
$check('Enroll refuses after the due date', $map->shipItNow(['shipmentId' => 2, 'selectedForEnrollment' => json_encode([9])]), false);
$check('Enroll says why', $alert->message, Application_Model_DbTable_ShipmentParticipantMap::enrollmentClosedMessage($db, 2));
$alert->message = null;
$map->addEnrollementDetails(['shipmentId' => base64_encode('2'), 'participants' => [base64_encode('8')]]);
$check('Add Enrollments says why', $alert->message, Application_Model_DbTable_ShipmentParticipantMap::enrollmentClosedMessage($db, 2));
$check('no row added by Enroll', $rows(2), 0);

// Extending the due date reopens enrollment.
$db->update('shipment', ['response_deadline' => $future], ['shipment_id = ?' => 2]);
$map->enrollShipmentParticipant(2, base64_encode('7'));
$check('an extended due date reopens enrollment', $rows(2), 1);

if ($failures > 0) {
    echo "$failures check(s) failed\n";
    exit(1);
}
echo "enrollment-deadline: all checks passed\n";
