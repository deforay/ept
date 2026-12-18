<?php

// scheduled-jobs/generate-shipment-reports.php
//
// Generates PDF reports for shipments (participant + summary reports).
//
// =============================================================================
// HOW THIS SCRIPT WORKS
// =============================================================================
//
// When you run this script, it processes shipments and generates PDF reports.
// For each shipment, it:
//   1. setupShipment()      - acquires lock, prepares directories
//   2. participantReports() - generates individual participant PDFs
//   3. summaryReport()      - generates the summary PDF
//   4. completeShipmentReports()   - creates ZIP, sends notifications
//
// PARALLEL PROCESSING (--procs flag):
//   A shipment can have thousands of participants, each needing a PDF.
//   To speed this up, participant report generation can run in parallel
//   across multiple CPU cores. Summary reports are always single-threaded
//   (there's only one per shipment).
//
//   Example with --procs=4 and 2000 participants:
//   - Main process runs setupShipment()
//   - Main process splits participants into 4 chunks (500 each)
//   - Main process spawns 4 subprocesses, one per chunk
//   - Subprocesses generate participant PDFs in parallel
//   - Main process waits for all subprocesses to finish
//   - Main process runs summaryReport() and completeShipmentReports()
//
//   The --worker flag is internal - it tells a subprocess which chunk to process.
//   You don't need to use --worker directly; the script handles it automatically.
//
// =============================================================================
// USAGE
// =============================================================================
//
//   php generate-shipment-reports.php [options]
//
// Options:
//   -s                Only generate summary report (skip participant reports)
//   -p                Only generate participant reports (skip summary report)
//   --shipment=ID     Process specific shipment ID instead of queue
//   --procs=N         Number of parallel worker processes (default: CPU count)
//   --force           Proceed even if shipment appears locked
//   --lockTtl=N       Minutes before a stale lock can be overridden
//   --debug           Enable verbose debug output (forces --procs=1)
//   --worker          Internal: run as subprocess for parallel processing
//   --offset=N        Internal: worker start offset
//   --limit=N         Internal: worker batch size
//   --reportType=X    Internal: report type for worker
//
// Examples:
//   php generate-shipment-reports.php
//   php generate-shipment-reports.php --shipment=101
//   php generate-shipment-reports.php --shipment=101 -p
//   php generate-shipment-reports.php --shipment=101 -s
//   php generate-shipment-reports.php --procs=4
//   php generate-shipment-reports.php --shipment=101 --force
//   php generate-shipment-reports.php --shipment=101 --debug

require_once __DIR__ . '/../cli-bootstrap.php';

use Symfony\Component\Process\Process;

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
ini_set('memory_limit', -1);
ini_set('max_execution_time', -1);

// Global reference for signal handler cleanup
$GLOBALS['_reportGenerator'] = null;

// Register signal handlers for graceful shutdown
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $signalHandler = function (int $signal) {
        $isCli = php_sapi_name() === 'cli';
        $signalName = match ($signal) {
            SIGTERM => 'SIGTERM',
            SIGINT => 'SIGINT',
            SIGHUP => 'SIGHUP',
            default => "Signal $signal"
        };
        ReportGenerator::warn("Received $signalName, cleaning up...", $isCli);

        Pt_Reports_ChartService::shutdown();

        // Release lock via destructor
        if (isset($GLOBALS['_reportGenerator'])) {
            $GLOBALS['_reportGenerator'] = null;
        }

        exit(128 + $signal);
    };
    pcntl_signal(SIGTERM, $signalHandler);
    pcntl_signal(SIGINT, $signalHandler);
    pcntl_signal(SIGHUP, $signalHandler);
}

// =============================================================================
// CONFIGURATION CLASS
// =============================================================================

/**
 * Holds all configuration values needed for report generation.
 * Consolidates loading from config files and database.
 */
class ReportConfig
{
    // Report layout settings
    public string $header;
    public ?string $instituteAddressPosition;
    public ?string $reportComment;
    public ?string $logo;
    public ?string $logoRight;
    public ?string $layout;
    public ?string $templateTopMargin;
    public ?string $reportFormat;

    // Instance settings
    public ?string $instance;
    public bool $isZimbabweInstance = false;
    public ?string $passPercentage;
    public ?string $trainingInstance;
    public ?string $watermark;
    public ?string $generateReportsForExcluded;

    // Custom fields
    public ?string $customField1;
    public ?string $customField2;
    public ?string $haveCustom;

    // Feature flags
    public ?string $enabledAdminEmailReminder;
    public ?string $evaluateOnFinalized;
    public ?string $feedbackOption;
    public ?string $jobCompletionAlertStatus;
    public ?string $jobCompletionAlertMails;

    // Paths
    public string $downloadDirectory;
    public string $reportsPath;

    // Services (injected for convenience)
    public Application_Service_Reports $reportService;
    public Application_Service_Common $commonService;
    public Application_Service_Schemes $schemeService;
    public Application_Service_Shipments $shipmentService;
    public Application_Service_Evaluation $evalService;
    public Application_Service_SystemAdmin $adminService;
    public Pt_Commons_General $generalModel;
    public Zend_Config_Ini $appConfig;

    // Scheme-specific data
    public ?array $recencyAssay;

    public static function load(): self
    {
        $reportsConfig = new self();

        // Initialize services
        $reportsConfig->reportService = new Application_Service_Reports();
        $reportsConfig->commonService = new Application_Service_Common();
        $reportsConfig->schemeService = new Application_Service_Schemes();
        $reportsConfig->shipmentService = new Application_Service_Shipments();
        $reportsConfig->evalService = new Application_Service_Evaluation();
        $reportsConfig->adminService = new Application_Service_SystemAdmin();
        $reportsConfig->generalModel = new Pt_Commons_General();

        // Load config files
        $reportsConfig->appConfig = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);

        // Report layout settings
        $reportsConfig->header = $reportsConfig->reportService->getReportConfigValue('report-header');
        $reportsConfig->instituteAddressPosition = $reportsConfig->reportService->getReportConfigValue('institute-address-postition');
        $reportsConfig->reportComment = $reportsConfig->reportService->getReportConfigValue('report-comment');
        $reportsConfig->logo = $reportsConfig->reportService->getReportConfigValue('logo');
        $reportsConfig->logoRight = $reportsConfig->reportService->getReportConfigValue('logo-right');
        $reportsConfig->layout = $reportsConfig->reportService->getReportConfigValue('report-layout');
        $reportsConfig->templateTopMargin = $reportsConfig->reportService->getReportConfigValue('template-top-margin');
        $reportsConfig->reportFormat = $reportsConfig->reportService->getReportConfigValue('report-format');

        // Instance settings
        $reportsConfig->instance = $reportsConfig->commonService->getConfig('instance');
        $reportsConfig->isZimbabweInstance = Application_Service_Common::isInstance('zimbabwe');
        $reportsConfig->passPercentage = $reportsConfig->commonService->getConfig('pass_percentage');
        // Absent key = OFF. Controls whether excluded submissions get individual reports.
        // Set on /admin/report-config (context='report').
        $reportsConfig->generateReportsForExcluded = Application_Service_Common::getSetting('generate_reports_for_excluded', 'report');
        $reportsConfig->trainingInstance = $reportsConfig->commonService->getConfig('training_instance');
        $reportsConfig->watermark = null;
        if (isset($reportsConfig->trainingInstance) && $reportsConfig->trainingInstance === 'yes') {
            $reportsConfig->watermark = $reportsConfig->commonService->getConfig('training_instance_text');
        }

        // Custom fields
        $reportsConfig->customField1 = $reportsConfig->commonService->getConfig('custom_field_1');
        $reportsConfig->customField2 = $reportsConfig->commonService->getConfig('custom_field_2');
        $reportsConfig->haveCustom = $reportsConfig->commonService->getConfig('custom_field_needed');

        // Feature flags
        $reportsConfig->enabledAdminEmailReminder = $reportsConfig->commonService->getConfig('enable_admin_email_notification');
        $reportsConfig->evaluateOnFinalized = $reportsConfig->commonService->getConfig('evaluate_before_generating_reports');
        $reportsConfig->feedbackOption = $reportsConfig->commonService->getConfig('participant_feedback');
        $reportsConfig->jobCompletionAlertStatus = $reportsConfig->commonService->getConfig('job_completion_alert_status');
        $reportsConfig->jobCompletionAlertMails = $reportsConfig->commonService->getConfig('job_completion_alert_mails');

        // Paths
        $reportsConfig->downloadDirectory = realpath(DOWNLOADS_FOLDER);
        $reportsConfig->reportsPath = $reportsConfig->downloadDirectory . DIRECTORY_SEPARATOR . 'reports';

        // Scheme-specific data
        $reportsConfig->recencyAssay = $reportsConfig->schemeService->getRecencyAssay();

        return $reportsConfig;
    }
}

// =============================================================================
// COMMAND LINE OPTIONS
// =============================================================================

/**
 * Parsed command-line options.
 */
class ReportJobOptions
{
    public bool $isCli;
    public bool $isSubProcess;
    public bool $skipParticipantReports;
    public bool $skipSummaryReport;
    public bool $force;
    public bool $debug;
    public int $procs;
    public int $lockTtlMinutes;

    // Worker-specific options
    public ?string $shipmentId;
    public int $workerOffset;
    public int $workerLimit;
    public ?string $reportType;
    // The run folder a worker writes into (Pt_Reports_OutputFolder::runPath()).
    public ?string $runPath;

    public static function parseCliOptions(): self
    {
        $opts = new self();
        $options = getopt('sp', ['worker', 'shipment:', 'offset:', 'limit:', 'procs:', 'reportType:', 'runPath:', 'force', 'lockTtl:', 'debug']);

        $opts->isCli = php_sapi_name() === 'cli';
        $opts->isSubProcess = isset($options['worker']);
        $opts->force = isset($options['force']);
        $opts->debug = isset($options['debug']);

        // Report type flags: -s = summary only, -p = participant only
        if (isset($options['s'])) {
            $opts->skipParticipantReports = true;
            $opts->skipSummaryReport = false;
        } elseif (isset($options['p'])) {
            $opts->skipSummaryReport = true;
            $opts->skipParticipantReports = false;
        } else {
            $opts->skipSummaryReport = false;
            $opts->skipParticipantReports = false;
        }

        // Worker options
        $opts->shipmentId = $options['shipment'] ?? null;
        $opts->workerOffset = isset($options['offset']) ? (int) $options['offset'] : 0;
        $opts->workerLimit = isset($options['limit']) ? (int) $options['limit'] : 0;
        $opts->reportType = $options['reportType'] ?? null;
        $opts->runPath = $options['runPath'] ?? null;
        $opts->lockTtlMinutes = isset($options['lockTtl']) ? max(0, (int) $options['lockTtl']) : 0;

        // Process count
        $opts->procs = isset($options['procs']) ? (int) $options['procs'] : Pt_Commons_MiscUtility::getCpuCount();
        if ($opts->procs < 1) {
            $opts->procs = 1;
        }

        // Debug mode forces sequential processing
        if (!$opts->isSubProcess && $opts->debug) {
            $opts->procs = 1;
            ReportGenerator::log('Debug mode enabled: forcing --procs=1 for verbose output.', $opts->isCli);
        }

        // Check if proc_open is available for parallel processing
        if (!$opts->isSubProcess && $opts->procs > 1) {
            $disabled = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));
            $procOpenAvailable = function_exists('proc_open') && !in_array('proc_open', $disabled, true);
            if (!$procOpenAvailable) {
                ReportGenerator::warn('Parallel processing disabled: PHP function `proc_open` is not available. Falling back to 1 process.', $opts->isCli);
                $opts->procs = 1;
            }
        }

        return $opts;
    }

    public function isManualShipmentMode(): bool
    {
        return !$this->isSubProcess && !empty($this->shipmentId);
    }
}

