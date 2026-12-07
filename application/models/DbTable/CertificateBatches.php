<?php

class Application_Model_DbTable_CertificateBatches extends Zend_Db_Table_Abstract
{
    protected $_name = 'certificate_batches';
    protected $_primary = 'batch_id';

    /**
     * Create a new certificate batch record
     *
     * @param array $data Batch data including batch_name, shipment_ids, created_by
     * @return int The new batch_id
     */
    public function createBatch($data)
    {
        $insertData = [
            'batch_name' => $data['batch_name'],
            'shipment_ids' => $data['shipment_ids'],
            'created_by' => $data['created_by'],
            'created_on' => new Zend_Db_Expr('NOW()'),
        ];

        if (isset($data['status'])) {
            $insertData['status'] = $data['status'];
        }

        $this->insert($insertData);
        return $this->getAdapter()->lastInsertId();
    }

    /**
     * Update batch status and any additional fields
     *
     * @param int $batchId The batch ID to update
     * @param string $status The new status value
     * @param array $data Additional fields to update
     * @return int Number of rows affected
     */
    public function updateStatus($batchId, $status, $data = [])
    {
        $updateData = array_merge($data, ['status' => $status]);
        return $this->update($updateData, ['batch_id = ?' => (int) $batchId]);
    }

    /**
     * Get a single batch by its ID
     *
     * @param int $batchId The batch ID
     * @return array|null The batch record or null if not found
     */
    public function getBatch($batchId)
    {
        $select = $this->select()
            ->from($this->_name)
            ->where('batch_id = ?', (int) $batchId);

        return $this->getAdapter()->fetchRow($select);
    }

    /**
     * Signed, login-only link to the batch's ZIP, or null when it has none.
     * The ZIP lives outside the public web root, so the link is the only way
     * to download it.
     */
    public static function zipDownloadUrl(array $batch): ?string
    {
        $folder = (string) ($batch['folder_path'] ?? '');
        if ($folder === '' || !is_dir($folder)) {
            return null;
        }
        $zips = glob($folder . DIRECTORY_SEPARATOR . 'certificates-*.zip') ?: [];
        if (empty($zips)) {
            return null;
        }
        // The names end in a timestamp, so the newest sorts first.
        rsort($zips);
        return Pt_Commons_SignedDownload::url($zips[0]);
    }

    /**
     * Approve a generated batch, queue its distribution and log it.
     * Returns null on success, else the reason the batch was not approved.
     */
    public function approveBatch(int $batchId, $adminId): ?string
    {
        $batch = $this->getBatch($batchId);
        if (!$batch) {
            return 'Batch not found';
        }
        if ($batch['status'] !== 'generated') {
            return 'Batch must be in generated status to approve';
        }

        $this->updateStatus($batchId, 'approved', [
            'approved_by' => $adminId,
            'approved_on' => new Zend_Db_Expr('NOW()'),
        ]);

        $scheduledJobsDb = new Application_Model_DbTable_ScheduledJobs();
        if ($scheduledJobsDb->scheduleCertificateDistribution($batchId) <= 0) {
            return 'Failed to schedule distribution job';
        }

        $batchName = $batch['batch_name'] ?? "#$batchId";
        $excellenceCount = (int) ($batch['excellence_count'] ?? 0);
        $participationCount = (int) ($batch['participation_count'] ?? 0);
        Application_Model_DbTable_AuditLog::record(
            "Approved certificate batch - {$batchName} ({$excellenceCount} excellence, {$participationCount} participation)",
            'certificate',
            [
                'entity' => ['type' => 'certificate', 'id' => $batchId, 'label' => $batch['batch_name'] ?? ''],
                'facts' => [
                    'Excellence' => $excellenceCount,
                    'Participation' => $participationCount,
                    'Skipped' => (int) ($batch['skipped_count'] ?? 0),
                ],
            ]
        );
        return null;
    }

    /**
     * Get the most recent batch that matches the given shipment IDs
     *
     * @param string $shipmentIds Comma-separated shipment IDs
     * @return array|null The batch record or null if not found
     */
    public function getLatestBatchForShipments($shipmentIds)
    {
        $select = $this->select()
            ->from($this->_name)
            ->where('shipment_ids = ?', $shipmentIds)
            ->order('created_on DESC')
            ->limit(1);

        return $this->getAdapter()->fetchRow($select);
    }

