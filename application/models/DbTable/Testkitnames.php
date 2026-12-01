<?php

class Application_Model_DbTable_Testkitnames extends Zend_Db_Table_Abstract
{
    protected $_name = 'r_testkitnames';
    protected $_primary = 'TestKitName_ID';

    public function getTestKitNameById($testKitId)
    {
        return $this->getAdapter()->fetchCol($this->getAdapter()->select()->from('r_testkitnames', 'TestKit_Name')->where('TestKitName_ID = ?', $testKitId));
    }

    public function getActiveTestKitsNamesForScheme($scheme, $countryAdapted = false)
    {
        $sql = $this->getAdapter()->select()
            ->from(['t' => 'r_testkitnames'], ['TESTKITNAMEID' => 'TESTKITNAME_ID', 'TESTKITNAME' => 'TESTKIT_NAME'])
            ->joinLeft(['stm' => 'scheme_testkit_map'], 't.TestKitName_ID = stm.testkit_id', ['scheme_type', 'testkit_1', 'testkit_2', 'testkit_3'])
            ->where('scheme_type = ?', $scheme);

        if ($countryAdapted) {
            $sql = $sql->where('pt_provider_validated = 1');
        }

        $stmt = $this->getAdapter()->fetchAll($sql);

        foreach ($stmt as $kitName) {
            $retval[$kitName['TESTKITNAMEID']] = $kitName['TESTKITNAME'];
        }
        return $retval;
    }

    /** @return string the new kit's TestKitName_ID */
    public function addTestkitDetails($params)
    {
        $randomStr = Application_Service_Common::generateRandomString(13);
        $testkitId = "tk$randomStr";
        $tkId = $this->checkTestkitId($testkitId, $params['scheme']);
        $data = [
            'TestKitName_ID' => $tkId,
            'TestKit_Name' => $params['testKitName'],
            'TestKit_Name_Short' => $params['shortTestKitName'],
            'TestKit_Comments' => $params['comments'],
            'TestKit_Manufacturer' => $params['manufacturer'],
            'moh_approved' => $params['approvalAgency'],
            'source_reference' => $params['sourceReference'],
            'pt_provider_validated' => $params['countryAdapted'],
            'attributes' => json_encode($params['attributes'], true),
            'Approval' => '1',
            'Created_On' => new Zend_Db_Expr('now()'),
        ];
        if (isset($params['scheme']) && !empty($params['scheme'])) {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $db->delete('scheme_testkit_map', ['scheme_type IN (?)' => $params['scheme'], 'testkit_id = ?' => $params['testkitId']]);
            foreach ($params['scheme'] as $scheme) {
                $mapData = [
                    'scheme_type' => $scheme,
                    'testkit_id' => $tkId,
                    'testkit_1' => (isset($params['testStages']) && in_array('testkit_1', $params['testStages'])) ? 1 : 0,
                    'testkit_2' => (isset($params['testStages']) && in_array('testkit_2', $params['testStages'])) ? 1 : 0,
                    'testkit_3' => (isset($params['testStages']) && in_array('testkit_3', $params['testStages'])) ? 1 : 0,
                ];
                $db->insert('scheme_testkit_map', $mapData);
            }
        }
        $this->insert($data);
        return (string) $tkId;
    }

    public function updateTestkitDetails($params)
    {
        if (trim($params['testkitId']) != '') {
            $data = [
                'TestKit_Name' => $params['testKitName'],
                'TestKit_Name_Short' => $params['shortTestKitName'],
                'TestKit_Comments' => $params['comments'],
                'TestKit_Manufacturer' => $params['manufacturer'],
                'moh_approved' => $params['approvalAgency'],
                'source_reference' => $params['sourceReference'],
                'pt_provider_validated' => $params['countryAdapted'],
                'attributes' => json_encode($params['attributes'], true),
                'Approval' => $params['approved'],
            ];
            if (isset($params['scheme']) && !empty($params['scheme'])) {
                $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                $db->delete('scheme_testkit_map', ['scheme_type IN (?)' => $params['scheme'], 'testkit_id = ?' => $params['testkitId']]);
                foreach ($params['scheme'] as $scheme) {
                    $mapData = [
                        'scheme_type' => $scheme,
                        'testkit_id' => $params['testkitId'],
                        'testkit_1' => (isset($params['testStages']) && in_array('testkit_1', $params['testStages'])) ? 1 : 0,
                        'testkit_2' => (isset($params['testStages']) && in_array('testkit_2', $params['testStages'])) ? 1 : 0,
                        'testkit_3' => (isset($params['testStages']) && in_array('testkit_3', $params['testStages'])) ? 1 : 0,
                    ];
                    $db->insert('scheme_testkit_map', $mapData);
                }
            }
            return $this->update($data, ['TestKitName_ID = ?' => $params['testkitId']]);
        }
    }