// =============================================================================
// REPORT GENERATOR CLASS
// =============================================================================

/**
 * Main report generation orchestrator.
 *
 * Usage:
 *   foreach ($generator->getShipmentsToProcess() as $shipment) {
 *       $generator->setupShipment($shipment);
 *       $generator->participantReports();
 *       $generator->summaryReport();
 *       $generator->completeShipmentReports();
 *   }
 */
/**
 * Thrown when an admin cancels or re-queues the run this process is working
 * on. The run stops without writing any status: the cancel already set it.
 */
final class RunCancelledException extends RuntimeException
{
}

class ReportGenerator
{
    private Zend_Db_Adapter_Abstract $db;
    private ReportConfig $config;
    private ReportJobOptions $opts;

    // Current shipment state (set by setupShipment, used by other methods)
    private ?array $currentShipment = null;
    private ?array $currentParticipantCounts = null;
    private ?array $currentGeneTypes = null;
    private $currentShipmentLock = null;
    // The folder the current run writes into. The live reports change only
    // when the run completes (Pt_Reports_OutputFolder::publish()).
    private ?string $runPath = null;
    private ?array $evaluatedShipments = [];
    // Standing approver from report-config. Constant for the whole run, so it is
    // read once rather than per shipment.
    private ?string $standingApprover = null;

