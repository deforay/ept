<?php

declare(strict_types=1);

/**
 * Where report runs write, and how a finished run replaces the live reports.
 *
 * The live reports of a shipment are downloads/reports/<code>/ and
 * downloads/reports/<code>.zip. A run writes into its own folder,
 * downloads/reports/.in-progress/<shipment id>-<run>/, and replaces the live
 * reports only when it completes. A run that fails, is stopped or is killed
 * leaves the live reports as they were.
 *
 * shipment_participant_map.report_generated follows the live folder: it is
 * 'yes' for each lab with a report in it. syncReportFlags() sets it whenever
 * the live folder changes.
 */
class Pt_Reports_OutputFolder
{
    /** The folder under downloads/reports that holds the runs in progress. */
    public const IN_PROGRESS = '.in-progress';

    public static function reportsPath(): string
    {
        return DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports';
    }

    /**
     * The file a run folder holds from beginPublish() until finishPublish().
     * It names the shipment code, and the status and time the run records
     * when it completes.
     */
    private const PUBLISHING_MARKER = '.publishing';

    /**
     * Where publish() keeps the old reports inside the run folder. A shipment
     * code may not start with a dot, so it never matches this name.
     */
    private const REPLACED = '.replaced';

    /**
     * The shipment column the run's final update stamps, by the status it
     * records. Only that update sets these columns, so they stay evidence of
     * the run when a later step changes the shipment's status.
     */
    private const RECORDED_AT = [
        'reports generated' => 'reports_generated_at',
        'finalized' => 'finalized_at',
    ];

    /**
     * The run name of a queued job: its queue row and when it was requested. A
     * shipment reuses one queue row per report type, and a re-queue changes
     * requested_on, so each queued run gets its own folder.
     */
    public static function queuedRunName(int $queueId, ?string $requestedOn): string
    {
        $time = strtotime((string) $requestedOn);

        return 'q' . $queueId . '-' . ($time !== false ? date('YmdHis', $time) : '0');
    }

    /** The run name of a run started from the command line, unique to this process. */
    public static function manualRunName(): string
    {
        return 'manual-' . date('YmdHis') . '-' . getmypid();
    }

    /** The folder one run writes into. Its shipment folder is <run folder>/<code>/. */
    public static function runPath(int $shipmentId, string $run): string
    {
        $run = preg_replace('/[^A-Za-z0-9_-]/', '', $run) ?: 'run';

        return self::reportsPath() . DIRECTORY_SEPARATOR . self::IN_PROGRESS . DIRECTORY_SEPARATOR . $shipmentId . '-' . $run;
    }

    /**
     * Every run folder of a shipment, finished or not.
     *
     * @return list<string>
     */
    public static function runPaths(int $shipmentId): array
    {
        $pattern = self::reportsPath() . DIRECTORY_SEPARATOR . self::IN_PROGRESS . DIRECTORY_SEPARATOR . $shipmentId . '-*';

        return array_values(array_filter(glob($pattern, GLOB_ONLYDIR) ?: [], 'is_dir'));
    }

    /**
     * Deletes the run folders a shipment's earlier runs left behind. Call it
     * only while holding the shipment's report lock, so no run is writing.
     */
    /**
     * @throws RuntimeException when a run's old reports could not go back
     *                          live. Its folder stays, so nothing may publish
     *                          over it.
     */
    public static function removeRuns(int $shipmentId, ?Zend_Db_Adapter_Abstract $db = null): void
    {
        foreach (self::runPaths($shipmentId) as $path) {
            self::removeRun($path, $db);
        }
    }

    /**
     * Deletes a run folder. If the run stopped between beginPublish() and
     * finishPublish(), the live reports first go back to match the database:
     *
     * - If the shipment records the run as complete, the new reports stay live.
     * - Otherwise the old reports go back live.
     *
     * With $db, a cancelled shipment then keeps no reports, and each lab's
     * report_generated follows the live reports. Without $db, the old reports
     * always go back live.
     *
     * @throws RuntimeException when the old reports could not go back live.
     *                          The run folder and its marker stay, for a retry.
     */
    public static function removeRun(string $runPath, ?Zend_Db_Adapter_Abstract $db = null): void
    {
        $marker = self::readMarker($runPath);
        if ($marker !== null) {
            if ($db !== null) {
                self::settleRun($db, $runPath, $marker);
            } else {
                self::recoverPublishOrThrow($runPath, $marker['code']);
            }
        }
        self::removeTree($runPath);
    }