    /** Audit labels: the field labels on the test kit edit form. */
    public const AUDIT_LABELS = [
        'TestKit_Name' => 'Test Kit Name',
        'TestKit_Name_Short' => 'Short Test Kit Name',
        'TestKit_Comments' => 'Comments',
        'TestKit_Manufacturer' => 'Test Kit Manufacturer',
        'moh_approved' => 'Is Ministry of Health Approved?',
        'source_reference' => 'Source Reference',
        'pt_provider_validated' => 'Is PT Provider Validated?',
        'Approval' => 'Active',
        'attributes.additional_info' => 'Allow Additional Information',
        'attributes.additional_info_label' => 'Additional Information Label',
        'attributes.additional_info_mandatory' => 'Is Additional Information Mandatory?',
    ];

    /**
     * One test kit as the audit log compares it: the edit form's fields and,
     * per scheme, which test numbers the kit can be reported for.
     *
     * @return array{values: array<string, mixed>, labels: array<string, string>, name: string}
     */
    public function auditSnapshot(string $testkitId): array
    {
        $db = $this->getAdapter();
        $row = $db->fetchRow($db->select()->from($this->_name)->where('TestKitName_ID = ?', $testkitId)) ?: [];
        $values = [];
        foreach (array_keys(self::AUDIT_LABELS) as $field) {
            if (!str_starts_with($field, 'attributes.')) {
                $values[$field] = $row[$field] ?? '';
            }
        }
        $attributes = json_decode((string) ($row['attributes'] ?? ''), true);
        $attributes = is_array($attributes) ? $attributes : [];
        // Blank and 0 both mean no, so they must compare equal.
        foreach (['additional_info', 'additional_info_mandatory'] as $flag) {
            $attributes[$flag] = in_array((string) ($attributes[$flag] ?? ''), ['1', 'yes'], true) ? 'yes' : 'no';
        }
        $values['attributes'] = $attributes;

        $labels = self::AUDIT_LABELS;
        $schemes = $db->fetchPairs($db->select()->from('scheme_list', ['scheme_id', 'scheme_name']));
        $maps = $db->fetchAll($db->select()->from('scheme_testkit_map')->where('testkit_id = ?', $testkitId));
        foreach ($maps as $map) {
            $scheme = (string) $map['scheme_type'];
            foreach ([1, 2, 3] as $n) {
                $key = 'tests.' . $scheme . '.' . $n;
                $values['tests'][$scheme][$n] = !empty($map['testkit_' . $n]) ? 'yes' : 'no';
                $labels[$key] = ($schemes[$scheme] ?? $scheme) . ' › Test ' . $n;
            }
        }
        return ['values' => $values, 'labels' => $labels, 'name' => (string) ($row['TestKit_Name'] ?? $testkitId)];
    }

    /**
     * Names of the kits a stage currently allows: one test number across all
     * schemes ("testkit_1") or every kit mapped to one scheme ("dts").
     *
     * @return string[]
     */
    public function stageKitNames(string $stage): array
    {
        $db = $this->getAdapter();
        $select = $db->select()
            ->from(['m' => 'scheme_testkit_map'], [])
            ->join(['k' => $this->_name], 'k.TestKitName_ID = m.testkit_id', ['TestKit_Name'])
            ->group('k.TestKit_Name')
            ->order('k.TestKit_Name');
        if (in_array($stage, ['testkit_1', 'testkit_2', 'testkit_3'], true)) {
            $select->where($db->quoteIdentifier('m.' . $stage) . ' = 1');
        } else {
            $select->where('m.scheme_type = ?', $stage);
        }
        return array_map('strval', $db->fetchCol($select));
    }

