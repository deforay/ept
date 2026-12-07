<?php

class Application_Model_DbTable_EidExtractionAssay extends Zend_Db_Table_Abstract
{
    protected $_name = 'r_eid_extraction_assay';
    protected $_primary = 'id';

    public function addEidExtractionAssayDetails($params)
    {
        $id = 0;
        if (isset($params['name']) && trim($params['name']) != '') {
            $id = $this->insert(['name' => $params['name']]);
        }
        return $id;
    }

    public function fetchAllEidExtractionAssay($parameters)
    {
        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */

        $aColumns = ['name', 'status'];

        $sIndexColumn = $this->_primary;

        $sQuery = $this->getAdapter()->select()->from(['eid_ex_asay' => $this->_name]);

        Pt_Commons_DataTable::applySearch($sQuery, $parameters, $aColumns);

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

        foreach ($rResult as $aRow) {
            $row = [];
            $fromSource = 'extraction';
            $row[] = self::escapeCell(ucwords($aRow['name']));
            $row[] = '<select onchange="changeNameStatus(\'' . $fromSource . '\',' . $aRow['id'] . ',this.value);"><option value="active" ' . ($aRow['status'] == 'active' ? 'selected=selected' : '') . '>Active</option><option value="inactive" ' . ($aRow['status'] == 'inactive' ? 'selected=selected' : '') . '>Inactive</option></select>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function fetchEidExtractionAssay($id)
    {
        return $this->fetchRow($this->select()->where('id = ?', $id)->where('status = ?', 'active'));
    }

    public function updateEidExtractionNameStatus($params)
    {
        return $this->update(['status' => $params['switchStatus']], ['id = ?' => $params['id']]);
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