    /**
     * Get all batches for DataTables server-side processing
     *
     * @param array $parameters DataTables request parameters
     * @return array DataTables response with aaData, iTotalRecords, iTotalDisplayRecords
     */
    public function getAllBatchesByGrid($parameters)
    {
        // Both lists follow the grid's display order: batch name, shipments,
        // status, excellence, participation, skipped, created on, actions.
        // Null marks a column that cannot be searched or sorted. The creator's
        // name comes after the last display column, so only the global search
        // box reaches it.
        $aColumns = ['cb.batch_name', null, 'cb.status', 'cb.excellence_count', 'cb.participation_count', 'cb.skipped_count', 'cb.created_on', null, 'a.first_name'];
        $orderColumns = ['batch_name', null, 'status', 'excellence_count', 'participation_count', 'skipped_count', 'created_on', null];

        $dbAdapter = $this->getAdapter();

        // Base query
        $sQuery = $dbAdapter->select()
            ->from(['cb' => $this->_name], [
                'batch_id',
                'batch_name',
                'shipment_ids',
                'status',
                'excellence_count',
                'participation_count',
                'skipped_count',
                'folder_path',
                'error_message',
                'created_by',
                'created_on',
                'approved_by',
                'approved_on',
            ])
            ->joinLeft(
                ['a' => 'system_admin'],
                'a.admin_id = cb.created_by',
                ['created_by_name' => new Zend_Db_Expr("CONCAT(a.first_name, ' ', a.last_name)")]
            )
            ->joinLeft(
                ['a2' => 'system_admin'],
                'a2.admin_id = cb.approved_by',
                ['approved_by_name' => new Zend_Db_Expr("CONCAT(a2.first_name, ' ', a2.last_name)")]
            );

        Pt_Commons_DataTable::applySearch($sQuery, $parameters, $aColumns);

        // Status filter
        if (!empty($parameters['status'])) {
            $sQuery = $sQuery->where('cb.status = ?', $parameters['status']);
        }

        // Date range filter
        if (!empty($parameters['dateFrom'])) {
            $dateFrom = date('Y-m-d', strtotime($parameters['dateFrom']));
            $sQuery = $sQuery->where('DATE(cb.created_on) >= ?', $dateFrom);
        }
        if (!empty($parameters['dateTo'])) {
            $dateTo = date('Y-m-d', strtotime($parameters['dateTo']));
            $sQuery = $sQuery->where('DATE(cb.created_on) <= ?', $dateTo);
        }

        $iFilteredTotal = Pt_Commons_DataTable::countRows($sQuery);

        Pt_Commons_DataTable::applyOrder($sQuery, $parameters, $orderColumns, 'cb.created_on DESC');
        Pt_Commons_DataTable::applyPaging($sQuery, $parameters);

        $rResult = $dbAdapter->fetchAll($sQuery);

        // Get total records (without filters)
        $totalQuery = $dbAdapter->select()->from($this->_name, [new Zend_Db_Expr('COUNT(*) as total')]);
        $totalResult = $dbAdapter->fetchRow($totalQuery);
        $iTotal = (int) ($totalResult['total'] ?? 0);

        // Fetch shipment codes for each batch
        foreach ($rResult as &$row) {
            if (!empty($row['shipment_ids'])) {
                $shipmentIds = array_map('intval', explode(',', $row['shipment_ids']));
                if (!empty($shipmentIds)) {
                    $shipmentQuery = $dbAdapter->select()
                        ->from('shipment', ['shipment_code'])
                        ->where('shipment_id IN (?)', $shipmentIds);
                    $shipments = $dbAdapter->fetchCol($shipmentQuery);
                    $row['shipment_codes'] = implode(', ', $shipments);
                }
            }
            $row['download_url'] = self::zipDownloadUrl($row);
            // The browser needs the link, not the server path.
            unset($row['folder_path']);
        }
        unset($row); // break reference

        // Build output
        $output = [
            'sEcho' => (int) ($parameters['sEcho'] ?? 0),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => $rResult,
        ];

        return $output;
    }

    /**
     * Cancel a batch by marking it as cancelled
     *
     * @param int $batchId The batch ID to cancel
     * @return bool True if successfully cancelled, false otherwise
     */
    public function cancelBatch($batchId)
    {
        $batch = $this->getBatch($batchId);

        if (!$batch) {
            return false;
        }

        // Only allow cancelling pending or generating batches
        $cancellableStatuses = ['pending', 'generating'];
        if (!in_array($batch['status'], $cancellableStatuses)) {
            return false;
        }

        // approved_by stays empty: the audit log records who discarded it.
        return $this->update(['status' => 'cancelled'], ['batch_id = ?' => (int) $batchId]) > 0;
    }

    /**
     * Reject a generated batch (don't distribute certificates)
     *
     * @param int $batchId The batch ID to reject
     * @return bool True if successfully rejected, false otherwise
     */
    public function rejectBatch($batchId)
    {
        $batch = $this->getBatch($batchId);

        if (!$batch) {
            return false;
        }

        // Only allow rejecting generated batches
        if ($batch['status'] !== 'generated') {
            return false;
        }

        // approved_by stays empty: the audit log records who discarded it.
        return $this->update(['status' => 'rejected'], ['batch_id = ?' => (int) $batchId]) > 0;
    }
}
