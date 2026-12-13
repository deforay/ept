<?php

class Application_Model_DbTable_ResponseNotTestedReasons extends Zend_Db_Table_Abstract
{
    protected $_name = 'r_response_not_tested_reasons';
    protected $_primary = 'ntr_id';

    /** The "Other (please explain in comment box below)" reason. */
    public const OTHER_REASON_ID = 9999;

    /**
     * Why a participant did not test, as one phrase: the comment they typed when
     * they picked "Other", otherwise the reason they picked. Falls back to the
     * other value when the preferred one is empty. Empty when there is neither.
     */
    public static function reasonText($reasonId, ?string $reasonName, ?string $comment): string
    {
        $reasonName = trim((string) $reasonName);
        $comment = trim((string) $comment);
        if ((int) $reasonId === self::OTHER_REASON_ID) {
            return $comment !== '' ? $comment : $reasonName;
        }
        return $reasonName !== '' ? $reasonName : $comment;
    }

    /**
     * The "Not Tested Reason" cell of a shipment Excel export.
     * Expects is_pt_test_not_performed, pt_test_not_performed_comments and the
     * reason name as ntTestedReason. Empty unless the participant did not test.
     */
    public static function exportText(array $row): string
    {
        if (($row['is_pt_test_not_performed'] ?? '') !== 'yes') {
            return '';
        }
        $reason = trim((string) ($row['ntTestedReason'] ?? ''));
        if ($reason !== '') {
            $reason = Pt_Commons_TranslateUtility::safeTranslate($reason);
        }
        $comment = trim((string) ($row['pt_test_not_performed_comments'] ?? ''));
        $parts = array_filter([$reason, $comment], static fn ($part) => $part !== '');

        return $parts === [] ? Pt_Commons_TranslateUtility::safeTranslate('Not Tested') : implode(': ', $parts);
    }

    public function fetchAllSampleNotTeastedReasonsInGrid($parameters)
    {

        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */

        $aColumns = ['ntr_reason', 'reason_code', 'ntr_test_type', 'collect_panel_receipt_date', 'ntr_status'];

        $sIndexColumn = $this->_primary;

        $sQuery = $this->getAdapter()->select()->from(['a' => $this->_name]);

        Pt_Commons_DataTable::applySearch($sQuery, $parameters, $aColumns);
        // Same match as Application_Service_Schemes::getNotTestedReasons(), so
        // filtering by a test lists exactly what that test's response form offers.
        if (!empty($parameters['scheme'])) {
            $sQuery = $sQuery->where("JSON_SEARCH(`ntr_test_type`, 'all', ?) IS NOT NULL", (string) $parameters['scheme']);
        }
        Pt_Commons_DataTable::applyOrder($sQuery, $parameters, $aColumns);

        Pt_Commons_DataTable::applyPaging($sQuery, $parameters);

        $rResult = $this->getAdapter()->fetchAll($sQuery);

        $iFilteredTotal = Pt_Commons_DataTable::countRows($sQuery);

        /* Total data set length */
        $sQuery = $this->getAdapter()->select()->from($this->_name, new Zend_Db_Expr("COUNT('" . $sIndexColumn . "')"));
        $aResultTotal = $this->getAdapter()->fetchCol($sQuery);
        $iTotal = $aResultTotal[0];

        /*
         * Output
         */
        $output = [
            'sEcho' => (int) ($parameters['sEcho'] ?? 0),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => [],
        ];

        $schemeDb = new Application_Model_DbTable_SchemeList();
        $schemeList = $schemeDb->getFullSchemeList(true);
        // Full scheme names ("Dried Tube Specimen - HIV Viral Load") made this
        // column unreadable, so each scheme shows as a short chip with the full
        // name on hover. Built-in schemes get the short labels the Scheme Config
        // sidebar uses; custom tests already have short ids (HBV, SYP).
        $shortLabels = [
            'dts'     => 'HIV Serology',
            'vl'      => 'VL',
            'eid'     => 'EID',
            'tb'      => 'TB',
            'covid19' => 'SARS-CoV-2',
            'recency' => 'Recency',
        ];
        foreach ($rResult as $aRow) {
            $row = [];
            $chips = [];
            $scheme = (array) Pt_Commons_JsonUtility::safeDecode($aRow['ntr_test_type']);
            foreach ($scheme as $r) {
                $chips[] = '<span class="scheme-chip" title="' . htmlspecialchars($schemeList[$r] ?? $r, ENT_QUOTES) . '">'
                    . htmlspecialchars($shortLabels[$r] ?? $r, ENT_QUOTES) . '</span>';
            }
            $row[] = self::escapeCell(ucwords($aRow['ntr_reason']));
            $row[] = self::escapeCell($aRow['reason_code']);
            $row[] = $chips ? '<div class="scheme-chips">' . implode('', $chips) . '</div>' : '';
            $row[] = ucwords($aRow['collect_panel_receipt_date']);
            $row[] = ucwords($aRow['ntr_status']);
            $row[] = '<a href="/admin/sample-not-tested-reasons/edit/53s5k85_8d/' . base64_encode($aRow['ntr_id']) . '" class="btn btn-warning btn-xs" style="margin-right: 2px;"><i class="icon-pencil"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Edit') . '</a>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function saveNotTestedReasonsDetails($params)
    {
        /* Check if the reason came as empty or not */
        if (!isset($params['ntReason']) || empty($params['ntReason'])) {
            return false;
        }

        $data = [
            'ntr_reason'                    => $params['ntReason'] ?? null,
            'ntr_test_type'                 => (isset($params['testType']) && !empty($params['testType'])) ? json_encode($params['testType'], true) : null,
            'collect_panel_receipt_date'    => $params['collectPanelReceiptDate'] ?? 'yes',
            'reason_code'                   => $params['ntReasonCode'] ?? null,
            'ntr_status'                    => $params['status'] ?? null,
        ];

        if (isset($params['ntrId']) && !empty($params['ntrId'])) {
            return $this->update($data, ['ntr_id = ?' => (int) base64_decode((string) $params['ntrId'])]);
        }
        return $this->insert($data);
    }

    public function fetchNotTestedReasonById($id)
    {
        return $this->fetchRow($this->select()->where('ntr_id=?', $id));
    }

    /**
     * Escape a plain-text value for a DataTables cell, which the grid renders as HTML.
     * Values already escaped when stored are not escaped twice.
     */
    private static function escapeCell($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
    }
}