    public function updateTestkitStageDetails($params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $stage = trim($params['testKitStage'] ?? '');
        if ($stage != '') {
            $isPosition = in_array($stage, ['testkit_1', 'testkit_2', 'testkit_3']);
            if ($isPosition) {
                // First reset all testkits for this stage to 0
                $db->update('scheme_testkit_map', [$stage => '0'], '1=1');
            } else {
                // Clear this scheme's mappings so deselected test kits are removed
                $db->delete('scheme_testkit_map', ['scheme_type = ?' => $stage]);
            }
            if (isset($params['testKitData']) && $params['testKitData'] != '' && count($params['testKitData']) > 0) {
                foreach ($params['testKitData'] as $data) {
                    if ($isPosition) {
                        $db->update('scheme_testkit_map', [$stage => '1'], ['testkit_id = ?' => $data]);
                    } else {
                        $db->insert('scheme_testkit_map', [
                            'scheme_type' => $stage,
                            'testkit_id' => $data,
                        ]);
                    }
                }
            }
        }
    }

    public function checkTestkitId($testkitId, $scheme)
    {
        $result = $this->fetchRow($this->select()->where('TestKitName_ID = ?', $testkitId));
        if ($result != '') {
            $randomStr = Application_Service_Common::generateRandomString(13);
            $testkitId = "tk$randomStr";
            return $this->checkTestkitId($testkitId, $scheme);
        } else {
            return $testkitId;
        }
    }

    public function getAllTestKitsForAllSchemes($parameters)
    {

        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */

        $aColumns = ['TestKit_Name', 'scheme_name', 'TestKit_Manufacturer', 'moh_approved', 'pt_provider_validated', 'Approval', 'DATE_FORMAT(Created_On,"%d-%b-%Y %T")'];
        // Sort dates on the stored value, not the formatted text.
        $orderColumns = $aColumns;
        $orderColumns[array_key_last($orderColumns)] = 'Created_On';

        /* Indexed column (used for fast and accurate table cardinality) */
        $sIndexColumn = $this->_primary;

        $sLimit = '';
        if (isset($parameters['iDisplayStart']) && $parameters['iDisplayLength'] != '-1') {
            $sOffset = $parameters['iDisplayStart'];
            $sLimit = $parameters['iDisplayLength'];
        }

        $sOrder = '';
        if (isset($parameters['iSortCol_0'])) {
            $sOrder = '';
            for ($i = 0; $i < intval($parameters['iSortingCols']); $i++) {
                if ($parameters['bSortable_' . intval($parameters['iSortCol_' . $i])] == 'true') {
                    $colIdx = intval($parameters['iSortCol_' . $i]);
                    if (!isset($aColumns[$colIdx])) {
                        continue;
                    }
                    $sOrder .= $orderColumns[$colIdx] . '
				 	' . Pt_Commons_General::sanitizeSortDirection($parameters['sSortDir_' . $i]) . ', ';
                }
            }

            $sOrder = substr_replace($sOrder, '', -2);
        }

        $sWhere = '';
        if (isset($parameters['sSearch']) && $parameters['sSearch'] != '') {
            $searchArray = explode(' ', $parameters['sSearch']);
            $sWhereSub = '';
            foreach ($searchArray as $search) {
                if ($sWhereSub == '') {
                    $sWhereSub .= '(';
                } else {
                    $sWhereSub .= ' AND (';
                }
                $colSize = count($aColumns);

                for ($i = 0; $i < $colSize; $i++) {
                    if ($i < $colSize - 1) {
                        $sWhereSub .= $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($search) . ' OR ';
                    } else {
                        $sWhereSub .= $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($search) . ' ';
                    }
                }
                $sWhereSub .= ')';
            }
            $sWhere .= $sWhereSub;
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($parameters['bSearchable_' . $i]) && $parameters['bSearchable_' . $i] == 'true' && $parameters['sSearch_' . $i] != '') {
                if ($sWhere == '') {
                    $sWhere .= $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($parameters['sSearch_' . $i]) . ' ';
                } else {
                    $sWhere .= ' AND ' . $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($parameters['sSearch_' . $i]) . ' ';
                }
            }
        }

