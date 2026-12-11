<?php

class Application_Model_DbTable_ScheduledJobs extends Zend_Db_Table_Abstract
{
    protected $_name = 'scheduled_jobs';
    protected $_primary = 'job_id';

    public function scheduleCertificationGeneration($params)
    {
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // The same shipments the Annual Performance Report shows: finalized,
        // not cancelled, in the date range and schemes, or the picked ones.
        $query = $db->select()
            ->from(['s' => 'shipment'], ['s.shipment_id', 's.shipment_code', 's.scheme_type', 's.shipment_date', 's.response_deadline'])
            ->where('s.cancelled_at IS NULL')
            ->where("s.finalized_at IS NOT NULL OR s.status = 'finalized'");

        $safeShipmentIds = array_filter(array_map('intval', (array) ($params['shipmentId'] ?? [])));
        if (!empty($safeShipmentIds)) {
            $query->where('s.shipment_id IN (?)', $safeShipmentIds);
        } else {
            if (empty($params['startDate']) || empty($params['endDate'])) {
                return 0;
            }
            $query->where('DATE(s.shipment_date) >= ?', Pt_Commons_DateUtility::isoDateFormat($params['startDate']))
                ->where('DATE(s.shipment_date) <= ?', Pt_Commons_DateUtility::isoDateFormat($params['endDate']));
            $schemes = array_filter((array) ($params['scheme'] ?? []), fn ($v) => $v !== '' && $v !== null);
            if (!empty($schemes)) {
                $query->where('s.scheme_type IN (?)', $schemes);
            }
        }
        $shipmentResult = $db->fetchAll($query);

        $shipmentId = [];
        foreach ($shipmentResult as $shipment) {
            $shipmentId[] = intval($shipment['shipment_id']);
        }

        if (!empty($shipmentId) && isset($params['certificateName']) && $params['certificateName'] != '') {
            // Validate certificateName - only allow alphanumeric characters and hyphens
            if (!preg_match('/^[a-zA-Z0-9-]+$/', $params['certificateName'])) {
                throw new Exception('Invalid certificate name: only alphanumeric characters and hyphens are allowed');
            }

            // Create a batch record first
            $certificateBatchesDb = new Application_Model_DbTable_CertificateBatches();
            $shipmentIdsStr = implode(',', $shipmentId);
            $batchId = $certificateBatchesDb->createBatch([
                'batch_name' => $params['certificateName'],
                'shipment_ids' => $shipmentIdsStr,
                'created_by' => $authNameSpace->admin_id,
                'status' => 'pending',
            ]);

            $safeCertName = escapeshellarg($params['certificateName']);
            $safeShipmentIdStr = escapeshellarg($shipmentIdsStr);
            $safeBatchId = intval($batchId);

            $this->insert([
                'job' => "generate-certificates.php -s $safeShipmentIdStr -c $safeCertName -b $safeBatchId",
                'requested_on' => new Zend_Db_Expr('now()'),
                'requested_by' => $authNameSpace->admin_id,
            ]);

            // Return batch_id instead of job_id for status polling
            return $batchId;
        } else {
            $resp = 0;
        }
        return $resp;
    }
    /**
     * Save what a job did, for Job Tracking to show next to its status. Run from a
     * terminal a job has no row (job id 0), and nothing is saved.
     *
     * @param array<string, int|string> $outcome
     */
    public static function saveOutcome(int $jobId, array $outcome): void
    {
        if ($jobId <= 0) {
            return;
        }
        try {
            Zend_Db_Table_Abstract::getDefaultAdapter()->update(
                'scheduled_jobs',
                ['outcome' => json_encode($outcome)],
                ['job_id = ?' => $jobId]
            );
        } catch (Throwable $e) {
            // A note for Job Tracking must never stop the job.
            Pt_Commons_LoggerUtility::logWarning('ScheduledJobs::saveOutcome failed: ' . $e->getMessage(), ['jobId' => $jobId]);
        }
    }

    /**
     * @param list<int> $clearOverrides map ids whose manual override the job clears
     *                                  before scoring. The job keeps every other one.
     */
    public function scheduleEvaluation($shipmentId, $requestedBy = false, array $clearOverrides = [])
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // Sanitize shipmentId - ensure it's an integer
        $safeShipmentId = intval($shipmentId);
        if ($safeShipmentId <= 0) {
            return 0;
        }

        // UI callers omit $requestedBy -> resolve it from the admin session. System/cron
        // callers (e.g. auto-close at deadline) pass an explicit id, or null for "system",
        // so we never touch a non-existent CLI session. requested_by is nullable.
        if ($requestedBy === false) {
            $authNameSpace = new Zend_Session_Namespace('administrators');
            $requestedBy = $authNameSpace->admin_id ?? null;
        }

        // Update status to 'queued', set previous_status to the original status value,
        // and clear reports_generated_at / finalized_at so stale "View Reports" / "Finalized"
        // buttons disappear immediately. Files are removed when evaluate-shipments.php runs.
        $db->query(
            // Keep the status saved by an earlier queueing. Saving 'queued' over it
            // would leave a cancel nothing to go back to.
            "UPDATE shipment SET previous_status = IF(`status` IN ('queued', 'processing'), previous_status, `status`), `status` = 'queued', updated_on_admin = ?, reports_generated_at = NULL, finalized_at = NULL WHERE shipment_id = ?",
            [Pt_Commons_DateUtility::getCurrentDateTime(), $safeShipmentId]
        );

        $job = 'evaluate-shipments.php -s ' . escapeshellarg((string) $safeShipmentId);
        $clearOverrides = array_values(array_unique(array_filter(array_map('intval', $clearOverrides), static fn (int $id): bool => $id > 0)));
        if ($clearOverrides !== []) {
            sort($clearOverrides);
            $job .= ' -c ' . escapeshellarg(implode(',', $clearOverrides));
        }

        return $this->insert([
            'job' => $job,
            'requested_on' => new Zend_Db_Expr('now()'),
            'requested_by' => $requestedBy,
        ]);
    }

    /**
     * Schedule certificate distribution job for a batch
     *
     * @param int $batchId The batch ID to distribute
     * @return int The job_id of the created job
     */
    public function scheduleCertificateDistribution($batchId)
    {
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $safeBatchId = intval($batchId);

        if ($safeBatchId <= 0) {
            return 0;
        }

        return $this->insert([
            'job' => 'distribute-certificates.php -b ' . escapeshellarg($safeBatchId),
            'requested_on' => new Zend_Db_Expr('now()'),
            'requested_by' => $authNameSpace->admin_id,
        ]);
    }
}
