<?php

class Application_Model_DbTable_VlAssay extends Zend_Db_Table_Abstract
{
    protected $_name = 'r_vl_assay';
    protected $_primary = 'id';

    public function addVlAssayDetails($params)
    {
        $id = 0;
        if (isset($params['name']) && trim($params['name']) != '') {
            $data = [
                'name' => $params['name'],
                'short_name' => $params['shortName'],
                'status' => !empty($params['status']) ? $params['status'] : 'active',
            ];
            $id = $this->insert($data);
        }
        return $id;
    }

    public function fetchAllVlAssay($parameters)
    {
        // Grid columns, in display order. Search and sort use these.
        $aColumns = ['name', 'short_name'];

        $db = $this->getAdapter();
        $sQuery = $db->select()->from(['vl_asay' => $this->_name]);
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
            $row[] = self::escapeCell(ucwords($aRow['name']));
            $row[] = self::escapeCell(ucwords($aRow['short_name']));
            $row[] = '<a href="/admin/vl-assay/edit/id/' . $aRow['id'] . '" class="btn btn-warning btn-xs" style="margin-right: 2px;"><i class="icon-pencil"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Edit') . '</a>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function fetchVlAssay($id)
    {
        return $this->fetchRow(['id = ?' => $id, "`status` like 'active'"]);
    }

    public function updateVlAssayDetails($params)
    {
        $id = 0;
        if (isset($params['vlAssayId']) && trim($params['vlAssayId']) != '') {
            $id = $params['vlAssayId'];
            $data = [
                'name' => $params['name'],
                'short_name' => $params['shortName'],
                'status' => !empty($params['status']) ? $params['status'] : 'active',
            ];
            $this->update($data, ['id = ?' => $id]);
        }
        return $id;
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