        $sQuery = $this->getAdapter()->select()->from(['a' => $this->_name])
            ->joinLeft(['stm' => 'scheme_testkit_map'], 'a.TestKitName_ID=stm.testkit_id', '')
            ->joinLeft(['s' => 'scheme_list'], 'stm.scheme_type=s.scheme_id', 'scheme_name')
            ->group('a.TestKitName_ID');

        if (isset($sWhere) && $sWhere != '') {
            $sQuery = $sQuery->where($sWhere);
        }
        if (isset($parameters['status']) && $parameters['status'] != '' && $parameters['status'] != 'pending') {
            $sQuery = $sQuery->where('Approval = ? ', $parameters['status']);
        }
        if (isset($parameters['status']) && $parameters['status'] == 'pending') {
            $sQuery = $sQuery->where("testkit_status = 'pending' ");
        }
        if (isset($parameters['scheme']) && $parameters['scheme'] != '') {
            $sQuery = $sQuery->where('stm.scheme_type = ?', $parameters['scheme']);
        }
        if (isset($parameters['mohApproved']) && $parameters['mohApproved'] != '') {
            $sQuery = $sQuery->where('a.moh_approved = ?', $parameters['mohApproved']);
        }
        if (isset($parameters['ptValidated']) && $parameters['ptValidated'] != '') {
            $sQuery = $sQuery->where('a.pt_provider_validated = ?', $parameters['ptValidated']);
        }

        if (!empty($sOrder)) {
            $sQuery = $sQuery->order($sOrder);
        }

        if (isset($sLimit) && isset($sOffset)) {
            $sQuery = $sQuery->limit($sLimit, $sOffset);
        }

        $rResult = $this->getAdapter()->fetchAll($sQuery);

        /* Data set length after filtering */
        $sQuery = $sQuery->reset(Zend_Db_Select::LIMIT_COUNT);
        $sQuery = $sQuery->reset(Zend_Db_Select::LIMIT_OFFSET);
        $aResultFilterTotal = $this->getAdapter()->fetchAll($sQuery);
        $iFilteredTotal = count($aResultFilterTotal);

        /* Total data set length */
        $sQuery = $this->getAdapter()->select()->from($this->_name, new Zend_Db_Expr("COUNT('" . $sIndexColumn . "')"));
        $aResultTotal = $this->getAdapter()->fetchCol($sQuery);
        $iTotal = $aResultTotal[0];

        /*
         * Output
         */
        $output = [
            'sEcho' => intval($parameters['sEcho']),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => [],
        ];

        foreach ($rResult as $aRow) {
            $row = [];
            $approved = 'No';
            if (trim($aRow['Approval']) == 1) {
                $approved = 'Yes';
            }
            $ptValidated = '';
            if (isset($aRow['pt_provider_validated']) && $aRow['pt_provider_validated'] !== '') {
                $ptValidated = ((int) $aRow['pt_provider_validated'] === 1) ? 'Yes' : 'No';
            }
            $createdDate = explode(' ', $aRow['Created_On']);
            $row[] = self::escapeCell(ucwords($aRow['TestKit_Name']));
            $row[] = self::escapeCell($aRow['scheme_name']);
            $row[] = self::escapeCell($aRow['TestKit_Manufacturer']);
            $row[] = self::escapeCell($aRow['moh_approved']);
            $row[] = $ptValidated;
            $row[] = $approved;
            $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($createdDate[0]) . ' ' . $createdDate[1];
            $row[] = '<a href="/admin/testkit/edit/53s5k85_8d/' . base64_encode($aRow['TestKitName_ID']) . '" class="btn btn-warning btn-xs" style="margin-right: 2px;"><i class="icon-pencil"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Edit') . '</a>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function getDtsTestkitDetails($testkitId)
    {
        $sql = $this->getAdapter()->select()->from(['t' => $this->_name])
            ->joinLeft(['stm' => 'scheme_testkit_map'], 't.TestKitName_ID = stm.testkit_id', ['scheme_type', 'testkit_1', 'testkit_2', 'testkit_3'])
            ->where('TestKitName_ID=?', $testkitId);
        return $this->getAdapter()->fetchRow($sql);
    }

