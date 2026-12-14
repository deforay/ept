<?php

ini_set('memory_limit', '-1');
ini_set('max_execution_time', 0);
require_once __DIR__ . '/../cli-bootstrap.php';

$isCli = php_sapi_name() === 'cli';
$console = Pt_Commons_MiscUtility::console();

$cliOptions = getopt("s:c:", ['force']);
$shipmentsToEvaluate = $cliOptions['s'] ?? null;
$force = isset($cliOptions['force']);
// -c '12,13': map ids whose manual override is cleared before scoring, chosen by
// the admin in the Re-Evaluate dialog. Every other override is kept.
$clearOverrides = array_values(array_filter(
	array_map('intval', explode(',', (string) ($cliOptions['c'] ?? ''))),
	static fn (int $id): bool => $id > 0
));


if (empty($shipmentsToEvaluate)) {
	$console->getErrorOutput()->writeln("<error> ERROR </error> Please specify the shipment ids with the -s flag");
	exit(1);
}

// -s can be given more than once.
$shipmentsToEvaluate = array_map('intval', (array) $shipmentsToEvaluate);


$evalService = new Application_Service_Evaluation();
$adminService = new Application_Service_SystemAdmin();
$commonService = new Application_Service_Common();
$enabledAdminEmailReminder = $commonService->getConfig('enable_admin_email_notification');
try {

	// The bootstrap's adapter, so MIGRATE_DB_NAME can point this script at another database.
	$db = Zend_Db_Table_Abstract::getDefaultAdapter();

	$jobCompletionAlertStatus = $commonService->getConfig('job_completion_alert_status');
	$jobCompletionAlertMails = $commonService->getConfig('job_completion_alert_mails');
	$totalShipments = count($shipmentsToEvaluate);
	$console->writeln("<info>Shipment Evaluation</info> Processing <comment>{$totalShipments}</comment> shipment(s)");

	// Run from a terminal, refuse a shipment that has an evaluation or report job
	// queued or running: evaluating under a report run changes the scores it is
	// printing. The job queue sets EPT_JOB_ID, and its own job is the running one.
	if (!$force && (int) getenv(Application_Model_DbTable_AuditLog::ENV_JOB_ID) === 0) {
		foreach ($shipmentsToEvaluate as $shipmentId) {
			$activeJob = Application_Service_Evaluation::activeShipmentJob($shipmentId);
			if ($activeJob !== null) {
				$what = $activeJob['kind'] === 'evaluation' ? 'An evaluation' : 'A report job (' . $activeJob['reportType'] . ')';
				$console->getErrorOutput()->writeln("<error> BUSY </error> {$what} is {$activeJob['state']} for shipment {$shipmentId}. Wait for it to finish, cancel it, or run again with --force.");
				exit(1);
			}
		}
	}

	foreach ($shipmentsToEvaluate as $index => $shipmentId) {
		$console->writeln("");
		$console->writeln("<info>Evaluating shipment:</info> ID <comment>{$shipmentId}</comment> (" . ($index + 1) . "/{$totalShipments})");

		// Update shipment status to processing
		$db->update('shipment', [
			'status' => 'processing',
			'updated_on_admin' => new Zend_Db_Expr('now()')
		], $db->quoteInto('shipment_id = ?', $shipmentId));

		// The admin's choice about manual overrides, applied before any scheme scores.
		$overrides = Application_Service_Evaluation::applyOverrideChoice($shipmentId, $clearOverrides);
		if ($overrides['kept'] > 0 || $overrides['cleared'] > 0) {
			$console->writeln("  Manual overrides: <comment>{$overrides['kept']}</comment> kept, <comment>{$overrides['cleared']}</comment> cleared");
		}
		Application_Model_DbTable_ScheduledJobs::saveOutcome((int) getenv(Application_Model_DbTable_AuditLog::ENV_JOB_ID), [
			'overridesKept' => $overrides['kept'],
			'overridesCleared' => $overrides['cleared'],
		]);

		// Do evaluation
		$timeStart = microtime(true);
		$shipmentResult = $evalService->getShipmentToEvaluate($shipmentId, true);
		$timeEnd = microtime(true);

		// Delete existing reports if they exist
		$reportsPath = DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports';
		$shipmentCode = $shipmentResult[0]['shipment_code'];
		$console->writeln("  Shipment code: <comment>{$shipmentCode}</comment>");

		$shipmentCodePath = $reportsPath . DIRECTORY_SEPARATOR . $shipmentCode;
		if (file_exists($shipmentCodePath)) {
			Pt_Commons_General::rmdirRecursive($shipmentCodePath);
			mkdir($shipmentCodePath, 0777, true);
		}
		if (file_exists($reportsPath . DIRECTORY_SEPARATOR . $shipmentCode . ".zip")) {
			unlink($reportsPath . DIRECTORY_SEPARATOR . $shipmentCode . ".zip");
		}
		// No lab has a report now.
		Pt_Reports_OutputFolder::syncReportFlags($db, (int) $shipmentId);

		// Cleanup and notify
		$executionTime = ($timeEnd - $timeStart) / 60;
		$console->writeln("  <fg=green>✓</> Completed in <comment>" . round($executionTime, 2) . "</comment> mins");

		// Set evaluated_at milestone timestamp and update status
		// we also nullify reports_generated_at and finalized_at fields
		// so that any report generation or finalization jobs can be re-run if needed
		$db->update('shipment', [
			'status' => 'evaluated',
			'evaluated_at' => new Zend_Db_Expr('NOW()'),
			'reports_generated_at' => null,
			'finalized_at' => null,
		], $db->quoteInto('shipment_id = ?', $shipmentId));

		$link = "/admin/evaluate/shipment/sid/" . base64_encode($shipmentResult[0]['shipment_id']);
		$db->insert('notify', [
			'title' => 'Shipment Evaluated',
			'description' => 'Shipment ' . $shipmentResult[0]['shipment_code'] . ' has been evaluated in ' . round($executionTime, 2) . ' mins'
				. ($overrides['kept'] > 0 || $overrides['cleared'] > 0 ? ". {$overrides['kept']} overrides kept, {$overrides['cleared']} cleared" : ''),
			'link' => $link
		]);
		if (
			isset($jobCompletionAlertStatus)
			&& $jobCompletionAlertStatus == "yes"
			&& isset($jobCompletionAlertMails)
			&& !empty($jobCompletionAlertMails)
		) {
			$emailSubject = "ePT | Shipment Evaluated";
			$emailContent = Application_Service_EmailLayout::notice(null, [
				'Shipment <b>' . Application_Service_EmailLayout::e($shipmentResult[0]['shipment_code']) . '</b> has been evaluated.',
			], $link, 'Open evaluation');
			$commonService->insertTempMail($jobCompletionAlertMails, null, null, $emailSubject, $emailContent);
		}
		if ($enabledAdminEmailReminder == 'yes') {
			$queueResults = $db->fetchRow($db->select()
				->from('queue_report_generation')
				->where("shipment_id = ?", $shipmentId));
			// A shipment re-evaluated from the queue/nudge has no queue_report_generation
			// row, so fetchRow returns false here — guard before reading initated_by.
			$adminDetails = (!empty($queueResults) && !empty($queueResults['initated_by']))
				? $adminService->getSystemAdminDetails($queueResults['initated_by'])
				: null;
			if (isset($adminDetails) && !empty($adminDetails) && $adminDetails['primary_email'] != "") {
				$subject = 'Shipment ' . $shipmentResult[0]['shipment_code'] . ' has been evaluated';
				$message = Application_Service_EmailLayout::notice($adminDetails['first_name'], [
					'Shipment <b>' . Application_Service_EmailLayout::e($shipmentResult[0]['shipment_code']) . '</b> has been evaluated.',
				], '/admin/evaluate/shipment/sid/' . base64_encode($shipmentId), 'Open evaluation');

				$commonService->insertTempMail($adminDetails['primary_email'], null, null, $subject, $message, 'ePT System', 'ePT System Admin');
			}
		}
	}
} catch (Throwable $e) {
	$console->getErrorOutput()->writeln("<error> ERROR </error> {$e->getFile()}:{$e->getLine()} : {$e->getMessage()}");
	$console->writeln("<fg=gray>{$e->getTraceAsString()}</>");
	Pt_Commons_LoggerUtility::logError('evaluate-shipments failed: ' . $e->getMessage(), [
		'file'  => $e->getFile(),
		'line'  => $e->getLine(),
		'shipments' => $shipmentsToEvaluate,
		'trace' => $e->getTraceAsString(),
	]);
	// Exit non-zero so execute-job-queue.php marks the scheduled job 'failed' instead of
	// silently 'completed'. The shipment is left in 'processing' and reset-stale-jobs.php
	// reverts it to 'shipped' so the admin can retry.
	exit(1);
}
