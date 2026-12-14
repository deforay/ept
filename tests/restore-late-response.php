<?php

declare(strict_types=1);

// Checks when evaluation puts a 'late' response back to 'responded'. A response
// that is on time now goes back. A 'late' row with no report date and no test
// date stays late, because older evaluations marked labs that never responded
// as late.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/restore-late-response.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, response_status TEXT, is_response_late TEXT, is_excluded TEXT)');

/** Runs the restore on one 'late' row and returns the status saved and the status in $shipment. */
function restore(?string $reportDate, string $deadline, ?string $testDate = null): array
{
    global $db;
    $db->delete('shipment_participant_map');
    $db->insert('shipment_participant_map', ['map_id' => 1, 'response_status' => 'late', 'is_response_late' => 'yes', 'is_excluded' => 'yes']);
    $shipment = ['map_id' => 1, 'response_status' => 'late', 'shipment_test_report_date' => $reportDate, 'shipment_test_date' => $testDate, 'response_deadline' => $deadline];
    Application_Service_Evaluation::restoreOnTimeResponse($db, $shipment);
    return [$db->fetchOne('SELECT response_status FROM shipment_participant_map WHERE map_id = 1'), $shipment['response_status']];
}

check(restore('2026-01-10 09:00:00', '2026-01-20') === ['responded', 'responded'], 'an on-time response goes back to responded');
check(restore('2026-01-25 09:00:00', '2026-01-20') === ['late', 'late'], 'a response after the deadline stays late');
check(restore(null, '2026-01-20') === ['late', 'late'], 'a late row with no dates stays late');
check(restore('0000-00-00 00:00:00', '2026-01-20', '0000-00-00') === ['late', 'late'], 'a late row with zero dates stays late');
check(restore(null, '2026-01-20', '2026-01-08') === ['responded', 'responded'], 'a late row with only a test date goes back to responded');

finish('restore-late-response');
