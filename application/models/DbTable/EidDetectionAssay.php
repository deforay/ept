<?php

class Application_Model_DbTable_EidDetectionAssay extends Zend_Db_Table_Abstract
{
    protected $_name = 'r_eid_detection_assay';
    protected $_primary = 'id';

    public function addEidDetectionAssayDetails($params)
    {
        $id = 0;
        if (isset($params['name']) && trim($params['name']) != '') {
            $id = $this->insert(['name' => $params['name']]);
        }
        return $id;
    }

    public function fetchAllEidDetectionAssay($parameters)
    {
        // Grid columns, in display order. Search and sort use these.
        $aColumns = ['name', 'status'];

        $db = $this->getAdapter();
        $sQuery = $db->select()->from(['eid_dt_asay' => $this->_name]);
        Pt_Commons_DataTable::applySearch($sQuery, $parameters, $aColumns);

        $iFilteredTotal = Pt_Commons_DataTable::countRows($sQuery);
        $iTotal = (int) $db->fetchOne($db->select()->from($this->_name, new Zend_Db_Expr('COUNT(*)')));

        Pt_Commons_DataTable::applyOrder($sQuery, $parameters, $aColumns);
        Pt_Commons_DataTable::applyPaging($sQuery, $parameters);
        $rResult = $db->fetchAll($sQuery);

        $output = [
            'sEcho' => (int) ($parameters['sEcho'] ?? 0),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => [],
        ];

        foreach ($rResult as $aRow) {
            $row = [];
            $fromSource = 'detection';
            $row[] = self::escapeCell(ucwords($aRow['name']));
            $row[] = '<select onchange="changeNameStatus(\'' . $fromSource . '\',' . $aRow['id'] . ',this.value);"><option value="active" ' . ($aRow['status'] == 'active' ? 'selected=selected' : '') . '>Active</option><option value="inactive" ' . ($aRow['status'] == 'inactive' ? 'selected=selected' : '') . '>Inactive</option></select>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function fetchEidDetectionAssay($id)
    {
        return $this->fetchRow($this->select()->where('id = ?', $id)->where('status = ?', 'active'));
    }

    public function updateEidDetectionNameStatus($params)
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
