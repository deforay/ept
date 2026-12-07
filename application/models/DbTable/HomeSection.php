<?php

class Application_Model_DbTable_HomeSection extends Zend_Db_Table_Abstract
{
    protected $_name = 'home_sections';
    protected $_primary = 'id';

    public function saveHomeSectionDetails($params)
    {
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $sectionImage = null;
        $link = null;
        if (isset($params['link']) && $params['link'] != '') {
            $link = $params['link'];
        }

        // Keep the current attachment unless a replacement is actually stored below.
        if (isset($params['pre_section_image']) && $params['pre_section_image'] != '') {
            $sectionImage = $params['pre_section_image'];
        }
        $file = Pt_Commons_Upload::fromFiles('section_file');
        if ($file !== null) {
            $section = match ($params['section'] ?? '') {
                'section1' => 1,
                'section2' => 2,
                default => 3,
            };
            $sectionFolder = 'home/section' . $section;
            $storedName = Pt_Commons_Upload::store(
                $file,
                UPLOAD_PATH . DIRECTORY_SEPARATOR . 'home' . DIRECTORY_SEPARATOR . 'section' . $section,
                ['jpg', 'jpeg', 'png', 'pdf', 'docx', 'doc', 'xlsx', 'xls'],
                null,
                $error
            );
            if ($storedName === null) {
                // Refuse the save rather than storing the link without its file.
                $alert = new Zend_Session_Namespace('alertSpace');
                $alert->message = $error;
                return false;
            }
            $sectionImage = $sectionFolder . '/' . $storedName;
        }

        $data = [
            'section' => $params['section'],
            'type' => $params['type'],
            'link' => $link,
            'section_file' => $sectionImage,
            'text' => $params['displayText'],
            'icon' => $params['icon'],
            'display_order' => $params['displayOrder'],
            'status' => $params['status'],
            'modified_by' => $authNameSpace->admin_id,
            'modified_date_time' => new Zend_Db_Expr('now()'),
        ];

        if (isset($params['homeSectionId']) && !empty($params['homeSectionId'])) {
            return $this->update($data, ['id = ?' => $params['homeSectionId']]);
        } else {
            return $this->insert($data);
        }
    }

    public function getAllHomeSectionDetails($parameters)
    {
        // Get resource section names from global config
        $common = new Application_Service_Common();
        $home = json_decode($common->getConfig('home'));
        $sectionNames = [
            'section1' => !empty($home->subHeading1) ? $home->subHeading1 : 'Resource Section 1',
            'section2' => !empty($home->subHeading2) ? $home->subHeading2 : 'Resource Section 2',
            'section3' => !empty($home->subHeading3) ? $home->subHeading3 : 'Resource Section 3',
        ];

        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */

        $aColumns = ['section', 'link', 'text', 'icon', 'display_order', 'status'];

        $sIndexColumn = $this->_primary;

        $sQuery = $this->getAdapter()->select()->from(['p' => $this->_name]);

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
            $row[] = $sectionNames[$aRow['section']] ?? self::escapeCell(ucwords($aRow['section']));
            $row[] = self::escapeCell($aRow['link']);
            $row[] = self::escapeCell($aRow['text']);
            $row[] = self::escapeCell($aRow['icon']);
            $row[] = $aRow['display_order'];
            $row[] = ucwords($aRow['status']);
            $row[] = '<a href="/admin/home-section-links/edit/id/' . base64_encode($aRow['id']) . '" class="btn btn-primary btn-xs" style="margin-right: 2px;"><i class="icon-pencil"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Edit') . '</a>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function fetchHomeSectionById($id)
    {
        $sql = $this->select();
        $sql = $sql->where('id= ? ', $id);
        return $this->fetchRow($sql);
    }

    public function fetchAllHomeSection()
    {
        $sql = $this->select();
        $sql = $sql->where('status= ? ', 'active')
            ->order('display_order ASC');
        $row =  $this->fetchAll($sql);
        $response = [];
        foreach ($row as $d) {
            $response[$d['section']][] = [
                'link' => $d['link'],
                'icon' => $d['icon'],
                'text' => $d['text'],
                'type' => $d['type'],
                'section_file' => $d['section_file'],
            ];
        }
        return $response;
    }

    public function getMaxSortOrder($params)
    {
        $section = $params['section'];
        $status = 'active'; // Hardcoded or passed as a parameter

        // Updated SQL query with additional status condition
        $sql = 'SELECT MAX(display_order) AS max_display_order FROM home_sections WHERE section = :section AND status = :status';

        // Execute the query and fetch all rows as an array
        $results = $this->getAdapter()->query($sql, ['section' => $section, 'status' => $status])->fetchAll();
        return  !empty($results) && isset($results[0]['max_display_order']) ? (int)$results[0]['max_display_order'] : 0;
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