    public function addTestkitInParticipant($oldName, $testkitName, $scheme, $testkit = '')
    {

        if (trim($testkitName) != '') {
            $randomStr = Application_Service_Common::generateRandomString(13);
            $testkitId = 'tk' . $randomStr;
            $tkId = $this->checkTestkitId($testkitId, $scheme);
            $result = $this->fetchRow($this->select()->where('TestKit_Name = ?', $testkitName));

            if ($result == '' && trim($oldName) == '') {
                $data = [
                    'TestKitName_ID' => $tkId,
                    'TestKit_Name' => trim($testkitName),
                    'pt_provider_validated' => '1',
                    'Approval' => '0',
                    'Created_On' => new Zend_Db_Expr('now()'),
                ];
                $this->insert($data);
                if (isset($scheme) && !empty($scheme)) {
                    $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                    $db->delete('scheme_testkit_map', ['scheme_type = ?' => $scheme, 'testkit_id = ?' => $tkId]);
                    $mapData = [
                        'scheme_type' => $scheme,
                        'testkit_id' => $tkId,
                        'testkit_1' => ($testkit == 1) ? '1' : '0',
                        'testkit_2' => ($testkit == 2) ? '1' : '0',
                        'testkit_3' => ($testkit == 3) ? '1' : '0',
                    ];
                    $db->insert('scheme_testkit_map', $mapData);
                }
                return $tkId;
            } else {
                $result = $this->fetchRow($this->select()->where('TestKit_Name = ?', $oldName));
                if ($result != '') {
                    $data = [
                        'TestKit_Name' => trim($testkitName),
                    ];
                    $this->update($data, ['TestKitName_ID = ?' => $result['TestKitName_ID']]);
                    return $result['TestKitName_ID'];
                }
            }
        }
    }

    public function addTestkitInParticipantByAPI($oldName, $testkitName, $scheme, $kit = 0)
    {

        if (trim($testkitName) != '') {
            $randomStr = Application_Service_Common::generateRandomString(13);
            $testkitId = 'tk' . $randomStr;
            $tkId = $this->checkTestkitId($testkitId, $scheme);
            $result = $this->fetchRow($this->select()->where('TestKit_Name = ?', $testkitName));

            if ($result == '' && trim($oldName) == '') {
                $data = [
                    'TestKitName_ID' => $tkId,
                    'TestKit_Name' => trim($testkitName),
                    'Approval' => '0',
                    'pt_provider_validated' => '1',
                    'Created_On' => new Zend_Db_Expr('now()'),
                ];
                $this->insert($data);
                if (isset($scheme) && !empty($scheme)) {
                    $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                    $db->delete('scheme_testkit_map', ['scheme_type IN (?)' => $scheme, 'testkit_id = ?' => $tkId]);
                    $mapData = [
                        'scheme_type' => $scheme,
                        'testkit_id' => $tkId,
                        'testkit_1' => ($kit == 1) ? '1' : '0',
                        'testkit_2' => ($kit == 2) ? '1' : '0',
                        'testkit_3' => ($kit == 3) ? '1' : '0',
                    ];
                    $db->insert('scheme_testkit_map', $mapData);
                }
                return $tkId;
            } else {
                $result = $this->fetchRow($this->select()->where('TestKit_Name = ?', $oldName));
                if ($result != '') {
                    $data = [
                        'TestKit_Name' => trim($testkitName),
                        'pt_provider_validated' => '1',
                    ];
                    $this->update($data, ['TestKitName_ID = ?' => $result['TestKitName_ID']]);
                    if (isset($scheme) && !empty($scheme)) {
                        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                        $db->delete('scheme_testkit_map', ['scheme_type IN (?)' => $scheme, 'testkit_id = ?' => $result['TestKitName_ID']]);
                        $mapData = [
                            'scheme_type' => $scheme,
                            'testkit_id' => $result['TestKitName_ID'],
                            'testkit_1' => ($kit == 1) ? '1' : '0',
                            'testkit_2' => ($kit == 2) ? '1' : '0',
                            'testkit_3' => ($kit == 3) ? '1' : '0',
                        ];
                        $db->insert('scheme_testkit_map', $mapData);
                    }
                    return $result['TestKitName_ID'];
                }
            }
        }
    }

