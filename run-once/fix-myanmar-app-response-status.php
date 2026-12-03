<?php

// One-off repair of response_status for responses sent from the ePT app (Myanmar only).
//
// History: from December 2022 until PR #207, the API saved response_status = NULL for
// every app response, because the app did not send responseStatus. NULL means "no
// response", so dashboards and reports counted these labs as non-responders, and
// evaluation excluded them (final_result = 3, shipment_score = 0).
//
// What this script does:
//   1. Finds app responses with no status: mode_of_response = 'app', response_status
//      NULL or empty, and evaluation_status marked as responded (third character '1').
//   2. Sets response_status as PR #207 does for new saves: 'nottested' if the lab marked
//      the panel as not tested, otherwise 'responded'. Each changed row is logged first.
//   3. Lists the evaluated shipments that have app responses with status 'responded' and
//      final_result 3 (excluded). This includes rows that migration 7.7.6 fixed before
//      this script ran. Scores do not change until an admin evaluates each shipment again.
//      Cancelled shipments are not listed.
//
// It changes no scores, results or dates. Running it again finds no rows.
//
// Exits non-zero on failure so bin/run-once.php does not record it and retries next upgrade.

ini_set('memory_limit', '-1');
require_once __DIR__ . '/../cli-bootstrap.php';
require_once __DIR__ . '/../bin/lib/run-once-helpers.php';

const TARGET_INSTANCE = 'myanmar';

function say(string $msg): void
{
    echo "[myanmar-app-status] {$msg}\n";
}

try {
    $db = Zend_Db_Table_Abstract::getDefaultAdapter();

    // --- Gate: Myanmar only -----------------------------------------------------------
    // Myanmar is the only server with the 'myanmar' report layout, so the layout
    // identifies it if the instance name is not set.
    $instance = strtolower(trim((string) $db->fetchOne(
        "SELECT value FROM global_config WHERE name = 'instance'"
    )));
    $layout = strtolower(trim((string) $db->fetchOne(
        "SELECT value FROM global_config WHERE name = 'report-layout'"
    )));
    $isMyanmar = $instance === TARGET_INSTANCE || ($instance === '' && $layout === TARGET_INSTANCE);
    if (!$isMyanmar) {
        say("Not the Myanmar server (instance '{$instance}', report layout '{$layout}'). Nothing to do.");
        exit(0);
    }

    $where = "spm.mode_of_response = 'app'"
        . " AND IFNULL(spm.response_status, '') = ''"
        . " AND SUBSTRING(spm.evaluation_status, 3, 1) = '1'";

    // --- Step 1: find the rows ----------------------------------------------------------
    // Migration 7.7.6 fills response_status on rows that are still NULL, and it runs before
    // this script. On a server upgraded from before 7.7.6, step 1 finds no rows. On a
    // server already past 7.7.6, it finds the app responses saved since that upgrade.
    $rows = $db->fetchAll(
        "SELECT spm.map_id, spm.shipment_id, spm.participant_id, spm.is_pt_test_not_performed
           FROM shipment_participant_map spm
          WHERE {$where}"
    );

    // --- Step 2: set the status ---------------------------------------------------------
    if (empty($rows)) {
        say('No app responses without a status.');
    } else {
        Pt_Commons_LoggerUtility::logInfo('fix-myanmar-app-response-status: rows to update', ['rows' => $rows]);
        $db->beginTransaction();
        $updated = $db->query(
            "UPDATE shipment_participant_map spm
                SET spm.response_status = CASE WHEN spm.is_pt_test_not_performed = 'yes'
                                               THEN 'nottested' ELSE 'responded' END
              WHERE {$where}"
        )->rowCount();
        $db->commit();
        $notTested = count(array_filter($rows, fn (array $r): bool => $r['is_pt_test_not_performed'] === 'yes'));
        say("Updated {$updated} response(s): " . ($updated - $notTested) . " responded, {$notTested} nottested.");
    }

    // --- Step 3: list the shipments to evaluate again -----------------------------------
    // Evaluation excluded app responses that had no status (final_result 3). This step
    // finds them by that result, so it also lists rows that migration 7.7.6 fixed. An
    // admin may also have excluded a response on purpose, so the list is for checking.
    // Cancelled shipments are not evaluated again, so they are left out.
    $toEvaluate = $db->fetchAll(
        "SELECT s.shipment_code, s.status, COUNT(*) AS responses
           FROM shipment_participant_map spm
           JOIN shipment s ON s.shipment_id = spm.shipment_id
          WHERE spm.mode_of_response = 'app'
            AND spm.response_status = 'responded'
            AND spm.final_result = 3
            AND s.status <> 'shipped'
            AND s.cancelled_at IS NULL
          GROUP BY s.shipment_id, s.shipment_code, s.status
          ORDER BY s.shipment_code"
    );
    if (empty($toEvaluate)) {
        say('No evaluated shipment has an excluded app response.');
    } else {
        say('These shipments have app responses that evaluation excluded. Check each one and evaluate it again:');
        foreach ($toEvaluate as $row) {
            say("  {$row['shipment_code']} ({$row['status']}): {$row['responses']} response(s)");
        }
        Pt_Commons_LoggerUtility::logInfo('fix-myanmar-app-response-status: shipments to evaluate again', ['shipments' => $toEvaluate]);
    }
    exit(0);
} catch (Throwable $e) {
    run_once_fail('myanmar-app-status', 'fix-myanmar-app-response-status', $e, isset($db) && $db instanceof Zend_Db_Adapter_Abstract ? $db : null);
}
