<?php

// process-shipment-deadlines.php
//
// Auto-flip shipment.response_switch from 'on' to 'off' once the response
// deadline (response_deadline, a DATETIME) has passed — but ONLY for shipments
// that opted in via auto_close_at_deadline='yes'. Shipments that didn't opt in
// keep the historical "allow response after due date" behaviour (late responses
// accepted, just flagged). The deadline's time component is the exact close time;
// a date-only value (or 23:59:59) means end of day. The instant is interpreted in
// the cutoff timezone via Pt_Commons_DateUtility::shipmentCutoff() — the same
// logic the evaluation late-check uses — so cron and reports agree. Finalized
// shipments are left untouched. Idempotent — re-runs flip nothing already off.
//
// After closing a shipment, an evaluation is queued for it by default so results
// are ready for human review (reports + finalization stay manual). Pass --skip-eval
// to only flip the switch and not auto-evaluate.

require_once __DIR__ . '/../cli-bootstrap.php';

$options = getopt('', ['skip-eval']);
$skipEval = isset($options['skip-eval']);

$conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
$db = Zend_Db::factory($conf->resources->db);
Zend_Db_Table::setDefaultAdapter($db);

try {
    // Candidates: currently open, not finalized, with a real deadline date.
    // The TZ-aware "has it actually passed?" test is done in PHP below so we
    // reuse the exact cutoff logic the rest of the app uses.
    $candidates = $db->fetchAll(
        "SELECT shipment_id, shipment_code, response_deadline
           FROM shipment
          WHERE response_switch = 'on'
            AND auto_close_at_deadline = 'yes'
            AND (status IS NULL OR status != 'finalized')
            AND response_deadline IS NOT NULL
            AND response_deadline != '0000-00-00'"
    );

    if (empty($candidates)) {
        return;
    }

    $expiredIds = [];
    $expiredRows = [];

    foreach ($candidates as $row) {
        if (Pt_Commons_DateUtility::deadlinePassed($row['response_deadline'])) {
            $expiredIds[] = (int) $row['shipment_id'];
            $expiredRows[(int) $row['shipment_id']] = $row;
        }
    }

    if (empty($expiredIds)) {
        return;
    }

    $closed = $db->update(
        'shipment',
        ['response_switch' => 'off'],
        'shipment_id IN (' . implode(',', $expiredIds) . ')'
    );

    if ($closed > 0) {
        Pt_Commons_LoggerUtility::logInfo("process-shipment-deadlines: turned off response_switch for {$closed} expired shipment(s): " . implode(',', $expiredIds));

        // Auto-evaluate each just-closed shipment (default; --skip-eval opts out) so results
        // are ready for human review. Reports and finalization stay manual. Re-evaluation is
        // intentional — it captures responses that landed before the deadline. System context:
        // no admin session, so requested_by is null. execute-job-queue.php drains the eval job.
        $evalService = new Application_Service_Evaluation();
        foreach ($expiredIds as $sid) {
            $queued = false;
            if (!$skipEval) {
                try {
                    // A shipment with a job queued or running is left alone. The
                    // admin's job wins over the automatic evaluation.
                    $result = $evalService->scheduleEvaluation($sid, null);
                    $queued = !is_array($result);
                    if (!$queued) {
                        Pt_Commons_LoggerUtility::logWarning('auto-eval skipped for shipment ' . $sid . ': ' . $result['message']);
                    }
                } catch (Exception $evalErr) {
                    Pt_Commons_LoggerUtility::logError('auto-eval enqueue failed for shipment ' . $sid . ': ' . $evalErr->getMessage());
                }
            }
            // The audit log shows why the System evaluation that follows ran.
            $code = (string) ($expiredRows[$sid]['shipment_code'] ?? $sid);
            Application_Model_DbTable_AuditLog::record('Closed responses at the deadline - ' . $code, 'shipment', [
                'entity' => ['type' => 'shipment', 'id' => $sid, 'label' => $code],
                'facts' => [
                    'Result Due Date & Time' => (string) ($expiredRows[$sid]['response_deadline'] ?? ''),
                    'Evaluation queued' => $queued ? 'yes' : 'no',
                ],
            ]);
        }
    }
} catch (Throwable $e) {
    Pt_Commons_LoggerUtility::logError($e->getMessage(), [
        'line' => $e->getLine(),
        'file' => $e->getFile(),
        'trace' => $e->getTraceAsString(),
    ]);
}