    public function fetchGivenKitApprovalStatus($kit)
    {
        return $this->fetchRow($this->getAdapter()->quoteInto('TestKitName_ID = ?', $kit) . ' OR ' . $this->getAdapter()->quoteInto('TestKit_Name = ?', $kit));
    }

    /**
     * @param bool $approvedOnly offer only approved kits (participant forms)
     * @param array<string> $keepIds kits to keep even when unapproved, such as one already saved
     */
    public function getAllTestKitList($scheme = null, $countryAdapted = false, $isArray = false, bool $approvedOnly = false, array $keepIds = [])
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(
                ['t' => 'r_testkitnames'],
                [
                    'TESTKITNAMEID' => 'TESTKITNAME_ID',
                    'TESTKITNAME' => 'TESTKIT_NAME',
                    'attributes',
                ]
            )
            ->joinLeft(['stm' => 'scheme_testkit_map'], 't.TestKitName_ID = stm.testkit_id', ['scheme_type', 'testkit_1', 'testkit_2', 'testkit_3'])
            ->order('TESTKITNAME ASC');
        if (isset($scheme) && !empty($scheme)) {
            $sql = $sql->where('scheme_type = ?', $scheme);
        }
        if ($countryAdapted) {
            $sql = $sql->where('pt_provider_validated = 1');
        }
        if ($approvedOnly) {
            $keepIds = array_values(array_filter(array_map('strval', $keepIds), fn ($id) => $id !== ''));
            $sql = empty($keepIds)
                ? $sql->where('t.Approval = 1')
                : $sql->where('t.Approval = 1 OR t.TestKitName_ID IN (?)', $keepIds);
        }
        $stmt = $db->fetchAll($sql);
        $response = [];
        if ($isArray) {
            $retval = [];
            foreach ($stmt as $kitName) {
                $retval[$kitName['TESTKITNAMEID']] = $kitName['TESTKITNAME'];
            }
            $response = $retval;
        } else {
            $response = $stmt;
        }
        return $response;
    }

    public function testKitsMapping($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $shipmentId = (int) base64_decode((string) ($params['shipmentId'] ?? ''));
        if ($shipmentId <= 0) {
            return false;
        }

        // The form submits all three positions as comma-joined id lists, so one save
        // replaces the entire shipment-specific OVERRIDE (shipment_testkit_map) — the
        // optional intermediate layer Vietnam uses to tweak validated kits for one
        // shipment. The global scheme_testkit_map is left untouched (catalog + fallback);
        // a position left empty here simply falls back to the global flags.
        $flags = []; // kitId => ['testkit_1' => 0/1, 'testkit_2' => ..., 'testkit_3' => ...]
        foreach (['testkit_1', 'testkit_2', 'testkit_3'] as $pos) {
            foreach ($this->splitCsvIds($params[$pos . '_ids'] ?? '') as $kitId) {
                $flags[$kitId][$pos] = 1;
            }
        }

        $db->delete('shipment_testkit_map', $db->quoteInto('shipment_id = ?', $shipmentId));
        foreach ($flags as $kitId => $posFlags) {
            $db->insert('shipment_testkit_map', [
                'shipment_id' => $shipmentId,
                'scheme_type' => 'dts',
                'testkit_id'  => (string) $kitId,
                'testkit_1'   => $posFlags['testkit_1'] ?? 0,
                'testkit_2'   => $posFlags['testkit_2'] ?? 0,
                'testkit_3'   => $posFlags['testkit_3'] ?? 0,
            ]);
        }

        // Assigning a kit to a shipment implicitly marks it PT-provider-validated
        // (pt_provider_validated = 1 is what the Vietnam report treats as "validated").
        $allIds = array_keys($flags);
        if (!empty($allIds)) {
            $this->update(['pt_provider_validated' => 1], $db->quoteInto('TestKitName_ID IN (?)', $allIds));
        }

        $alertMsg->message = 'Test kits updated successfully.';

        return true;
    }

    /** Split a comma-joined id list (from a hidden input) into a clean array. */
    private function splitCsvIds($csv): array
    {
        $csv = trim((string) $csv);
        if ($csv === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $csv)), static fn ($v) => $v !== ''));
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