    /**
     * Makes the live reports of a run that stopped while publishing match the
     * database. It leaves the run folder, so a failure can be retried.
     *
     * - If the shipment records the run as complete, the new reports stay live.
     * - Otherwise the old reports go back live.
     * - A cancelled shipment keeps no reports.
     * - Each lab's report_generated then follows the live reports.
     *
     * @param array{code:string,status:?string,since:?string} $marker
     *
     * @return bool whether the shipment records the run as complete
     */
    private static function settleRun(Zend_Db_Adapter_Abstract $db, string $runPath, array $marker): bool
    {
        $shipmentId = (int) strtok(basename($runPath), '-');
        $recorded = self::isRecorded($db, $runPath, $marker);
        if (!$recorded) {
            self::recoverPublishOrThrow($runPath, $marker['code']);
        }
        $shipment = $db->fetchRow($db->select()->from('shipment', ['shipment_code', 'cancelled_at'])->where('shipment_id = ?', $shipmentId));
        if (!empty($shipment['cancelled_at']) && !empty($shipment['shipment_code'])) {
            $live = self::reportsPath() . DIRECTORY_SEPARATOR . $shipment['shipment_code'];
            self::removeTree($live);
            self::removeTree($live . '.zip');
        }
        self::syncReportFlags($db, $shipmentId);

        return $recorded;
    }

    /** Whether a run folder is between beginPublish() and finishPublish(). */
    public static function isPublishing(string $runPath): bool
    {
        return self::readMarker($runPath) !== null;
    }

    /**
     * Starts publishing a run, before the run closes its queue row. From here
     * until finishPublish(), a run that dies is repaired by
     * recoverInterruptedPublishes(). $completedStatus is the status the run
     * sets on the shipment when it records its result.
     *
     * The marker's time must come after the time an earlier run recorded, or
     * isRecorded() would take that run's stamp for this one's. The database
     * keeps whole seconds, so this waits for the next second when needed.
     */
    public static function beginPublish(Zend_Db_Adapter_Abstract $db, string $runPath, string $shipmentCode, string $completedStatus): void
    {
        $column = self::RECORDED_AT[$completedStatus] ?? null;
        $shipmentId = (int) strtok(basename($runPath), '-');
        $since = (string) $db->fetchOne('SELECT NOW()');
        for ($wait = 0; $column !== null && $wait < 3; $wait++) {
            $last = (string) $db->fetchOne($db->select()->from('shipment', [$column])->where('shipment_id = ?', $shipmentId));
            if ($last === '' || $last < $since) {
                break;
            }
            if ($wait === 2) {
                throw new RuntimeException("Could not start publishing the reports of {$shipmentCode}: the shipment records a later run.");
            }
            sleep(1);
            $since = (string) $db->fetchOne('SELECT NOW()');
        }
        $marker = json_encode([
            'code' => $shipmentCode,
            'status' => $completedStatus,
            'since' => $since,
        ]);
        if ($marker === false || @file_put_contents($runPath . DIRECTORY_SEPARATOR . self::PUBLISHING_MARKER, $marker) === false) {
            throw new RuntimeException("Could not start publishing the reports of {$shipmentCode}.");
        }
    }

    /**
     * The marker of a run folder, or null when it has none. A marker that
     * publish() wrote alone holds only the code.
     *
     * @return array{code:string,status:?string,since:?string}|null
     */
    private static function readMarker(string $runPath): ?array
    {
        $file = $runPath . DIRECTORY_SEPARATOR . self::PUBLISHING_MARKER;
        if (!is_file($file)) {
            return null;
        }
        $text = trim((string) @file_get_contents($file));
        $data = json_decode($text, true);
        $marker = is_array($data)
            ? ['code' => (string) ($data['code'] ?? ''), 'status' => isset($data['status']) ? (string) $data['status'] : null, 'since' => isset($data['since']) ? (string) $data['since'] : null]
            : ['code' => $text, 'status' => null, 'since' => null];

        return self::isPublishableCode($marker['code']) ? $marker : null;
    }

    /**
     * Whether a shipment code can name a live reports folder: one plain name,
     * not starting with a dot. A dot name is hidden, and could match
     * .in-progress or a run's own files.
     */
    private static function isPublishableCode(string $code): bool
    {
        return $code !== '' && basename($code) === $code && !str_starts_with($code, '.');
    }

