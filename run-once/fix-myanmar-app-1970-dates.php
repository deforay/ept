<?php

// One-off repair of dates that the ePT app API saved as 1970-01-01 (Myanmar only).
//
// History: until PR #208, the API saved each date as date('Y-m-d', strtotime($value)).
// For an empty date, strtotime() fails and the result is 1970-01-01. The DTS kit expiry
// dates in response_result_dts had the same fault until the commit that adds this script.
// 1970-01-01 is never a real date in a PT response, so every such value is an empty date.
// 1969-12-31 is included too: a server west of UTC turns the same failure into that date.
//
// What this script does:
//   1. In shipment_participant_map, sets shipment_receipt_date, shipment_test_date and
//      qc_date to NULL where they hold 1970-01-01.
//   2. In shipment_participant_map.attributes, sets these keys to '' where they hold
//      1970-01-01, as the API now saves an empty date: sample_rehydration_date,
//      assay_expiration_date, extraction_assay_expiry_date, detection_assay_expiry_date
//      and recency_assay_expiry_date.
//   3. In response_result_dts, sets exp_date_1-3 and repeat_exp_date_1-3 to NULL where they
//      hold 1970-01-01.
//   4. Where shipment_test_report_date is on 1970-01-01, sets it to synced_on, the time
//      the server received the response, converted to the application's timezone. Rows
//      with no synced_on keep the date and are listed, because an empty report date
//      means "no response" in reports.
//
// Every changed row is logged first. Scores, results and statuses do not change. Running
// it again finds no rows.
//
// Exits non-zero on failure so bin/run-once.php does not record it and retries next upgrade.

ini_set('memory_limit', '-1');
require_once __DIR__ . '/../cli-bootstrap.php';
require_once __DIR__ . '/../bin/lib/run-once-helpers.php';

const TAG = 'myanmar-1970-dates';
const EPOCH_DATES = "('1970-01-01', '1969-12-31')";

const MAP_DATE_COLUMNS = ['shipment_receipt_date', 'shipment_test_date', 'qc_date'];
const ATTRIBUTE_DATE_KEYS = [
    'sample_rehydration_date',
    'assay_expiration_date',
    'extraction_assay_expiry_date',
    'detection_assay_expiry_date',
    'recency_assay_expiry_date',
];
const DTS_DATE_COLUMNS = ['exp_date_1', 'exp_date_2', 'exp_date_3', 'repeat_exp_date_1', 'repeat_exp_date_2', 'repeat_exp_date_3'];

function say(string $msg): void
{
    echo '[' . TAG . "] {$msg}\n";
}

/**
 * Logs the rows that match $where, then sets $set on them. Returns the number changed.
 *
 * @param string[] $keyColumns the table's primary key columns, for the log
 */
function fixRows(Zend_Db_Adapter_Abstract $db, string $table, array $keyColumns, string $column, string $where, string $set): int
{
    $select = implode(', ', array_map(fn (string $c): string => "`{$c}`", [...$keyColumns, $column]));
    $rows = $db->fetchAll("SELECT {$select} FROM `{$table}` WHERE {$where}");
    if (empty($rows)) {
        return 0;
    }
    Pt_Commons_LoggerUtility::logInfo(TAG . ": {$table}.{$column} before the fix", ['rows' => $rows]);
    $count = $db->query("UPDATE `{$table}` SET {$set} WHERE {$where}")->rowCount();
    say("{$table}.{$column}: fixed {$count} row(s).");
    return $count;
}

$db = null;
try {
    $db = Zend_Db_Table_Abstract::getDefaultAdapter();

    if (!Application_Service_Common::isInstance('myanmar')) {
        say('Not the Myanmar server. Nothing to do.');
        exit(0);
    }

    $db->beginTransaction();
    $fixed = 0;

    // --- Step 1: date columns of shipment_participant_map ------------------------------
    foreach (MAP_DATE_COLUMNS as $column) {
        $fixed += fixRows($db, 'shipment_participant_map', ['map_id'], $column,
            "`{$column}` IN " . EPOCH_DATES, "`{$column}` = NULL");
    }

    // --- Step 2: date keys in shipment_participant_map.attributes ----------------------
    foreach (ATTRIBUTE_DATE_KEYS as $key) {
        $path = "'$.{$key}'";
        $fixed += fixRows($db, 'shipment_participant_map', ['map_id'], 'attributes',
            "JSON_VALID(`attributes`) AND LEFT(JSON_UNQUOTE(JSON_EXTRACT(`attributes`, {$path})), 10) IN " . EPOCH_DATES,
            "`attributes` = JSON_SET(`attributes`, {$path}, '')");
    }

    // --- Step 3: kit expiry dates in response_result_dts -------------------------------
    foreach (DTS_DATE_COLUMNS as $column) {
        $fixed += fixRows($db, 'response_result_dts', ['shipment_map_id', 'sample_id'], $column,
            "`{$column}` IN " . EPOCH_DATES, "`{$column}` = NULL");
    }

    // --- Step 4: report dates ----------------------------------------------------------
    // synced_on comes from MySQL NOW(), in the database session's timezone. PHP writes
    // shipment_test_report_date, and evaluation reads it, in the application's timezone.
    // The two can differ, so the copy adds the difference between them, rounded to 15
    // minutes. Myanmar has no daylight saving time, so one offset fits every past row.
    $dbNow = strtotime((string) $db->fetchOne('SELECT NOW()'));
    $offset = (int) (round((time() - $dbNow) / 900) * 900);
    if ($offset !== 0) {
        say("The database clock differs from the application timezone by {$offset} seconds. Report dates copied from synced_on are adjusted by it.");
    }
    $reportWhere = 'DATE(`shipment_test_report_date`) IN ' . EPOCH_DATES;
    $fixed += fixRows($db, 'shipment_participant_map', ['map_id'], 'shipment_test_report_date',
        "{$reportWhere} AND `synced_on` IS NOT NULL AND DATE(`synced_on`) NOT IN " . EPOCH_DATES,
        "`shipment_test_report_date` = `synced_on` + INTERVAL {$offset} SECOND");

    $db->commit();

    $left = $db->fetchCol("SELECT map_id FROM shipment_participant_map WHERE {$reportWhere}");
    if (!empty($left)) {
        say('These responses still have a 1970 report date, because the server has no receive time for them. Check them by hand: map_id ' . implode(', ', $left) . '.');
    }

    say($fixed === 0 ? 'No 1970 dates left to fix.' : "Done. Fixed {$fixed} value(s).");
    exit(0);
} catch (Throwable $e) {
    run_once_fail(TAG, 'fix-myanmar-app-1970-dates', $e, $db);
}