    public function __construct(ReportConfig $config, ReportJobOptions $opts)
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->config = $config;
        $this->opts = $opts;
    }

    public function __destruct()
    {
        // A run that did not finish (a signal, a fatal error) leaves the live
        // reports alone. Its run folder goes while the lock is still held. A
        // run that stopped while publishing may have closed its queue row, so
        // its folder stays for reset-stale-jobs.php, which repairs the files,
        // the queue row and the shipment together.
        $this->removeRunFolder(leavePublishing: true);

        // Release lock if still held (e.g., if exception occurred)
        if (is_resource($this->currentShipmentLock)) {
            flock($this->currentShipmentLock, LOCK_UN);
            fclose($this->currentShipmentLock);
            $this->currentShipmentLock = null;
        }
    }

    // -------------------------------------------------------------------------
    // STATIC UTILITIES (logging, locking, template rendering)
    // -------------------------------------------------------------------------

    public static function log(string $msg, bool $isCli): void
    {
        if ($isCli) {
            Pt_Commons_MiscUtility::console()->writeln($msg);
        } else {
            Pt_Commons_LoggerUtility::logInfo($msg);
        }
    }

    public static function error(string $msg, bool $isCli): void
    {
        if ($isCli) {
            Pt_Commons_MiscUtility::console()->getErrorOutput()->writeln("<error> ERROR </error> {$msg}");
        } else {
            Pt_Commons_LoggerUtility::logError($msg);
        }
    }

    public static function warn(string $msg, bool $isCli): void
    {
        if ($isCli) {
            Pt_Commons_MiscUtility::console()->getErrorOutput()->writeln("<comment>WARNING:</comment> {$msg}");
        } else {
            Pt_Commons_LoggerUtility::logWarning($msg);
        }
    }

    public static function debugLog(string $msg, bool $isCli, bool $debug): void
    {
        if (!$debug) {
            return;
        }
        self::log("<fg=gray>{$msg}</>", $isCli);
    }

    public static function acquireShipmentLock(int $shipmentId)
    {
        $lockPath = self::lockPath($shipmentId);
        $handle = @fopen($lockPath, 'c');
        if (!is_resource($handle)) {
            if (is_file($lockPath)) {
                $handle = @fopen($lockPath, 'r');
            }
            if (!is_resource($handle)) {
                return null;
            }
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        $meta = stream_get_meta_data($handle);
        $mode = (string) ($meta['mode'] ?? '');
        $canWrite = str_contains($mode, '+') || str_contains($mode, 'w') || str_contains($mode, 'a') || str_contains($mode, 'x') || str_contains($mode, 'c');
        if ($canWrite) {
            @ftruncate($handle, 0);
            @fwrite($handle, (string) getmypid());
        }
        return $handle;
    }

    public static function getShipmentLockInfo(int $shipmentId): array
    {
        $lockPath = self::lockPath($shipmentId);
        $pid = null;
        $mtime = null;
        if (is_file($lockPath)) {
            $mtime = @filemtime($lockPath) ?: null;
            $contents = @file_get_contents($lockPath);
            if ($contents !== false) {
                $parsed = (int) trim($contents);
                if ($parsed > 0) {
                    $pid = $parsed;
                }
            }
        }
        return ['path' => $lockPath, 'pid' => $pid, 'mtime' => $mtime];
    }

    public static function isPidRunning(?int $pid): bool
    {
        if (!$pid || $pid < 2) {
            return false;
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        $procPath = "/proc/{$pid}";
        return @is_dir($procPath);
    }

    public static function includeWithContext(string $file, array $context): void
    {
        if (!is_file($file)) {
            throw new RuntimeException("Template not found: {$file}");
        }
        (static function () use ($file, $context): void {
            extract($context, EXTR_OVERWRITE);
            require $file;
        })();
    }

    private static function lockPath(int $shipmentId): string
    {
        return Pt_Reports_OutputFolder::shipmentLockPath($shipmentId);
    }

    // -------------------------------------------------------------------------
    // PUBLIC API METHODS
    // -------------------------------------------------------------------------

    /**
     * Get list of shipments to process (from queue or manual mode).
     * Use this with setupShipment() for fine-grained control.
     *
     * @return array List of shipment rows to process
     */
    public function getShipmentsToProcess(): array
    {
        return $this->fetchShipmentsToProcess();
    }

    /**
     * Set up processing for a single shipment.
     * Must be called before participantReports() or summaryReport().
     *
     * @param array $evalRow Shipment data from getShipmentsToProcess()
     * @param resource|null $manualShipmentLock Optional pre-acquired lock for manual mode
     * @return bool True if setup succeeded, false if shipment should be skipped
     */
    public function setupShipment(array $evalRow, $manualShipmentLock = null): bool
    {
        $shipmentId = isset($evalRow['shipment_id']) ? (int) $evalRow['shipment_id'] : 0;

        // Acquire lock for this shipment
        $shipmentLock = $this->tryAcquireShipmentLock($shipmentId, $manualShipmentLock);
        if ($shipmentLock === false) {
            return false; // Skip - couldn't acquire lock
        }

        // Claim the queue row. An admin may have cancelled it since it was fetched,
        // and only a row still 'pending' may start.
        if (!empty($evalRow['id'])) {
            $claimed = $this->db->update('queue_report_generation', [
                'status' => ($evalRow['report_type'] ?? '') === 'finalized' ? 'finalizing' : 'generating',
                'last_updated_on' => new Zend_Db_Expr('now()'),
                'processing_started_at' => new Zend_Db_Expr('now()'),
                'last_heartbeat' => new Zend_Db_Expr('now()'),
            ], ['id = ?' => (int) $evalRow['id'], "status = 'pending'"]);
            if ($claimed === 0) {
                if (is_resource($shipmentLock)) {
                    flock($shipmentLock, LOCK_UN);
                    fclose($shipmentLock);
                }
                return false;
            }
            // The run folder is named after the request this claim took. A re-queue
            // since the row was fetched changed requested_on, so read it again.
            $evalRow['requested_on'] = $this->db->fetchOne(
                $this->db->select()->from('queue_report_generation', ['requested_on'])->where('id = ?', (int) $evalRow['id'])
            );
        }

        $evalRow['report_approver'] = $this->resolveReportApprover($evalRow);
        $this->currentShipment = $evalRow;
        $this->currentShipmentLock = $shipmentLock;

        // Clear what earlier runs of the shipment left behind, before anything
        // here changes the shipment. A run that died after recording its result
        // keeps its reports only while the shipment still shows that result.
        Pt_Reports_OutputFolder::removeRuns((int) $evalRow['shipment_id'], $this->db);

        // Evaluate shipment if needed
        $this->evaluateShipmentIfNeeded($evalRow, $this->evaluatedShipments);

        // Prepare the run folder. The live reports stay until the run completes.
        if (!empty($evalRow['shipment_code'])) {
            $this->prepareRunFolder($evalRow);
        }

        // Load COVID-19 gene types if needed
        $this->currentGeneTypes = null;
        if (isset($evalRow['scheme_type']) && $evalRow['scheme_type'] == 'covid19') {
            $this->currentGeneTypes = $this->config->schemeService->getAllCovid19GeneTypeResponseWise();
        }

        // Update queue status
        $this->updateQueueStatus($evalRow, 'processing');

        // Ensure reports directory exists
        if (!file_exists($this->config->reportsPath)) {
            $this->config->commonService->makeDirectory($this->config->reportsPath);
        }

        // Get participant data
        $this->currentParticipantCounts = $this->fetchParticipantCounts($shipmentId);

        return true;
    }

    /**
     * Generate participant reports for the current shipment.
     * Requires setupShipment() to be called first.
     */
    public function participantReports(): void
    {
        if ($this->currentShipment === null) {
            throw new RuntimeException('participantReports() called without setupShipment()');
        }

        $evalRow = $this->currentShipment;
        $totParticipantsRes = $this->currentParticipantCounts;
        $resultStatus = $evalRow['report_type'];
        $reportedCount = isset($totParticipantsRes['reported_count']) ? (int) $totParticipantsRes['reported_count'] : 0;

        if ($this->opts->skipParticipantReports) {
            if ($this->opts->isCli) {
                Pt_Commons_MiscUtility::console()->writeln('  <fg=yellow>-</> Participant reports: <comment>skipped</comment> (-s flag)');
            }
            return;
        }

        $this->generateParticipantReports($evalRow, $totParticipantsRes, $this->currentGeneTypes, $reportedCount, $resultStatus);
    }

    /**
     * Generate summary report for the current shipment.
     * Requires setupShipment() to be called first.
     */
    public function summaryReport(): void
    {
        if ($this->currentShipment === null) {
            throw new RuntimeException('summaryReport() called without setupShipment()');
        }

        $evalRow = $this->currentShipment;
        $totParticipantsRes = $this->currentParticipantCounts;
        $resultStatus = $evalRow['report_type'];
        $this->assertRunNotCancelled($evalRow);

        if ($this->opts->skipSummaryReport) {
            if ($this->opts->isCli) {
                Pt_Commons_MiscUtility::console()->writeln('  <fg=yellow>-</> Summary report: <comment>skipped</comment> (-p flag)');
            }
            return;
        }

        $this->generateSummaryReport($evalRow, $totParticipantsRes, $resultStatus);
    }

    /**
     * Finalize processing for the current shipment (ZIP, notifications, cleanup).
     * Requires setupShipment() to be called first.
     */
    public function completeShipmentReports(): void
    {
        if ($this->currentShipment === null) {
            throw new RuntimeException('completeShipmentReports() called without setupShipment()');
        }

        $evalRow = $this->currentShipment;
        $totParticipantsRes = $this->currentParticipantCounts;
        $this->assertRunNotCancelled($evalRow);

        // Create ZIP archive
        $this->createZipArchive($evalRow);

        // Close the run, put its reports live, then send notifications.
        $this->completeShipmentProcessing($evalRow, $totParticipantsRes);

        // Release lock
        if (is_resource($this->currentShipmentLock)) {
            flock($this->currentShipmentLock, LOCK_UN);
            fclose($this->currentShipmentLock);
        }

        // Clear current shipment state
        $this->currentShipment = null;
        $this->currentParticipantCounts = null;
        $this->currentGeneTypes = null;
        $this->currentShipmentLock = null;
    }

    /**
     * Stop when an admin has cancelled this run or queued it again. Both leave
     * the queue row out of 'generating'/'finalizing' (as 'cancelled' or
     * 'pending'). 'failed' does not stop the run: reset-stale-jobs.php can mark
     * a slow but live run failed, and the run then records its real result.
     * Terminal runs of one shipment have no queue row and are never cancelled.
     */
    private function assertRunNotCancelled(array $evalRow): void
    {
        if (empty($evalRow['id'])) {
            return;
        }
        $status = $this->db->fetchOne(
            $this->db->select()->from('queue_report_generation', ['status'])->where('id = ?', (int) $evalRow['id'])
        );
        // A cancelled shipment deletes its queue rows, so a missing row is a cancel too.
        if ($status === false || $status === 'cancelled' || $status === 'pending') {
            throw new RunCancelledException("An admin cancelled the report job for shipment {$evalRow['shipment_code']}.");
        }
    }

    /**
     * Leave a cancelled run. The cancel already set the queue row and the
     * shipment, and a new run may be queued on the same row, so nothing is
     * written here. Only the lock and this process's state are released.
     */
    public function abandonCancelledRun(): void
    {
        $this->removeRunFolder();
        $this->restoreStateAfterStop();
        if (is_resource($this->currentShipmentLock)) {
            flock($this->currentShipmentLock, LOCK_UN);
            fclose($this->currentShipmentLock);
        }
        $this->currentShipment = null;
        $this->currentParticipantCounts = null;
        $this->currentGeneTypes = null;
        $this->currentShipmentLock = null;
    }

    /**
     * An evaluation inside the run (evaluate_before_generating_reports) ends by
     * setting the shipment to 'evaluated'. If the admin stopped the run during
     * it, that write came after the Stop set the shipment's resting state. Put
     * the resting state back, but only while the stopped run is still the last
     * thing that happened: its queue row is still 'cancelled', and the shipment
     * is still 'processing' or 'evaluated'. A re-queue or a new job changes both.
     */
    private function restoreStateAfterStop(): void
    {
        $evalRow = $this->currentShipment;
        if ($evalRow === null || empty($evalRow['id']) || empty($evalRow['shipment_id'])) {
            return;
        }
        try {
            $this->db->update('shipment', [
                'status' => new Zend_Db_Expr("IF(reports_generated_at IS NULL, 'evaluated', 'reports generated')"),
            ], [
                'shipment_id = ?' => (int) $evalRow['shipment_id'],
                "status IN ('processing', 'evaluated')",
                $this->db->quoteInto("EXISTS (SELECT 1 FROM queue_report_generation q WHERE q.id = ? AND q.status = 'cancelled')", (int) $evalRow['id']),
            ]);
        } catch (Throwable $e) {
            self::error('Could not restore the status of shipment ' . $evalRow['shipment_id'] . ' after a stop: ' . $e->getMessage(), $this->opts->isCli);
        }
    }

    /**
     * Record that report generation for a shipment failed.
     *
     * Marks the queue row 'failed' with a short reason so the UI can surface it,
     * reverts the shipment to a usable resting state so the admin can retry, and
     * releases the lock + clears current-shipment state so the outer loop can move
     * on to the next shipment instead of aborting the whole batch.
     */
    public function markShipmentFailed(array $evalRow, Throwable $e): void
    {
        $shipmentId = isset($evalRow['shipment_id']) ? (int) $evalRow['shipment_id'] : 0;
        $queueId = isset($evalRow['id']) ? (int) $evalRow['id'] : 0;
        $reportType = $evalRow['report_type'] ?? 'generateReport';

        // The run wrote only into its run folder, so the live reports are as
        // they were before it started.
        $this->removeRunFolder();

        // The shipment goes back to the state its live reports match:
        // 'reports generated' when it has generated reports, else 'evaluated'.
        // Both are non-ephemeral, so the retry buttons re-enable.
        $restingStatus = 'evaluated';
        try {
            if ($shipmentId > 0 && !empty($this->db->fetchOne(
                $this->db->select()->from('shipment', ['reports_generated_at'])->where('shipment_id = ?', $shipmentId)
            ))) {
                $restingStatus = 'reports generated';
            }
        } catch (Throwable $inner) {
            self::error('Could not read the report state of shipment ' . $shipmentId . ': ' . $inner->getMessage(), $this->opts->isCli);
        }

        // Keep the stored reason short and human-readable; the full trace is already logged.
        $message = basename($e->getFile()) . ':' . $e->getLine() . ' — ' . $e->getMessage();
        if (mb_strlen($message) > 1000) {
            $message = mb_substr($message, 0, 1000) . '…';
        }

        try {
            // Only a run that is still this process's own is marked failed. If an
            // admin cancelled or re-queued it meanwhile, the cancel set the
            // shipment's status and a new job may already be waiting.
            $stillOurs = true;
            if ($queueId > 0) {
                $stillOurs = $this->db->update('queue_report_generation', [
                    'status' => 'failed',
                    'error_message' => $message,
                    'last_updated_on' => new Zend_Db_Expr('now()'),
                    'completed_at' => new Zend_Db_Expr('now()'),
                    'last_heartbeat' => null,
                    'previous_status' => null,
                ], ['id = ?' => $queueId, "status IN ('generating', 'finalizing', 'failed')"]) > 0;
            }
            if ($shipmentId > 0 && $stillOurs) {
                $this->db->update('shipment', [
                    'status' => $restingStatus,
                    'report_in_queue' => 'no',
                    'processing_started_at' => null,
                    'last_heartbeat' => null,
                    'previous_status' => null,
                    'updated_on_admin' => new Zend_Db_Expr('now()'),
                ], 'shipment_id=' . $shipmentId);
            }
        } catch (Throwable $inner) {
            self::error('Could not record report failure for shipment ' . $shipmentId . ': ' . $inner->getMessage(), $this->opts->isCli);
        }

        if ($shipmentId > 0) {
            try {
                $code = (string) ($evalRow['shipment_code'] ?? '');
                (new Application_Model_DbTable_AuditLog())->addNewAuditLog(
                    ($reportType === 'finalized' ? 'Failed to finalize shipment - ' : 'Failed to generate reports for shipment - ') . ($code !== '' ? $code : "#{$shipmentId}"),
                    'shipment',
                    $this->auditActor($evalRow),
                    [
                        'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $code],
                        'facts' => ['Error' => $message, 'Status now' => $restingStatus],
                    ]
                );
            } catch (Throwable $inner) {
                self::error('Could not write the audit log for shipment ' . $shipmentId . ': ' . $inner->getMessage(), $this->opts->isCli);
            }
        }

        // Release the lock and clear state so the batch continues cleanly.
        if (is_resource($this->currentShipmentLock)) {
            flock($this->currentShipmentLock, LOCK_UN);
            fclose($this->currentShipmentLock);
        }
        $this->currentShipment = null;
        $this->currentParticipantCounts = null;
        $this->currentGeneTypes = null;
        $this->currentShipmentLock = null;
    }

    // -------------------------------------------------------------------------
    // SUBPROCESS MODE (for parallel participant report generation)
    // -------------------------------------------------------------------------

    /**
     * Printed by a worker as its very last step. The parent accepts a worker only if
     * it exited 0 and printed this: TCPDF's Error() calls die(), which ends the
     * process with exit code 0 part-way through, and that must count as a failure.
     */
    public const WORKER_DONE_MARKER = 'REPORT_WORKER_DONE';

    /**
     * Subprocess entry point: Generate participant PDFs for a specific chunk.
     * Called automatically by participantReports() when --procs > 1.
     */
    public function runAsSubProcess(): void
    {
        if (empty($this->opts->shipmentId) || $this->opts->workerLimit < 1) {
            self::log('Subprocess mode requires --shipment and --limit arguments', $this->opts->isCli);
            exit(1);
        }

        $shipmentId = (int) $this->opts->shipmentId;
        $resultStatus = $this->opts->reportType ?? 'generateReport';

        // Fetch shipment details
        $shipmentRow = $this->fetchShipmentForWorker($shipmentId, $resultStatus);
        if (empty($shipmentRow)) {
            self::log("Shipment $shipmentId not found for worker", $this->opts->isCli);
            exit(1);
        }

        $evalRow = [
            ...$shipmentRow,
            'shipment_id' => $shipmentId,
            'report_type' => $resultStatus,
        ];
        $evalRow['report_approver'] = $this->resolveReportApprover($evalRow);

        // Load COVID-19 gene types if needed
        $allGeneTypes = null;
        if (isset($evalRow['scheme_type']) && $evalRow['scheme_type'] == 'covid19') {
            $allGeneTypes = $this->config->schemeService->getAllCovid19GeneTypeResponseWise();
        }

        // Write into the run folder the main process created, never the live folder.
        if ($this->opts->runPath !== null) {
            if (!Pt_Reports_OutputFolder::isRunPath($this->opts->runPath)) {
                self::log('Worker run folder is not inside ' . Pt_Reports_OutputFolder::IN_PROGRESS . ': ' . $this->opts->runPath, $this->opts->isCli);
                exit(1);
            }
            $this->runPath = $this->opts->runPath;
        }

        // Ensure output directory exists
        $shipmentCodePath = $this->outputRoot() . DIRECTORY_SEPARATOR . $evalRow['shipment_code'];
        if (!is_dir($shipmentCodePath)) {
            mkdir($shipmentCodePath, 0777, true);
        }

        // Get participant counts
        $totParticipantsRes = $this->fetchParticipantCounts($shipmentId);
        if (!is_array($totParticipantsRes)) {
            echo PHP_EOL . self::WORKER_DONE_MARKER . PHP_EOL;
            exit(0);
        }

        $reportedCount = isset($totParticipantsRes['reported_count']) ? (int) $totParticipantsRes['reported_count'] : 0;

        if ($reportedCount > 0 && $this->opts->workerOffset <= $reportedCount) {
            $this->generateParticipantChunk(
                $evalRow,
                $totParticipantsRes,
                $allGeneTypes,
                $this->opts->workerOffset,
                $this->opts->workerLimit,
                $reportedCount,
                $resultStatus
            );
        }

        echo PHP_EOL . self::WORKER_DONE_MARKER . PHP_EOL;
        exit(0);
    }

    /**
     * Generate PDFs for a single chunk of participants.
     */
    private function generateParticipantChunk(
        array $evalRow,
        array $totParticipantsRes,
        ?array $allGeneTypes,
        int $offset,
        int $limit,
        int $reportedCount,
        string $resultStatus
    ): void {
        if (isset($totParticipantsRes['is_user_configured']) && $totParticipantsRes['is_user_configured'] == 'yes') {
            $totParticipantsRes['scheme_type'] = 'generic-test';
        }

        self::debugLog(
            "Worker fetching participants for shipment {$evalRow['shipment_id']} (offset {$offset}, limit {$limit})...",
            $this->opts->isCli,
            $this->opts->debug
        );

        $tFetchStart = microtime(true);
        $resultArray = $this->config->evalService->getIndividualReportsDataForPDF($evalRow['shipment_id'], $limit, $offset);
        self::debugLog(
            'Worker fetched in ' . round((microtime(true) - $tFetchStart) * 1000) . ' ms; rows=' . count($resultArray['shipment'] ?? []),
            $this->opts->isCli,
            $this->opts->debug
        );

        // Get distribution shipments for the Zimbabwe instance
        $shipmentsUnderDistro = null;
        if ($this->config->isZimbabweInstance && isset($totParticipantsRes['distribution_id'])) {
            $shipmentsUnderDistro = $this->config->shipmentService->getShipmentInReports($totParticipantsRes['distribution_id'], $evalRow['shipment_id'])[0];
        }

        $endValue = min($offset + ($limit - 1), $reportedCount);
        $bulkfileNameVal = "{$offset}-{$endValue}";

        if (!empty($resultArray)) {
            $participantLayoutFile = $this->resolveLayoutFile('participant', $totParticipantsRes['scheme_type']);

            self::debugLog(
                "Worker rendering PDFs for offset {$offset} using " . basename($participantLayoutFile) . '...',
                $this->opts->isCli,
                $this->opts->debug
            );

            $tRenderStart = microtime(true);
            $context = $this->buildParticipantLayoutContext($evalRow, $totParticipantsRes, $resultStatus, $allGeneTypes);
            $context['resultArray'] = $resultArray;
            $context['bulkfileNameVal'] = $bulkfileNameVal;
            $context['shipmentsUnderDistro'] = $shipmentsUnderDistro;

            self::includeWithContext($participantLayoutFile, $context);
            self::debugLog(
                'Worker rendered PDFs in ' . round((microtime(true) - $tRenderStart) * 1000) . ' ms',
                $this->opts->isCli,
                $this->opts->debug
            );
        }
    }

    // -------------------------------------------------------------------------
    // PARTICIPANT REPORT GENERATION
    // -------------------------------------------------------------------------

    /**
     * Generate all participant reports for a shipment (sequential or parallel).
     */
    private function generateParticipantReports(
        array $evalRow,
        array $totParticipantsRes,
        ?array $allGeneTypes,
        int $reportedCount,
        string $resultStatus
    ): void {
        if ($reportedCount <= 0) {
            if ($this->opts->isCli) {
                Pt_Commons_MiscUtility::console()->writeln('  <fg=yellow>-</> Participant reports: <comment>skipped</comment> (no participants reported)');
            }
            return;
        }

        // Sequential runs check for a cancel between batches, so the batch size
        // bounds how long Stop takes here: about 15 seconds at 100 TB reports.
        $chunkSize = 100;
        $progressBar = $this->startParticipantProgressBar($reportedCount);

        // The parallel path returns false when it could not start a single worker;
        // fall back to generating in this process rather than finishing with no reports.
        if ($this->opts->procs <= 1 || !$this->generateParticipantReportsParallel($evalRow, $reportedCount, $resultStatus, $progressBar)) {
            $this->generateParticipantReportsSequential($evalRow, $totParticipantsRes, $allGeneTypes, $reportedCount, $resultStatus, $chunkSize, $progressBar);
        }

        if ($progressBar) {
            Pt_Commons_MiscUtility::spinnerFinish($progressBar);
        }

        if ($this->opts->isCli) {
            $pdfCount = count(glob($this->outputRoot() . DIRECTORY_SEPARATOR . $evalRow['shipment_code'] . DIRECTORY_SEPARATOR . '*.pdf'));
            Pt_Commons_MiscUtility::console()->writeln("  <fg=green>✓</> Participant reports: <comment>{$pdfCount}</comment> PDFs generated");
        }
    }

    /**
     * Generate participant reports sequentially (single process).
     */
    private function generateParticipantReportsSequential(
        array $evalRow,
        array $totParticipantsRes,
        ?array $allGeneTypes,
        int $reportedCount,
        string $resultStatus,
        int $chunkSize,
        $progressBar
    ): void {
        $lastCount = $this->getPdfCount($evalRow['shipment_code']);

        // Loop-invariants — hoisted out of the per-batch loop.
        if (($totParticipantsRes['is_user_configured'] ?? '') === 'yes') {
            $totParticipantsRes['scheme_type'] = 'generic-test';
        }
        $participantLayoutFile = $this->resolveLayoutFile('participant', $totParticipantsRes['scheme_type']);
        $baseContext = $this->buildParticipantLayoutContext($evalRow, $totParticipantsRes, $resultStatus, $allGeneTypes);

        $shipmentsUnderDistro = null;
        if ($this->config->isZimbabweInstance) {
            $shipmentsUnderDistro = $this->config->shipmentService->getShipmentInReports(
                $totParticipantsRes['distribution_id'],
                $evalRow['shipment_id']
            )[0];
        }
        $baseContext['shipmentsUnderDistro'] = $shipmentsUnderDistro;

        $layoutBasename = basename($participantLayoutFile);

        // reportedCount is an upper bound; the fetch query can return fewer
        // rows (skipped participants, soft-deletes). Keep paging until a batch
        // comes back empty rather than trusting the count.
        for ($offset = 0; ; $offset += $chunkSize) {
            // Every batch: a batch of TB reports can take several minutes, and the
            // stale-job cleaner treats 5 minutes without a heartbeat as a crash.
            Pt_Commons_MiscUtility::updateHeartbeat('queue_report_generation', 'shipment_id', $evalRow['shipment_id'], 1);
            $this->assertRunNotCancelled($evalRow);

            self::debugLog(
                "Fetching participants for shipment {$evalRow['shipment_id']} (offset {$offset}, limit {$chunkSize})...",
                $this->opts->isCli,
                $this->opts->debug
            );

            $tFetchStart = microtime(true);
            $resultArray = $this->config->evalService->getIndividualReportsDataForPDF($evalRow['shipment_id'], $chunkSize, $offset);
            $fetchedRows = count($resultArray['shipment'] ?? []);
            self::debugLog(
                'Fetched in ' . round((microtime(true) - $tFetchStart) * 1000) . " ms; rows={$fetchedRows}",
                $this->opts->isCli,
                $this->opts->debug
            );

            if ($fetchedRows === 0) {
                break;
            }

            $context = $baseContext;
            $context['resultArray'] = $resultArray;
            $context['bulkfileNameVal'] = "{$offset}-" . ($offset + $fetchedRows - 1);

            self::debugLog(
                "Rendering PDFs for offset {$offset} using {$layoutBasename}...",
                $this->opts->isCli,
                $this->opts->debug
            );

            $tRenderStart = microtime(true);
            self::includeWithContext($participantLayoutFile, $context);
            self::debugLog(
                'Rendered PDFs in ' . round((microtime(true) - $tRenderStart) * 1000) . ' ms',
                $this->opts->isCli,
                $this->opts->debug
            );

            $newCount = $this->getPdfCount($evalRow['shipment_code']);
            $delta = $newCount - $lastCount;
            if ($delta > 0 && $progressBar) {
                Pt_Commons_MiscUtility::spinnerAdvance($progressBar, $delta);
            }
            $lastCount = $newCount;
        }
    }

    /**
     * Generate participant reports in parallel using worker subprocesses.
     *
     * Returns false when no worker could be started, so the caller generates in
     * this process instead. A worker that fails is retried once on its own; if it
     * fails again the run throws, and the main loop marks the shipment failed with
     * the reason. Finishing would package and publish a set with reports missing.
     */
    private function generateParticipantReportsParallel(
        array $evalRow,
        int $reportedCount,
        string $resultStatus,
        $progressBar
    ): bool {
        $batchSize = (int) ceil($reportedCount / $this->opts->procs);
        if ($batchSize < 1) {
            $batchSize = 1;
        }

        $processes = [];
        $notStarted = [];
        for ($offset = 0; $offset <= $reportedCount; $offset += $batchSize) {
            $process = $this->startWorker($evalRow, $offset, $batchSize, $resultStatus);
            if ($process !== null) {
                $processes[] = ['process' => $process, 'offset' => $offset];
            } else {
                $notStarted[] = $offset;
            }
        }

        if (empty($processes)) {
            self::error('Failed to start any worker processes; generating in this process instead.', $this->opts->isCli);
            return false;
        }

        // Monitor workers and update progress. A share whose worker never started
        // is a failure too, or its participants would silently get no report.
        $failedOffsets = array_merge($notStarted, $this->monitorWorkerProcesses($processes, $evalRow, $progressBar));

        // Retry each failed share once, one at a time. Most failures are transient
        // (a memory spike, a chart renderer hiccup) and pass the second time.
        $stillFailed = [];
        foreach ($failedOffsets as $offset) {
            self::warn("Retrying the worker for offset {$offset}.", $this->opts->isCli);
            $process = $this->startWorker($evalRow, $offset, $batchSize, $resultStatus);
            if ($process === null) {
                $stillFailed[] = $offset;
                continue;
            }
            $retry = [['process' => $process, 'offset' => $offset]];
            if (!empty($this->monitorWorkerProcesses($retry, $evalRow, $progressBar))) {
                $stillFailed[] = $offset;
            }
        }

        if (!empty($stillFailed)) {
            $batches = count($stillFailed);
            throw new RuntimeException(
                "Participant reports could not be generated for {$batches} batch(es) of up to {$batchSize} participants"
                . ' (offsets ' . implode(', ', $stillFailed) . '), even after a retry. The run was stopped so an'
                . ' incomplete set of reports is not published. Check the error log, then generate again.'
            );
        }

        // Verify PDFs were created
        $participantPdfs = glob($this->outputRoot() . DIRECTORY_SEPARATOR . $evalRow['shipment_code'] . DIRECTORY_SEPARATOR . '*.pdf');
        if (empty($participantPdfs)) {
            self::warn('Parallel generation finished without errors but produced no participant PDFs.', $this->opts->isCli);
        }

        return true;
    }

    /**
     * Start one worker subprocess for a share of the participants. Null if it could
     * not be started.
     */
    private function startWorker(array $evalRow, int $offset, int $batchSize, string $resultStatus): ?Process
    {
        $phpBinary = defined('PHP_BINARY') && is_string(PHP_BINARY) && PHP_BINARY !== '' ? PHP_BINARY : 'php';
        try {
            $process = new Process([
                $phpBinary,
                __FILE__,
                '--worker',
                '--shipment',
                $evalRow['shipment_id'],
                '--offset',
                $offset,
                '--limit',
                $batchSize,
                '--reportType',
                $resultStatus,
                ...($this->runPath !== null ? ['--runPath', $this->runPath] : []),
            ]);
            $process->setTimeout(null);
            $process->start();

            return $process;
        } catch (Throwable $t) {
            self::error("Failed to start worker for offset {$offset}: " . $t->getMessage(), $this->opts->isCli);

            return null;
        }
    }

    /**
     * Monitor running worker processes and update progress bar.
     */
    private function monitorWorkerProcesses(array &$processes, array $evalRow, $progressBar): array
    {
        $failedOffsets = [];
        $lastCount = $this->getPdfCount($evalRow['shipment_code']);
        $lastProgressRedrawAt = microtime(true);
        $lastCancelCheckAt = microtime(true);

        while (count($processes) > 0) {
            // About every 2 seconds. A cancelled run stops its workers first, so
            // none keeps writing reports after the run has ended.
            if ((microtime(true) - $lastCancelCheckAt) >= 2.0) {
                $lastCancelCheckAt = microtime(true);
                try {
                    $this->assertRunNotCancelled($evalRow);
                } catch (RunCancelledException $cancelled) {
                    foreach ($processes as $procData) {
                        $procData['process']->stop(5);
                    }
                    $processes = [];
                    throw $cancelled;
                }
            }

            foreach ($processes as $key => $procData) {
                $process = $procData['process'];
                $offset = $procData['offset'];

                if (!$process->isRunning()) {
                    if (!$this->handleWorkerCompletion($process, $offset, $progressBar)) {
                        $failedOffsets[] = $offset;
                    }
                    unset($processes[$key]);
                }
            }

            // Update progress
            $currentCount = $this->getPdfCount($evalRow['shipment_code']);
            $delta = $currentCount - $lastCount;
            if ($delta > 0 && $progressBar) {
                Pt_Commons_MiscUtility::spinnerAdvance($progressBar, $delta);
                $lastCount = $currentCount;
                $lastProgressRedrawAt = microtime(true);
            } elseif ($progressBar && (microtime(true) - $lastProgressRedrawAt) >= 1.0) {
                // Redraw periodically for elapsed time updates (advance by 0)
                Pt_Commons_MiscUtility::spinnerAdvance($progressBar, 0);
                $lastProgressRedrawAt = microtime(true);
            }

            // Keep the queue row alive while the workers run. Without this the row's
            // heartbeat stood still for the whole parallel run, and reset-stale-jobs
            // treats 5 minutes without one as a crashed run. About every 15 seconds.
            if (!empty($evalRow['id'])) {
                Pt_Commons_MiscUtility::updateHeartbeat('queue_report_generation', 'id', $evalRow['id'], 100);
            }

            usleep(150000);
        }

        return $failedOffsets;
    }

    /**
     * Handle completion of a worker process.
     */
    private function handleWorkerCompletion(Process $process, int $offset, $progressBar): bool
    {
        try {
            $out = (string) $process->getOutput();
            $finished = str_contains($out, self::WORKER_DONE_MARKER);
            if (!$process->isSuccessful() || !$finished) {
                $exitCode = $process->getExitCode();
                $err = trim((string) $process->getErrorOutput());
                if ($err === '' && !$finished) {
                    // die() prints its message to stdout, for example "TCPDF ERROR: ...".
                    $err = 'stopped before finishing: ' . trim(strip_tags($out));
                }
                $msg = "Worker failed (offset {$offset}" . ($exitCode !== null ? ", exit {$exitCode}" : '') . ')';
                if ($err !== '') {
                    $msg .= ': ' . preg_replace('/\\s+/', ' ', $err);
                }

                if ($this->opts->isCli && $progressBar) {
                    Pt_Commons_MiscUtility::spinnerPausePrint($progressBar, static function () use ($msg): void {
                        Pt_Commons_MiscUtility::console()->getErrorOutput()->writeln("<error> FAIL </error> {$msg}");
                    });
                } else {
                    self::error($msg, $this->opts->isCli);
                }

                return false;
            }

            $out = trim(str_replace(self::WORKER_DONE_MARKER, '', $out));
            if ($out !== '') {
                self::log("Worker completed (offset {$offset}) output: " . $out, $this->opts->isCli);
            }

            return true;
        } catch (Throwable $t) {
            self::error("Worker crashed while waiting (offset {$offset}): " . $t->getMessage(), $this->opts->isCli);

            return false;
        }
    }

    // -------------------------------------------------------------------------
    // SUMMARY REPORT GENERATION
    // -------------------------------------------------------------------------

    /**
     * Generate summary report for a shipment.
     */
    private function generateSummaryReport(array $evalRow, array $totParticipantsRes, string $resultStatus): void
    {
        if ($this->opts->isCli) {
            Pt_Commons_MiscUtility::console()->writeln('  Generating summary report...');
        }

        // Get distribution shipments for the Zimbabwe instance
        $shipmentsUnderDistro = null;
        if ($this->config->isZimbabweInstance && isset($totParticipantsRes['distribution_id'])) {
            $shipmentsUnderDistro = $this->config->shipmentService->getShipmentInReports($totParticipantsRes['distribution_id'], $evalRow['shipment_id'])[0] ?? null;
        }

        $shipmentAttribute = Pt_Commons_JsonUtility::safeDecode($evalRow['shipment_attributes']);
        $noOfTests = (isset($shipmentAttribute['dtsTestPanelType']) && $shipmentAttribute['dtsTestPanelType'] == 'yes')
            ? ['screening', 'confirmatory']
            : null;

        // DTS scheme with multiple panel types
        if (isset($noOfTests) && !empty($noOfTests) && $evalRow['scheme_type'] == 'dts') {
            foreach ($noOfTests as $panelTestType) {
                $this->generateSummaryForPanel($evalRow, $totParticipantsRes, $resultStatus, $shipmentsUnderDistro, $panelTestType);
            }
        } else {
            // Standard summary report
            $this->generateSummaryForPanel($evalRow, $totParticipantsRes, $resultStatus, $shipmentsUnderDistro, null);
        }

        if ($this->opts->isCli) {
            Pt_Commons_MiscUtility::console()->writeln('  <fg=green>✓</> Summary report generated');
        }
    }

    /**
     * Generate summary report for a specific panel type (or null for standard).
     */
    private function generateSummaryForPanel(
        array $evalRow,
        array $totParticipantsRes,
        string $resultStatus,
        ?array $shipmentsUnderDistro,
        ?string $panelTestType
    ): void {
        $resultArray = $this->config->evalService->getSummaryReportsDataForPDF($evalRow['shipment_id'], $panelTestType);
        $responseResult = $this->config->evalService->getResponseReports($evalRow['shipment_id'], $panelTestType);
        $participantPerformance = $this->config->reportService->getParticipantPerformanceReportByShipmentId($evalRow['shipment_id'], $panelTestType);
        $correctivenessArray = $this->config->reportService->getCorrectiveActionReportByShipmentId($evalRow['shipment_id'], $panelTestType);

        if (empty($resultArray)) {
            return;
        }

        Pt_Commons_MiscUtility::updateHeartbeat('queue_report_generation', 'shipment_id', $evalRow['shipment_id']);

        if (isset($totParticipantsRes['is_user_configured']) && $totParticipantsRes['is_user_configured'] == 'yes') {
            $resultArray['shipment']['scheme_type'] = 'generic-test';
        }

        $summaryLayoutFile = $this->resolveLayoutFile('summary', $resultArray['shipment']['scheme_type']);

        $context = $this->buildSummaryLayoutContext($evalRow, $resultStatus, $shipmentsUnderDistro);
        $context['resultArray'] = $resultArray;
        $context['responseResult'] = $responseResult;
        $context['participantPerformance'] = $participantPerformance;
        $context['correctivenessArray'] = $correctivenessArray;
        $context['panelTestType'] = $panelTestType ?? '';

        self::includeWithContext($summaryLayoutFile, $context);
    }

    // -------------------------------------------------------------------------
    // HELPER METHODS
    // -------------------------------------------------------------------------

    /**
     * Resolve the layout file path for participant or summary reports.
     */
    private function resolveLayoutFile(string $type, string $schemeType): string
    {
        $baseDir = ($type === 'participant') ? PARTICIPANT_REPORTS_LAYOUT : SUMMARY_REPORTS_LAYOUT;

        // Default layout
        $layoutFile = $baseDir . DIRECTORY_SEPARATOR . 'default' . DIRECTORY_SEPARATOR . $schemeType . '.phtml';

        // Check for custom layout
        if (!empty($this->config->layout)) {
            $customLayoutFile = $baseDir . DIRECTORY_SEPARATOR . $this->config->layout . DIRECTORY_SEPARATOR . $schemeType . '.phtml';
            if (file_exists($customLayoutFile)) {
                $layoutFile = $customLayoutFile;
            }
        }

        return $layoutFile;
    }

    /**
     * Layouts that only replace some template files and otherwise behave like another
     * layout. The PDF classes and the templates branch on the layout name (title,
     * footer position, header spacing), so these layouts pass the name they copy.
     */
    private const LAYOUT_BEHAVES_AS = [
        'iressef' => 'default',
    ];

    /** The layout name handed to templates and the PDF classes. */
    private function templateLayout(): ?string
    {
        $layout = $this->config->layout;
        return self::LAYOUT_BEHAVES_AS[(string) $layout] ?? $layout;
    }

    /**
     * Build context array for participant layout templates.
     */
    private function buildParticipantLayoutContext(
        array $evalRow,
        array $totParticipantsRes,
        string $resultStatus,
        ?array $allGeneTypes
    ): array {
        return [
            'reportService' => $this->config->reportService,
            'schemeService' => $this->config->schemeService,
            'shipmentService' => $this->config->shipmentService,
            'commonService' => $this->config->commonService,
            'reportFormat' => $this->config->reportFormat,
            'recencyAssay' => $this->config->recencyAssay,
            'allGeneTypes' => $allGeneTypes,
            'downloadDirectory' => $this->config->downloadDirectory,
            'trainingInstance' => $this->config->trainingInstance,
            'evalRow' => $evalRow,
            'totParticipantsRes' => $totParticipantsRes,
            'reportsPath' => $this->outputRoot(),
            'resultStatus' => $resultStatus,
            'layout' => $this->templateLayout(),
            'header' => $this->config->header,
            'instituteAddressPosition' => $this->config->instituteAddressPosition,
            'reportComment' => $this->config->reportComment,
            'logo' => $this->config->logo,
            'logoRight' => $this->config->logoRight,
            'templateTopMargin' => $this->config->templateTopMargin,
            'instance' => $this->config->instance,
            'passPercentage' => $this->config->passPercentage,
            'watermark' => $this->config->watermark,
            'customField1' => $this->config->customField1,
            'customField2' => $this->config->customField2,
            'haveCustom' => $this->config->haveCustom,
        ];
    }

    /**
     * Build context array for summary layout templates.
     */
    private function buildSummaryLayoutContext(array $evalRow, string $resultStatus, ?array $shipmentsUnderDistro): array
    {
        return [
            'reportService' => $this->config->reportService,
            'schemeService' => $this->config->schemeService,
            'shipmentService' => $this->config->shipmentService,
            'commonService' => $this->config->commonService,
            'evalService' => $this->config->evalService,
            'trainingInstance' => $this->config->trainingInstance,
            'evalRow' => $evalRow,
            'reportsPath' => $this->outputRoot(),
            'resultStatus' => $resultStatus,
            'layout' => $this->templateLayout(),
            'header' => $this->config->header,
            'instituteAddressPosition' => $this->config->instituteAddressPosition,
            'reportComment' => $this->config->reportComment,
            'logo' => $this->config->logo,
            'logoRight' => $this->config->logoRight,
            'templateTopMargin' => $this->config->templateTopMargin,
            'instance' => $this->config->instance,
            'passPercentage' => $this->config->passPercentage,
            'watermark' => $this->config->watermark,
            'customField1' => $this->config->customField1,
            'customField2' => $this->config->customField2,
            'haveCustom' => $this->config->haveCustom,
            'shipmentsUnderDistro' => $shipmentsUnderDistro,
        ];
    }

    /**
     * Fetch shipment details for worker mode.
     */
    /**
     * Resolve the single name a report prints as its approver.
     *
     * Layouts used to write `pt_co_ordinator_name ?? saname`, and saname is whichever admin
     * happened to click Generate Reports -- someone who never approved anything. The order
     * here is what the report is actually asserting: the approval signed off at finalize,
     * else this shipment's own coordinator, else the standing approver from report-config.
     * An empty result means the layout omits the line rather than printing a label with no
     * name after it.
     */
    private function resolveReportApprover(array $evalRow): string
    {
        foreach (['results_approved_by', 'pt_co_ordinator_name'] as $key) {
            $name = trim((string) ($evalRow[$key] ?? ''));
            if ($name !== '') {
                return $name;
            }
        }

        if ($this->standingApprover === null) {
            $this->standingApprover = trim((string) ($this->config->reportService->getReportConfigValue('report-approver-name') ?? ''));
        }

        return $this->standingApprover;
    }

    private function fetchShipmentForWorker(int $shipmentId, string $reportType = 'generateReport'): ?array
    {
        return $this->db->fetchRow(
            $this->db->select()
                ->from(
                    ['s' => 'shipment'],
                    [
                        'shipment_code',
                        'scheme_type',
                        'shipment_attributes',
                        'pt_co_ordinator_name',
                        'results_approved_by',
                        // The approval recorded when the shipment was finalized. Falls back to
                        // the report-generation timestamp for shipments finalized before there
                        // was anywhere to record one, so old reports keep the date they had.
                        'approval_date' => new Zend_Db_Expr('COALESCE(s.results_approved_on, qrg.date_finalised)'),
                        'distribution_id',
                    ]
                )
                ->joinLeft(['sl' => 'scheme_list'], 's.scheme_type=sl.scheme_id', ['scheme_name', 'is_user_configured'])
                ->joinLeft(['qrg' => 'queue_report_generation'], 's.shipment_id=qrg.shipment_id AND ' . $this->db->quoteInto('qrg.report_type = ?', $reportType), ['date_finalised'])
                ->where('s.shipment_id = ?', $shipmentId)
        );
    }

    /**
     * Fetch participant counts for a shipment.
     */
    private function fetchParticipantCounts(int $shipmentId): ?array
    {
        // reported_count is the upper bound the parallel chunker uses to dispatch
        // workers, so it must cover exactly the set getIndividualReportsDataForPDF()
        // will return. When excluded submissions are included, widen it to match that
        // query's submission-signal predicate; otherwise keep the historical count.
        $includeExcluded = strtolower((string) $this->config->generateReportsForExcluded) === 'yes';
        $reportedCountExpr = $includeExcluded
            ? "SUM(spm.response_status IN ('responded', 'late', 'late_submitted', 'late_rejected') OR spm.shipment_test_date > '1970-01-01' OR IFNULL(spm.is_pt_test_not_performed, 'no') = 'yes')"
            : "SUM(spm.response_status LIKE 'responded' AND NOT " . Application_Service_Evaluation::sqlPendingLateSubmission('spm') . " AND IFNULL(spm.is_excluded, 'no') = 'no')";

        return $this->db->fetchRow(
            $this->db->select()->from(
                ['spm' => 'shipment_participant_map'],
                [
                    'custom_field_1',
                    'custom_field_2',
                    'participant_count' => new Zend_Db_Expr('count("participant_id")'),
                    'reported_count' => new Zend_Db_Expr($reportedCountExpr),
                ]
            )
                ->joinLeft(['res' => 'r_results'], 'res.result_id=spm.final_result', [])
                ->joinLeft(['s' => 'shipment'], 's.shipment_id=spm.shipment_id', ['scheme_type', 'distribution_id'])
                ->joinLeft(['sl' => 'scheme_list'], 's.scheme_type=sl.scheme_id', ['is_user_configured'])
                ->where('spm.shipment_id = ?', $shipmentId)
                ->group('spm.shipment_id')
        );
    }

    /**
     * Fetch shipments to process from queue or manual mode.
     */
    private function fetchShipmentsToProcess(): array
    {
        if ($this->opts->isManualShipmentMode()) {
            $manualReportType = $this->opts->reportType ?? 'generateReport';
            $shipmentRow = $this->db->select()
                ->from(
                    ['s' => 'shipment'],
                    [
                        'shipment_id',
                        'shipment_code',
                        'scheme_type',
                        'shipment_attributes',
                        'pt_co_ordinator_name',
                        'results_approved_by',
                        // The approval recorded when the shipment was finalized. Falls back to
                        // the report-generation timestamp for shipments finalized before there
                        // was anywhere to record one, so old reports keep the date they had.
                        'approval_date' => new Zend_Db_Expr('COALESCE(s.results_approved_on, qrg.date_finalised)'),
                        'distribution_id',
                    ]
                )
                ->joinLeft(['sl' => 'scheme_list'], 's.scheme_type=sl.scheme_id', ['scheme_name', 'is_user_configured'])
                ->joinLeft(['qrg' => 'queue_report_generation'], 's.shipment_id=qrg.shipment_id AND ' . $this->db->quoteInto('qrg.report_type = ?', $manualReportType), ['date_finalised'])
                ->where('s.shipment_id = ?', $this->opts->shipmentId);

            $evalRow = $this->db->fetchRow($shipmentRow);
            if (empty($evalRow)) {
                throw new Exception("Shipment {$this->opts->shipmentId} not found.");
            }

            $evalRow['report_type'] = $manualReportType;
            $evalRow['saname'] = '';
            $evalRow['requested_by'] = 0;
            $evalRow['id'] = null;

            return [$evalRow];
        }

        // Fetch from queue
        $queueLimit = 3;
        return $this->db->fetchAll(
            $this->db->select()
                ->from(['eq' => 'queue_report_generation'])
                ->joinLeft(
                    ['s' => 'shipment'],
                    's.shipment_id=eq.shipment_id',
                    [
                        'shipment_code',
                        'scheme_type',
                        'shipment_attributes',
                        'pt_co_ordinator_name',
                        'results_approved_by',
                        // Summary reports read this row directly -- they are never re-fetched
                        // through fetchShipmentForWorker() the way participant reports are in
                        // subprocess mode -- so the approval has to be selected here too, or
                        // the queued cron run prints no approval date at all.
                        'approval_date' => new Zend_Db_Expr('COALESCE(s.results_approved_on, eq.date_finalised)'),
                    ]
                )
                ->joinLeft(['sl' => 'scheme_list'], 's.scheme_type=sl.scheme_id', ['scheme_name'])
                ->joinLeft(['sa' => 'system_admin'], 'eq.requested_by=sa.admin_id', ['saname' => new Zend_Db_Expr("CONCAT(sa.first_name,' ',sa.last_name)")])
                ->where('eq.status=?', 'pending')
                ->limit($queueLimit)
        );
    }

    /**
     * Try to acquire lock for a shipment in the processing loop.
     * @return resource|false Lock handle or false if should skip
     */
    private function tryAcquireShipmentLock(int $shipmentId, $manualShipmentLock)
    {
        if ($shipmentId <= 0) {
            return null;
        }

        // Reuse existing lock in manual mode
        if ($this->opts->isManualShipmentMode() && $shipmentId === (int) $this->opts->shipmentId && is_resource($manualShipmentLock)) {
            return $manualShipmentLock;
        }

        $lock = self::acquireShipmentLock($shipmentId);
        if (is_resource($lock)) {
            return $lock;
        }

        // Lock acquisition failed
        $info = self::getShipmentLockInfo($shipmentId);
        $running = self::isPidRunning($info['pid']);
        $ageMinutes = ($info['mtime'] ? (int) floor((time() - $info['mtime']) / 60) : null);

        if ($this->opts->force) {
            $ttlOk = ($this->opts->lockTtlMinutes > 0 && $ageMinutes !== null && $ageMinutes >= $this->opts->lockTtlMinutes && !$running);
            if ($ttlOk && is_string($info['path']) && $info['path'] !== '' && is_file($info['path'])) {
                @unlink($info['path']);
                $lock = self::acquireShipmentLock($shipmentId);
                if (is_resource($lock)) {
                    return $lock;
                }
            }
            self::warn(
                "Shipment {$shipmentId} appears locked (lock file: {$info['path']}). " .
                'Proceeding due to --force. This can corrupt output if another job is actually running.',
                $this->opts->isCli
            );
            return null;
        }

        $details = "lock file: {$info['path']}";
        if ($info['pid']) {
            $details .= ", pid: {$info['pid']}" . ($running ? ' (running)' : ' (not running)');
        }
        if ($ageMinutes !== null) {
            $details .= ", age: {$ageMinutes}m";
        }
        self::warn("Shipment {$shipmentId} is already being processed by another report generation job ({$details}). Skipping.", $this->opts->isCli);

        return false;
    }

    /**
     * Evaluate shipment if configured to do so.
     */
    private function evaluateShipmentIfNeeded(array $evalRow, array &$evaluatedShipments): void
    {
        if (($evalRow['report_type'] != 'finalized' && $evalRow['report_type'] != 'generateReport') || $this->config->evaluateOnFinalized != 'yes') {
            return;
        }

        if ($this->opts->isCli) {
            Pt_Commons_MiscUtility::console()->writeln("Evaluating shipment ID: <comment>{$evalRow['shipment_id']}</comment>");
        }

        $shipmentId = $evalRow['shipment_id'];

        if (!isset($evaluatedShipments[$shipmentId])) {
            $timeStart = microtime(true);
            $shipmentResult = $this->config->evalService->getShipmentToEvaluate($shipmentId, true);
            $timeEnd = microtime(true);
            $executionTime = ($timeEnd - $timeStart) / 60;
            $evaluatedShipments[$shipmentId] = [
                'shipmentResult' => $shipmentResult,
                'executionTime' => $executionTime,
            ];
        } else {
            $shipmentResult = $evaluatedShipments[$shipmentId]['shipmentResult'];
            $executionTime = $evaluatedShipments[$shipmentId]['executionTime'];
        }

        $link = '/admin/evaluate/shipment/sid/' . base64_encode($shipmentResult[0]['shipment_id']);
        $this->db->insert('notify', [
            'title' => 'Shipment Evaluated',
            'description' => 'Shipment ' . $shipmentResult[0]['shipment_code'] . ' has been evaluated in ' . round($executionTime, 2) . ' mins',
            'link' => $link,
        ]);

        if (
            isset($this->config->jobCompletionAlertStatus)
            && $this->config->jobCompletionAlertStatus == 'yes'
            && isset($this->config->jobCompletionAlertMails)
            && !empty($this->config->jobCompletionAlertMails)
        ) {
            $emailSubject = 'ePT | Shipment Evaluated';
            $emailContent = Application_Service_EmailLayout::notice(null, [
                'Shipment <b>' . Application_Service_EmailLayout::e($shipmentResult[0]['shipment_code']) . '</b> has been evaluated.',
            ], $link, 'Open evaluation');
            $this->config->commonService->insertTempMail($this->config->jobCompletionAlertMails, null, null, $emailSubject, $emailContent);
        }
    }

    /**
     * Create this run's folder and delete what earlier runs of the shipment
     * left behind. The caller holds the shipment's lock, so no run is writing.
     */
    private function prepareRunFolder(array $evalRow): void
    {
        if ($this->opts->isCli) {
            Pt_Commons_MiscUtility::console()->writeln('');
            Pt_Commons_MiscUtility::console()->writeln("<info>Processing shipment:</info> <comment>{$evalRow['shipment_code']}</comment> (ID: {$evalRow['shipment_id']})");
        }

        $shipmentId = (int) $evalRow['shipment_id'];
        $this->runPath = Pt_Reports_OutputFolder::runPath(
            $shipmentId,
            !empty($evalRow['id'])
                ? Pt_Reports_OutputFolder::queuedRunName((int) $evalRow['id'], $evalRow['requested_on'] ?? null)
                : Pt_Reports_OutputFolder::manualRunName()
        );
        $shipmentFolder = $this->runPath . DIRECTORY_SEPARATOR . $evalRow['shipment_code'];
        if (!is_dir($shipmentFolder) && !mkdir($shipmentFolder, 0777, true) && !is_dir($shipmentFolder)) {
            throw new RuntimeException("Could not create the run folder {$shipmentFolder}.");
        }

        // -s regenerates only the summary and -p only the participant reports. The
        // run starts from a copy of the live reports of the other kind, so they are
        // still there when it goes live. A participant report is <...>-<map_id>.pdf.
        if ($this->opts->skipParticipantReports || $this->opts->skipSummaryReport) {
            $live = $this->config->reportsPath . DIRECTORY_SEPARATOR . $evalRow['shipment_code'];
            foreach (glob($live . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                $isParticipantReport = preg_match('/-\d+\.pdf$/', basename($file)) === 1;
                if ($isParticipantReport !== $this->opts->skipParticipantReports) {
                    continue;
                }
                if (is_file($file) && !copy($file, $shipmentFolder . DIRECTORY_SEPARATOR . basename($file))) {
                    throw new RuntimeException('Could not copy ' . basename($file) . ' into the run folder.');
                }
            }
        }
    }

    private function isShipmentCancelled(int $shipmentId): bool
    {
        return !empty($this->db->fetchOne(
            $this->db->select()->from('shipment', ['cancelled_at'])->where('shipment_id = ?', $shipmentId)
        ));
    }

    /** Delete the current run's folder, if this process is the run's main process. */
    private function removeRunFolder(bool $leavePublishing = false): void
    {
        if ($leavePublishing && $this->runPath !== null && Pt_Reports_OutputFolder::isPublishing($this->runPath)) {
            $this->runPath = null;

            return;
        }
        if ($this->runPath !== null && !$this->opts->isSubProcess) {
            try {
                Pt_Reports_OutputFolder::removeRun($this->runPath, $this->db);
            } catch (Throwable $e) {
                // The run folder stays. reset-stale-jobs.php retries it.
                self::error('Could not clean up the report run ' . basename($this->runPath) . ': ' . $e->getMessage(), $this->opts->isCli);
            }
        }
        $this->runPath = null;
    }

    /**
     * Replace the live reports with this run's. Until finishRun(), the run
     * folder keeps the old reports, and removeRunFolder() puts them back.
     */
    private function publishRun(array $evalRow): void
    {
        if ($this->runPath !== null) {
            Pt_Reports_OutputFolder::publish($this->runPath, $evalRow['shipment_code']);
        }
    }

    /**
     * The run's result is recorded: match each lab's report_generated to the
     * live reports, then drop the old reports. If that fails, or the process
     * dies before it ends, the run folder keeps its marker and
     * reset-stale-jobs.php does both. The run is complete either way.
     */
    private function finishRun(array $evalRow): void
    {
        try {
            Pt_Reports_OutputFolder::syncReportFlags($this->db, (int) $evalRow['shipment_id']);
            if ($this->runPath !== null) {
                Pt_Reports_OutputFolder::finishPublish($this->runPath);
            }
        } catch (Throwable $e) {
            self::error("Could not finish the report run of shipment {$evalRow['shipment_code']}. reset-stale-jobs.php finishes it: " . $e->getMessage(), $this->opts->isCli);
        }
        $this->runPath = null;
    }

    /** The folder this run writes reports into: <run folder>/<code>. */
    private function outputRoot(): string
    {
        return $this->runPath ?? $this->config->reportsPath;
    }

    /**
     * Update queue status for a shipment.
     */
    private function updateQueueStatus(array $evalRow, string $phase): void
    {
        $reportTypeStatus = 'generating';
        if ($evalRow['report_type'] == 'generateReport') {
            $reportTypeStatus = 'generating';
        } elseif ($evalRow['report_type'] == 'finalized') {
            $reportTypeStatus = 'finalizing';
        }

        // The claim in setupShipment() started the row. This only refreshes it,
        // and never brings back a row an admin has cancelled since.
        if (!empty($evalRow['id'])) {
            $this->db->update('queue_report_generation', [
                'status' => $reportTypeStatus,
                'last_updated_on' => new Zend_Db_Expr('now()'),
            ], ['id = ?' => (int) $evalRow['id'], "status IN ('generating', 'finalizing')"]);
        }

        // Update shipment status to processing, only while the run is still this
        // process's own. An admin who stopped it since the claim has already set
        // the shipment's resting state, and that must not turn back to 'processing'.
        if (!empty($evalRow['shipment_id'])) {
            $where = ['shipment_id = ?' => (int) $evalRow['shipment_id']];
            if (!empty($evalRow['id'])) {
                $where[] = $this->db->quoteInto(
                    "EXISTS (SELECT 1 FROM queue_report_generation q WHERE q.id = ? AND q.status IN ('generating', 'finalizing'))",
                    (int) $evalRow['id']
                );
            }
            $this->db->update('shipment', [
                'status' => 'processing',
                'updated_on_admin' => new Zend_Db_Expr('now()'),
            ], $where);
        }
    }

    /**
     * Create ZIP archive of generated reports.
     */
    private function createZipArchive(array $evalRow): void
    {
        if ($this->opts->isCli) {
            Pt_Commons_MiscUtility::console()->writeln('  Creating ZIP archive...');
        }

        $shipmentCodePath = $this->outputRoot() . DIRECTORY_SEPARATOR . $evalRow['shipment_code'];
        // A run without its ZIP fails, so the live reports keep theirs.
        if ($this->config->generalModel->zipFolder($shipmentCodePath, $shipmentCodePath . '.zip') !== true || !is_file($shipmentCodePath . '.zip')) {
            throw new RuntimeException("Could not create the ZIP of the reports of {$evalRow['shipment_code']}.");
        }

        if ($this->opts->isCli) {
            Pt_Commons_MiscUtility::console()->writeln("  <fg=green>✓</> ZIP created: <comment>{$evalRow['shipment_code']}.zip</comment>");
        }
    }

    /**
     * Complete shipment processing - update status, send notifications.
     */
    private function completeShipmentProcessing(array $evalRow, array $totParticipantsRes): void
    {
        $feedbackExpiryDate = null;
        $reportCompletedStatus = 'evaluated';
        // Each link opens the page where these reports are downloaded.
        $link = '/reports/generate-reports/shipment/sid/' . base64_encode($evalRow['shipment_id']);

        if ($evalRow['report_type'] == 'generateReport') {
            $reportCompletedStatus = 'reports generated';
        } elseif ($evalRow['report_type'] == 'finalized') {
            $reportCompletedStatus = 'finalized';
            $link = '/reports/finalize/view-finalized-shipment/sid/' . base64_encode($evalRow['shipment_id']);
            $feedbackExpiryDate = date('Y-m-d', strtotime('+' . Application_Service_FeedBack::openForDays($evalRow['shipment_id']) . ' days'));
        }

        // Update queue record. Keep processing_started_at (the real run start) and stamp
        // completed_at so the job-tracking page can show start, end and duration.
        $update = [
            'status' => $reportCompletedStatus,
            'last_updated_on' => new Zend_Db_Expr('now()'),
            'completed_at' => new Zend_Db_Expr('now()'),
            'last_heartbeat' => null,
            'previous_status' => null,
        ];
        if ($evalRow['report_type'] == 'finalized' && $evalRow['date_finalised'] == '') {
            $update['date_finalised'] = new Zend_Db_Expr('now()');
        }

        $feedbackExpiryDate = (isset($this->config->feedbackOption) && !empty($this->config->feedbackOption) && $this->config->feedbackOption == 'yes') ? $feedbackExpiryDate : null;

        // From here on, a run that dies is repaired by reset-stale-jobs.php
        // (Pt_Reports_OutputFolder::recoverInterruptedPublishes()). It puts
        // the old reports back unless the shipment update below went through.
        if ($this->runPath !== null) {
            Pt_Reports_OutputFolder::beginPublish($this->db, $this->runPath, $evalRow['shipment_code'], $reportCompletedStatus);
        }

        // Close the queue row first, and only while the run is still this
        // process's own. An admin can cancel or re-queue it until this moment.
        // If that happened, the shipment already has its status from the
        // cancel, so nothing below may overwrite it. A row reset-stale-jobs.php
        // marked 'failed' while this run was still going gets the real result.
        if (!empty($evalRow['id'])) {
            $stillOurs = $this->db->update('queue_report_generation', $update, [
                'id = ?' => $evalRow['id'],
                "status IN ('generating', 'finalizing', 'failed')",
            ]);
            if ($stillOurs === 0) {
                throw new RunCancelledException("An admin cancelled the report job for shipment {$evalRow['shipment_code']} before it completed.");
            }
        }

        // The run is closed, so no Stop can act on it any more. Only now do its
        // reports replace the live ones. If that or recording the result fails,
        // the old reports go back live (removeRunFolder()), the queue row goes back
        // to 'failed', and the main loop's failure handler sets the shipment's
        // resting state. If the process dies here, reset-stale-jobs.php does the
        // same.
        $reopenAsFailed = function () use ($evalRow, $reportCompletedStatus): void {
            if (!empty($evalRow['id'])) {
                $this->db->update('queue_report_generation', [
                    'status' => 'failed',
                    'last_updated_on' => new Zend_Db_Expr('now()'),
                ], ['id = ?' => $evalRow['id'], 'status = ?' => $reportCompletedStatus]);
            }
        };
        try {
            $this->publishRun($evalRow);
        } catch (Throwable $publishError) {
            $reopenAsFailed();
            throw $publishError;
        }

        // Cancelling a shipment deletes its queue rows and its live reports. A
        // cancel that came after the row was closed, but before the reports went
        // live, would leave this run's reports on a cancelled shipment. Take them
        // down again. A cancel that comes later deletes them itself.
        if ($this->isShipmentCancelled((int) $evalRow['shipment_id'])) {
            if ($this->runPath !== null) {
                Pt_Reports_OutputFolder::removeTree($this->runPath);
                $this->runPath = null;
            }
            Pt_Reports_OutputFolder::removeTree($this->config->reportsPath . DIRECTORY_SEPARATOR . $evalRow['shipment_code']);
            Pt_Reports_OutputFolder::removeTree($this->config->reportsPath . DIRECTORY_SEPARATOR . $evalRow['shipment_code'] . '.zip');
            Pt_Reports_OutputFolder::syncReportFlags($this->db, (int) $evalRow['shipment_id']);
            throw new RunCancelledException("Shipment {$evalRow['shipment_code']} was cancelled before its reports went live.");
        }

        // Update shipment status and milestone timestamps
        $shipmentUpdate = [
            'status' => $reportCompletedStatus,
            'feedback_expiry_date' => $feedbackExpiryDate,
            'report_in_queue' => 'no',
            'updated_by_admin' => (int) $evalRow['requested_by'],
            'updated_on_admin' => new Zend_Db_Expr('now()'),
            'previous_status' => null,
            'processing_started_at' => null,
            'last_heartbeat' => null,
        ];

        // Set milestone timestamps based on report type
        if ($evalRow['report_type'] == 'generateReport') {
            $shipmentUpdate['reports_generated_at'] = new Zend_Db_Expr('now()');
        } elseif ($evalRow['report_type'] == 'finalized') {
            $shipmentUpdate['finalized_at'] = new Zend_Db_Expr('now()');
        }

        // A shipment cancelled since the check above keeps its cancelled state.
        // Once this update goes through, the run is complete: a process that
        // dies before finishRun() keeps its new reports live.
        try {
            $this->db->update('shipment', $shipmentUpdate, ['shipment_id = ?' => $evalRow['shipment_id'], 'cancelled_at IS NULL']);
        } catch (Throwable $recordError) {
            $reopenAsFailed();
            throw $recordError;
        }
        $this->finishRun($evalRow);

        // Send completion alert email
        if (
            isset($this->config->jobCompletionAlertStatus)
            && $this->config->jobCompletionAlertStatus == 'yes'
            && isset($this->config->jobCompletionAlertMails)
            && !empty($this->config->jobCompletionAlertMails)
        ) {
            $emailSubject = 'ePT | Reports for ' . $evalRow['shipment_code'];
            $emailContent = Application_Service_EmailLayout::notice(null, [
                'Reports for shipment <b>' . Application_Service_EmailLayout::e($evalRow['shipment_code']) . '</b> have been generated.',
            ], $link, 'Open reports');
            $this->config->commonService->insertTempMail($this->config->jobCompletionAlertMails, null, null, $emailSubject, $emailContent);
        }

        // Log the finished run. It runs from CLI, so there is no admin session.
        // Attribute the action to whoever initiated the job.
        if (!empty($evalRow['id']) && in_array($reportCompletedStatus, ['finalized', 'reports generated'], true)) {
            $this->auditCompletedRun($evalRow, $totParticipantsRes, $reportCompletedStatus === 'finalized');
        }

        // Send admin reminder email
        if ($this->config->enabledAdminEmailReminder == 'yes' && !empty($evalRow['initated_by'])) {
            $adminDetails = $this->config->adminService->getSystemAdminDetails($evalRow['initated_by']);
            if (isset($adminDetails) && !empty($adminDetails) && $adminDetails['primary_email'] != '') {
                $subject = 'Shipment report for ' . $evalRow['shipment_code'] . ' has been generated';
                $message = Application_Service_EmailLayout::notice($adminDetails['first_name'], [
                    'Reports for shipment <b>' . Application_Service_EmailLayout::e($evalRow['shipment_code']) . '</b> have been generated.',
                ], $link, 'Open reports');

                $this->config->commonService->insertTempMail($adminDetails['primary_email'], null, null, $subject, $message, 'ePT System', 'ePT System Admin');
            }
        }

        // Add notification
        if ($evalRow['report_type'] == 'finalized') {
            $notifyTitle = 'Shipment Finalized';
            $notifyText = 'Shipment ' . $evalRow['shipment_code'] . ' has been finalized and its final reports are ready for download';
        } else {
            $notifyTitle = 'Reports Generated';
            $notifyText = 'Reports for Shipment ' . $evalRow['shipment_code'] . ' are ready for download';
        }
        $this->db->insert('notify', ['title' => $notifyTitle, 'description' => $notifyText, 'link' => $link]);

        // Send participant notification emails
        $this->sendParticipantNotificationEmails($evalRow);
    }

    /** The admin who asked for a report run, as an audit log actor. */
    private function auditActor(array $evalRow): ?array
    {
        $initiatedBy = !empty($evalRow['initated_by']) ? $evalRow['initated_by'] : ($evalRow['requested_by'] ?? null);
        if (empty($initiatedBy)) {
            return null;
        }
        $adminDetails = $this->config->adminService->getSystemAdminDetails($initiatedBy);
        return !empty($adminDetails['primary_email'])
            ? ['email' => $adminDetails['primary_email'], 'role' => 'admin']
            : null;
    }

    /**
     * Log a finished report run. Finalizing is flagged because it publishes
     * results to participants.
     *
     * @param array<string, mixed>|null $counts participant counts for the shipment
     */
    private function auditCompletedRun(array $evalRow, ?array $counts, bool $finalized): void
    {
        try {
            $code = (string) $evalRow['shipment_code'];
            $extra = [
                'entity' => ['type' => 'shipment', 'id' => (int) $evalRow['shipment_id'], 'label' => $code],
                'facts' => [
                    'Participants' => (int) ($counts['participant_count'] ?? 0),
                    'Individual reports' => (int) ($counts['reported_count'] ?? 0),
                ],
            ];
            if ($finalized) {
                $extra['important'] = true;
                $extra['reason'] = 'Finalizing publishes results to participants';
            }
            (new Application_Model_DbTable_AuditLog())->addNewAuditLog(
                ($finalized ? 'Finalized shipment - ' : 'Generated reports for shipment - ') . $code,
                'shipment',
                $this->auditActor($evalRow),
                $extra
            );
        } catch (Throwable $e) {
            self::error('Could not write the audit log for shipment ' . ($evalRow['shipment_code'] ?? '') . ': ' . $e->getMessage(), $this->opts->isCli);
        }
    }

    /**
     * Send notification emails to data managers about reports.
     */
    private function sendParticipantNotificationEmails(array $evalRow): void
    {
        $notParticipatedMailContent = $this->config->commonService->getEmailTemplate('not_participant_report_mail');

        $subQuery = $this->db->select()
            ->from(['s' => 'shipment'], ['shipment_code', 'scheme_type'])
            ->join(['spm' => 'shipment_participant_map'], 'spm.shipment_id=s.shipment_id', ['map_id'])
            ->join(['pmm' => 'participant_manager_map'], 'pmm.participant_id=spm.participant_id', ['dm_id'])
            ->join(['p' => 'participant'], 'p.participant_id=pmm.participant_id', ['participantName' => new Zend_Db_Expr("GROUP_CONCAT(DISTINCT p.first_name,\" \",p.last_name ORDER BY p.first_name SEPARATOR ', ')")])
            ->join(['dm' => 'data_manager'], 'pmm.dm_id=dm.dm_id', ['primary_email'])
            ->where('s.shipment_id=?', $evalRow['shipment_id'])
            ->group('dm.dm_id');

        $subResult = $this->db->fetchAll($subQuery);

        foreach ($subResult as $row) {
            $search = ['##NAME##', '##SHIPCODE##', '##SHIPTYPE##', '##SURVEYCODE##', '##SURVEYDATE##'];
            $replace = [$row['participantName'], $row['shipment_code'], $row['scheme_type'], '', ''];
            $content = !empty($notParticipatedMailContent['mail_content']) ? $notParticipatedMailContent['mail_content'] : null;
            $message = !empty($content) ? str_replace($search, $replace, $content) : null;
            $subject = !empty($notParticipatedMailContent['mail_subject']) ? $notParticipatedMailContent['mail_subject'] : '';
            $fromEmail = !empty($notParticipatedMailContent['mail_from']) ? $notParticipatedMailContent['mail_from'] : null;
            $fromFullName = !empty($notParticipatedMailContent['from_name']) ? $notParticipatedMailContent['from_name'] : null;
            $toEmail = !empty($row['primary_email']) ? $row['primary_email'] : null;
            $cc = !empty($notParticipatedMailContent['mail_cc']) ? $notParticipatedMailContent['mail_cc'] : null;
            $bcc = !empty($notParticipatedMailContent['mail_bcc']) ? $notParticipatedMailContent['mail_bcc'] : null;

            if ($toEmail != null && $fromEmail != null && $subject != null && $message != null) {
                $this->config->commonService->insertTempMail($toEmail, $cc, $bcc, $subject, $message, $fromEmail, $fromFullName);
            }
        }
    }

    /**
     * Get count of PDFs generated for a shipment.
     */
    private function getPdfCount(string $shipmentCode): int
    {
        return count(glob($this->outputRoot() . DIRECTORY_SEPARATOR . $shipmentCode . DIRECTORY_SEPARATOR . '*.pdf'));
    }

    /**
     * Start progress bar for participant report generation.
     */
    private function startParticipantProgressBar(int $reportedCount)
    {
        if (!$this->opts->isCli) {
            return null;
        }

        // Skip progress bar in debug mode so logs are visible
        if ($this->opts->debug) {
            self::log("  Generating participant reports ({$reportedCount} participants)...", $this->opts->isCli);
            return null;
        }

        return Pt_Commons_MiscUtility::spinnerStart($reportedCount, "  Participant reports ({$reportedCount} participants)...", '█', '░', '█', 'cyan', true);
    }
}

// =============================================================================
// MAIN ENTRY POINT
// =============================================================================

try {
    $cliOpts = ReportJobOptions::parseCliOptions();
    $currentConfig = ReportConfig::load();
    $reportGenerator = new ReportGenerator($currentConfig, $cliOpts);

    // Register for signal handler cleanup
    $GLOBALS['_reportGenerator'] = $reportGenerator;

    // -------------------------------------------------------------------------
    // SUBPROCESS MODE (internal - for parallel participant report generation)
    // -------------------------------------------------------------------------
    // When --procs > 1, participantReports() spawns subprocesses to generate
    // PDFs in parallel. Each subprocess handles a chunk of participants.
    //
    if ($cliOpts->isSubProcess) {
        Pt_Reports_ChartService::initialize();
        try {
            $reportGenerator->runAsSubProcess();
        } catch (Throwable $workerError) {
            // Exit non-zero so the parent sees the failure. Falling through to the
            // script-level catch only logged it and ended with exit code 0, so a
            // worker that stopped halfway counted as a success.
            ReportGenerator::error("Worker failed: {$workerError->getFile()}:{$workerError->getLine()} : {$workerError->getMessage()}", $cliOpts->isCli);
            Pt_Reports_ChartService::shutdown();
            exit(1);
        }
        exit(0);
    }

    // -------------------------------------------------------------------------
    // MAIN PROCESS
    // -------------------------------------------------------------------------
    // Fetches shipments from queue (or single shipment via --shipment flag)
    // and runs the 4-step report generation process for each.
    //
    // Initialize chart service (uses Node.js/skia-canvas if available, else JPGraph)
    Pt_Reports_ChartService::initialize();
    ReportGenerator::log('Chart renderer: ' . Pt_Reports_ChartService::getActiveRenderer(), $cliOpts->isCli);

    // A terminal run of one shipment must not run alongside a queued or running
    // evaluation or report job for it. --force overrides, as it does for the lock.
    if ($cliOpts->isManualShipmentMode() && !$cliOpts->force) {
        $activeJob = Application_Service_Evaluation::activeShipmentJob((int) $cliOpts->shipmentId);
        if ($activeJob !== null) {
            $what = $activeJob['kind'] === 'evaluation' ? 'An evaluation' : 'A report job (' . $activeJob['reportType'] . ')';
            ReportGenerator::error("{$what} is {$activeJob['state']} for shipment {$cliOpts->shipmentId}. Wait for it to finish, cancel it, or run again with --force.", $cliOpts->isCli);
            Pt_Reports_ChartService::shutdown();
            exit(1);
        }
    }

    $shipments = $reportGenerator->getShipmentsToProcess();
    if (empty($shipments)) {
        Pt_Reports_ChartService::shutdown();
        exit(0);
    }

    if ($cliOpts->isCli) {
        Pt_Commons_MiscUtility::console()->writeln(
            "<info>Report Generation</info> Using up to <comment>{$cliOpts->procs}</comment> parallel processes"
        );
    }

    foreach ($shipments as $shipment) {
        // Isolate each shipment: a failure in one must neither abort the rest of the
        // batch nor leave its queue row stuck in 'generating'. On error we record the
        // reason so the UI can surface it, then continue with the next shipment.
        try {
            if (!$reportGenerator->setupShipment($shipment)) {
                continue;                                        // Couldn't lock it (another worker owns it) — not a failure
            }
            $reportGenerator->participantReports();              // Generate individual PDFs (uses subprocesses when --procs > 1)
            $reportGenerator->summaryReport();                   // Generate summary PDF (single-threaded, one per shipment)
            $reportGenerator->completeShipmentReports();         // ZIP, notifications, release lock
        } catch (RunCancelledException $cancelled) {
            ReportGenerator::warn($cancelled->getMessage() . ' This process stopped without changing any status.', $cliOpts->isCli);
            $reportGenerator->abandonCancelledRun();
        } catch (Throwable $shipmentError) {
            ReportGenerator::error("{$shipmentError->getFile()}:{$shipmentError->getLine()} : {$shipmentError->getMessage()}", $cliOpts->isCli);
            ReportGenerator::log("<fg=gray>{$shipmentError->getTraceAsString()}</>", $cliOpts->isCli);
            $reportGenerator->markShipmentFailed($shipment, $shipmentError);
        }
    }
} catch (Throwable $e) {
    $isCli = php_sapi_name() === 'cli';
    ReportGenerator::error("{$e->getFile()}:{$e->getLine()} : {$e->getMessage()}", $isCli);
    ReportGenerator::log("<fg=gray>{$e->getTraceAsString()}</>", $isCli);
    // Exit non-zero (below, after cleanup). A worker that failed while starting
    // up, before its own handler, used to end here with exit code 0, so the parent
    // took its missing share of reports for a success.
    $scriptFailed = true;
} finally {
    Pt_Reports_ChartService::shutdown();
    // Always release lock, even on exception
    if (isset($reportGenerator)) {
        unset($reportGenerator);
    }
    $GLOBALS['_reportGenerator'] = null;
}

if (!empty($scriptFailed)) {
    exit(1);
}