    /**
     * Whether the shipment records the run of $runPath as complete: the run's
     * final update stamped its column with a time after the marker.
     *
     * @param array{code:string,status:?string,since:?string} $marker
     */
    private static function isRecorded(Zend_Db_Adapter_Abstract $db, string $runPath, array $marker): bool
    {
        $column = self::RECORDED_AT[$marker['status'] ?? ''] ?? null;
        $shipmentId = (int) strtok(basename($runPath), '-');
        if ($column === null || $marker['since'] === null || $shipmentId <= 0) {
            return false;
        }

        return (bool) $db->fetchOne(
            $db->select()->from('shipment', [new Zend_Db_Expr('1')])
                ->where('shipment_id = ?', $shipmentId)
                ->where("{$column} >= ?", $marker['since'])
        );
    }

    /** Whether $path is inside the in-progress folder. Workers check the folder they are given. */
    public static function isRunPath(string $path): bool
    {
        $root = realpath(self::reportsPath() . DIRECTORY_SEPARATOR . self::IN_PROGRESS);
        $real = realpath($path);

        return $root !== false && $real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * Replaces the live reports of a shipment with the ones a run wrote.
     *
     * The live folder and ZIP move into the run folder first, then the new
     * ones move into place. If a move fails, the old reports move back and
     * the method throws, so the live reports are either all old or all new.
     *
     * The old reports stay in the run folder, with the marker, until the run
     * calls finishPublish() after recording its result. If the run dies
     * before that, removeRun() puts the old reports back, unless the
     * database already records the run as complete.
     */
    public static function publish(string $runPath, string $shipmentCode): void
    {
        $reportsPath = self::reportsPath();
        $live = $reportsPath . DIRECTORY_SEPARATOR . $shipmentCode;
        $liveZip = $live . '.zip';
        $new = $runPath . DIRECTORY_SEPARATOR . $shipmentCode;
        $newZip = $new . '.zip';
        $old = $runPath . DIRECTORY_SEPARATOR . self::REPLACED;
        $oldZip = $old . '.zip';

        if (!self::isPublishableCode($shipmentCode)) {
            throw new RuntimeException("The reports of shipment {$shipmentCode} cannot be published: a shipment code may not start with a dot.");
        }
        if (!is_dir($new)) {
            throw new RuntimeException("The run wrote no reports folder for {$shipmentCode}.");
        }
        // If the process dies during the moves below, removeRun() finds the
        // marker and undoes the swap. A run writes it with beginPublish().
        if (!is_file($runPath . DIRECTORY_SEPARATOR . self::PUBLISHING_MARKER) && @file_put_contents($runPath . DIRECTORY_SEPARATOR . self::PUBLISHING_MARKER, $shipmentCode) === false) {
            throw new RuntimeException("Could not start publishing the reports of {$shipmentCode}.");
        }

        $movedOld = is_dir($live) && self::move($live, $old);
        $movedOldZip = is_file($liveZip) && self::move($liveZip, $oldZip);
        if ((is_dir($live) && !$movedOld) || (is_file($liveZip) && !$movedOldZip)) {
            self::restore($movedOld, $old, $live, $movedOldZip, $oldZip, $liveZip);
            throw new RuntimeException("Could not move the current reports of {$shipmentCode} aside.");
        }

        $movedNew = self::move($new, $live);
        $movedNewZip = $movedNew && (!is_file($newZip) || self::move($newZip, $liveZip));
        if (!$movedNewZip) {
            // Undo whatever moved, so the old reports are live again.
            if ($movedNew) {
                self::move($live, $new);
            }
            self::restore($movedOld, $old, $live, $movedOldZip, $oldZip, $liveZip);
            throw new RuntimeException("Could not put the new reports of {$shipmentCode} in place.");
        }
    }

    /** Ends a publish(): the old reports and the marker go with the run folder. */
    public static function finishPublish(string $runPath): void
    {
        @unlink($runPath . DIRECTORY_SEPARATOR . self::PUBLISHING_MARKER);
        self::removeTree($runPath);
    }

    /** The lock file a report run holds on its shipment for as long as it runs. */
    public static function shipmentLockPath(int $shipmentId): string
    {
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . "ept-generate-shipment-reports-{$shipmentId}.lock";
    }

    /**
     * Runs $fn while holding the shipment's report lock, if no run holds it.
     * Returns false without running $fn when a run holds it.
     */
    private static function whileNoRunHolds(int $shipmentId, callable $fn): bool
    {
        $handle = @fopen(self::shipmentLockPath($shipmentId), 'c');
        if (!is_resource($handle)) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $fn();
            flock($handle, LOCK_UN);

            return true;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Repairs runs that died while publishing: the process was killed after
     * beginPublish() and before finishPublish(). Their run no longer holds
     * the shipment's lock.
     *
     * - If the shipment records the run as complete, its new reports stay live.
     * - Otherwise the old reports go back live, the run's queue row becomes
     *   'failed', and a shipment left at 'processing' goes back to the state
     *   its live reports match.
     *
     * A cancelled shipment keeps no reports.
     *
     * @return int the runs repaired
     */
    public static function recoverInterruptedPublishes(Zend_Db_Adapter_Abstract $db): int
    {
        $repaired = 0;
        foreach (glob(self::reportsPath() . DIRECTORY_SEPARATOR . self::IN_PROGRESS . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . self::PUBLISHING_MARKER) ?: [] as $marker) {
            $runPath = dirname($marker);
            $name = basename($runPath);
            $shipmentId = (int) strtok($name, '-');
            if ($shipmentId <= 0) {
                continue;
            }
            // A run that fails to repair keeps its marker for the next pass.
            // The other runs are still repaired.
            try {
                $done = self::whileNoRunHolds($shipmentId, function () use ($db, $runPath, $name, $shipmentId): void {
                    $marker = self::readMarker($runPath);
                    if ($marker === null) {
                        self::removeTree($runPath);

                        return;
                    }
                    // The database matches the live reports before the marker
                    // goes, so a failure here leaves the run for the next pass.
                    $recorded = self::settleRun($db, $runPath, $marker);
                    if ($recorded) {
                        self::removeTree($runPath);

                        return;
                    }

                    if (preg_match('/^\d+-q(\d+)-/', $name, $m)) {
                        $row = $db->fetchRow($db->select()->from('queue_report_generation', ['id', 'requested_on'])->where('id = ?', (int) $m[1]));
                        if (!empty($row) && $shipmentId . '-' . self::queuedRunName((int) $row['id'], $row['requested_on']) === $name) {
                            $db->update('queue_report_generation', [
                                'status' => 'failed',
                                'error_message' => 'Report generation stopped while putting the new reports in place (the worker crashed or was killed). The previous reports were kept. Please generate the reports again.',
                                'last_updated_on' => new Zend_Db_Expr('now()'),
                            ], ['id = ?' => (int) $row['id'], "status IN ('generating', 'finalizing', 'evaluated', 'reports generated', 'finalized')"]);
                        }
                    }
                    $db->update('shipment', [
                        'status' => new Zend_Db_Expr("IF(reports_generated_at IS NULL, 'evaluated', 'reports generated')"),
                        'report_in_queue' => 'no',
                        'processing_started_at' => null,
                        'last_heartbeat' => null,
                        'previous_status' => null,
                    ], ['shipment_id = ?' => $shipmentId, "status = 'processing'"]);
                    self::removeTree($runPath);
                });
            } catch (Throwable $e) {
                $done = false;
                if (class_exists('Pt_Commons_LoggerUtility')) {
                    Pt_Commons_LoggerUtility::logError("Could not repair the report run {$name}: " . $e->getMessage());
                }
            }
            if ($done) {
                $repaired++;
            }
        }

        return $repaired;
    }

    /**
     * Sets report_generated for each lab of the shipment: 'yes' when the live
     * folder holds its report, 'no' when it does not. A participant report is
     * named <...>-<map_id>.pdf.
     */
    public static function syncReportFlags(Zend_Db_Adapter_Abstract $db, int $shipmentId): void
    {
        $code = (string) $db->fetchOne($db->select()->from('shipment', ['shipment_code'])->where('shipment_id = ?', $shipmentId));
        $mapIds = [];
        if ($code !== '') {
            foreach (glob(self::reportsPath() . DIRECTORY_SEPARATOR . $code . DIRECTORY_SEPARATOR . '*.pdf') ?: [] as $file) {
                if (preg_match('/-(\d+)\.pdf$/', basename($file), $m)) {
                    $mapIds[] = (int) $m[1];
                }
            }
        }

        // One transaction, so no lab is left marked without its report.
        $db->beginTransaction();
        try {
            $db->update('shipment_participant_map', ['report_generated' => 'no'], ['shipment_id = ?' => $shipmentId]);
            foreach (array_chunk(array_values(array_unique($mapIds)), 1000) as $chunk) {
                $db->update('shipment_participant_map', ['report_generated' => 'yes'], [
                    'shipment_id = ?' => $shipmentId,
                    'map_id IN (?)' => $chunk,
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Deletes run folders older than $days whose shipment has no report job
     * queued or running. A run cleans up after itself, and the next run of the
     * same shipment removes what a killed run left. This catches the rest.
     *
     * @return array{0:int,1:int} folders removed, bytes
     */
    public static function pruneAbandoned(Zend_Db_Adapter_Abstract $db, int $days, bool $dryRun = false): array
    {
        $root = self::reportsPath() . DIRECTORY_SEPARATOR . self::IN_PROGRESS;
        if (!is_dir($root)) {
            return [0, 0];
        }

        $cutoff = time() - ($days * 86400);
        $removed = 0;
        $bytes = 0;
        foreach (scandir($root) ?: [] as $name) {
            $path = $root . DIRECTORY_SEPARATOR . $name;
            if ($name === '.' || $name === '..' || !is_dir($path) || is_link($path) || (int) @filemtime($path) >= $cutoff) {
                continue;
            }
            $shipmentId = (int) strtok($name, '-');
            $active = $shipmentId > 0 && (int) $db->fetchOne(
                $db->select()->from('queue_report_generation', [new Zend_Db_Expr('COUNT(*)')])
                    ->where('shipment_id = ?', $shipmentId)
                    ->where("status IN ('pending', 'generating', 'finalizing')")
            ) > 0;
            if ($active) {
                continue;
            }
            $size = self::treeSize($path);
            if ($dryRun) {
                $bytes += $size;
                $removed++;
                continue;
            }
            try {
                if ($shipmentId > 0 && !self::whileNoRunHolds($shipmentId, fn () => self::removeRun($path, $db))) {
                    continue;
                }
                if ($shipmentId <= 0) {
                    self::removeRun($path);
                }
            } catch (Throwable) {
                // The run keeps its folder. recoverInterruptedPublishes() retries it.
                continue;
            }
            $bytes += $size;
            $removed++;
        }

        return [$removed, $bytes];
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . DIRECTORY_SEPARATOR . $name);
            }
        }
        @rmdir($path);
    }

    private static function treeSize(string $path): int
    {
        if (is_file($path)) {
            return (int) @filesize($path);
        }
        $bytes = 0;
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && !is_link($path . DIRECTORY_SEPARATOR . $name)) {
                $bytes += self::treeSize($path . DIRECTORY_SEPARATOR . $name);
            }
        }

        return $bytes;
    }

    private static function move(string $from, string $to): bool
    {
        return @rename($from, $to);
    }

    /**
     * Runs recoverPublish(), and throws if a move failed. The run folder keeps
     * the old reports and the marker, so a later pass can retry.
     */
    private static function recoverPublishOrThrow(string $runPath, string $shipmentCode): void
    {
        if (!self::recoverPublish($runPath, $shipmentCode)) {
            throw new RuntimeException("Could not put the previous reports of {$shipmentCode} back in place. They are kept in " . basename($runPath) . ' for a retry.');
        }
    }

    /**
     * Puts the old reports of an unfinished publish() back live. New reports
     * that already moved in go back into the run folder first, ZIP included.
     * Returns false if a move failed.
     */
    private static function recoverPublish(string $runPath, string $shipmentCode): bool
    {
        $live = self::reportsPath() . DIRECTORY_SEPARATOR . $shipmentCode;
        $liveZip = $live . '.zip';
        $new = $runPath . DIRECTORY_SEPARATOR . $shipmentCode;
        $newZip = $new . '.zip';
        $old = $runPath . DIRECTORY_SEPARATOR . self::REPLACED;
        $oldZip = $old . '.zip';

        if (!is_dir($new) && is_dir($live) && !self::move($live, $new)) {
            return false;
        }
        // The live ZIP is the new one once the new folder moved in and the run
        // folder no longer has its ZIP.
        if (!is_dir($live) && !is_file($newZip) && is_file($liveZip) && !self::move($liveZip, $newZip)) {
            return false;
        }

        return self::restore(is_dir($old), $old, $live, is_file($oldZip), $oldZip, $liveZip);
    }

    /** Moves the old reports back live. Returns false if a move failed. */
    private static function restore(bool $movedOld, string $old, string $live, bool $movedOldZip, string $oldZip, string $liveZip): bool
    {
        $ok = true;
        if ($movedOld && !file_exists($live)) {
            $ok = self::move($old, $live);
        }
        if ($movedOldZip && !file_exists($liveZip)) {
            $ok = self::move($oldZip, $liveZip) && $ok;
        }

        return $ok;
    }
}
