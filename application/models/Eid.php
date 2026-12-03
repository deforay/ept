<?php

use PhpOffice\PhpSpreadsheet\IOFactory;

class Application_Model_Eid
{
    private $common = null;
    public function __construct()
    {
        $this->common = new Application_Service_Common();
    }

    public function evaluate($shipmentResult, $shipmentId)
    {
        $counter = 0;
        $maxScore = 0;

        // Configurable via /admin/eid-settings. Blank/unset or out-of-range falls back to 100.
        $passingScore = Pt_Commons_SchemeConfig::get('eid.passPercentage');
        if ($passingScore === null || $passingScore === '' || !is_numeric($passingScore) || (int) $passingScore < 1 || (int) $passingScore > 100) {
            $passingScore = 100;
        } else {
            $passingScore = (int) $passingScore;
        }

        $finalResult = null;
        $schemeService = new Application_Service_Schemes();
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // Corrective-action text paired with each failure/warning surfaced on the participant report.
        $caReportedWrongly = 'Review your testing procedure and SOPs for this sample, verify instrument performance and calibration, and repeat testing where appropriate.';
        $caScoreCriteria = 'Review your testing and reporting procedures, refer to your SOPs, and implement corrective measures to improve performance.';
        $caLateResponse = 'Ensure proficiency testing results are tested and submitted within the stipulated timeframe. Review your result submission workflow.';

        Application_Service_Evaluation::clearExclusions($shipmentResult);

        foreach ($shipmentResult as $shipment) {
            Pt_Commons_MiscUtility::updateHeartbeat('shipment', 'shipment_id', $shipmentId);

            $shipment['is_excluded'] = 'no'; // setting it as no by default. It will become 'yes' if some condition matches.

            $results = $schemeService->getEidSamples($shipmentId, $shipment['participant_id']);

            // A participant who did not respond (or could not test) is EXCLUDED, never failed.
            if (Application_Service_Evaluation::excludeNonResponder($db, $shipment, $results)) {
                $shipment['is_excluded'] = 'yes';
            }

            $totalScore = 0;
            $maxScore = 0;
            $failureReason = [];
            $mandatoryResult = '';
            $scoreResult = '';

            if (Pt_Commons_DateUtility::submittedAfterDeadline($shipment['shipment_test_report_date'] ?? null, $shipment['response_deadline'] ?? null)) {
                $shipment['is_response_late'] = 'yes';
                $failureReason[] = [
                    'warning' => 'Response was submitted after the last response date.',
                ];
                $shipment['is_excluded'] = 'yes';
                $failureReason = [['warning' => 'Response was submitted after the last response date.', 'correctiveAction' => $caLateResponse]];
                $db->update('shipment_participant_map', [
                    'failure_reason' => json_encode($failureReason),
                    'is_response_late' => 'yes',
                    'response_status' => 'late',
                ], ['map_id = ?' => $shipment['map_id']]);
            } else {
                $shipment['is_response_late'] = 'no';
            }

            foreach ($results as $result) {
                // matching reported and reference results
                if (isset($result['reported_result']) && $result['reported_result'] != null) {
                    if ($result['reference_result'] == $result['reported_result']) {
                        if (0 == $result['control']) {
                            $totalScore += $result['sample_score'];
                        }
                    } else {
                        if ($result['sample_score'] > 0) {
                            $failureReason[] = ['warning' => 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly', 'correctiveAction' => $caReportedWrongly];
                        }
                    }
                }
                if (0 == $result['control']) {
                    $maxScore += $result['sample_score'];
                }

                // checking if mandatory fields were entered and were entered right
                //if ($result['mandatory'] == 1) {
                //    if ((!isset($result['reported_result']) || $result['reported_result'] == "" || $result['reported_result'] == null)) {
                //        $mandatoryResult = 'Fail';
                //        $failureReason[]['warning'] = "Mandatory Control/Sample <strong>" . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . "</strong> was not reported";
                //    } elseif (($result['reference_result'] != $result['reported_result'])) {
                //        $mandatoryResult = 'Fail';
                //        $failureReason[]['warning'] = "Mandatory Control/Sample <strong>" . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . "</strong> was reported wrongly";
                //    }
                //}
            }

            if ($maxScore > 0 && $totalScore > 0) {
                // Round here rather than further down: the failure-reason text below embeds
                // this value and is persisted to shipment_participant_map.failure_reason, so
                // rounding late printed "Participant Score - 66.666666666667" on the report.
                $totalScore = round(($totalScore / $maxScore) * 100, 2);
            }

            // if we are excluding this result, then let us not give pass/fail
            if ($shipment['is_excluded'] == 'yes' || $shipment['is_pt_test_not_performed'] == 'yes') {
                $finalResult = '';
                $totalScore = 0;
                $responseScore = 0;
                $shipmentResult[$counter]['shipment_score'] = $responseScore;
                $shipmentResult[$counter]['documentation_score'] = 0;
                $shipmentResult[$counter]['display_result'] = '';
                $shipmentResult[$counter]['is_followup'] = 'yes';
                $shipmentResult[$counter]['is_excluded'] = 'yes';
                $failureReason[] = ['warning' => 'Excluded from Evaluation'];
                $finalResult = 3;
                $shipmentResult[$counter]['failure_reason'] = $failureReason = json_encode($failureReason);
            } else {
                $shipment['is_excluded'] = 'no';

                // checking if total score >= passing score
                if ($totalScore >= $passingScore) {
                    $scoreResult = 'Pass';
                } else {
                    $scoreResult = 'Fail';
                    $failureReason[] = ['warning' => "Participant did not meet the score criteria (Participant Score - <strong>$totalScore</strong> and Required Score - <strong>$passingScore</strong>)", 'correctiveAction' => $caScoreCriteria];
                }

                // if any of the results have failed, then the final result is fail
                if ($scoreResult == 'Fail' || $mandatoryResult == 'Fail') {
                    $finalResult = 2;
                } else {
                    $finalResult = 1;
                }
                $shipmentResult[$counter]['shipment_score'] = $totalScore = round($totalScore, 2);
                $shipmentResult[$counter]['max_score'] = 100; //$maxScore;
                $shipmentResult[$counter]['final_result'] = $finalResult;

                $fRes = $db->fetchCol($db->select()->from('r_results', ['result_name'])->where('result_id = ?', $finalResult));

                $shipmentResult[$counter]['display_result'] = $fRes[0];
                $shipmentResult[$counter]['failure_reason'] = $failureReason = json_encode($failureReason);
            }
            /* Manual result override changes */
            if (isset($shipment['manual_override']) && $shipment['manual_override'] == 'yes') {
                $sql = $db->select()->from('shipment_participant_map')->where('map_id = ?', $shipment['map_id']);
                $shipmentOverall = $db->fetchRow($sql);
                if (!empty($shipmentOverall)) {
                    $shipmentResult[$counter]['shipment_score'] = $shipmentOverall['shipment_score'];
                    $shipmentResult[$counter]['documentation_score'] = $shipmentOverall['documentation_score'];
                    if (!isset($shipmentOverall['final_result']) || $shipmentOverall['final_result'] == '') {
                        $shipmentOverall['final_result'] = 2;
                    }
                    $fRes = $db->fetchCol($db->select()->from('r_results', ['result_name'])->where('result_id = ?', $shipmentOverall['final_result']));
                    $shipmentResult[$counter]['display_result'] = $fRes[0];
                    $overrideUpdateData = [
                        'shipment_score' => $shipmentOverall['shipment_score'],
                        'documentation_score' => $shipmentOverall['documentation_score'],
                        'final_result' => $shipmentOverall['final_result'],
                    ];
                    if ($shipment['is_response_late'] == 'yes') {
                        $overrideUpdateData['response_status'] = 'late';
                    }
                    $db->update('shipment_participant_map', $overrideUpdateData, ['map_id = ?' => $shipment['map_id']]);
                }
            } else {
                // let us update the total score in DB
                $normalUpdateData = [
                    'shipment_score' => $totalScore,
                    'final_result' => $finalResult,
                    'failure_reason' => $failureReason,
                    'is_response_late' => $shipment['is_response_late'],
                ];
                if ($shipment['is_response_late'] == 'yes') {
                    $normalUpdateData['response_status'] = 'late';
                }
                $db->update('shipment_participant_map', $normalUpdateData, ['map_id = ?' => $shipment['map_id']]);
            }
            //$counter++;
            Application_Service_Evaluation::saveExclusion($shipment);
            $counter++;
        }
        // Participant scores are stored as a percentage, so the shipment's maximum is 100.
        // $maxScore is the raw sum of sample scores (for example 9), and the summary report
        // compares each lab's score with this value to count full scores.
        $db->update('shipment', ['max_score' => 100, 'status' => 'evaluated'], ['shipment_id = ?' => $shipmentId]);

        return $shipmentResult;
    }

    public function generateDbsEidExcelReport($shipmentId)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $excel = new \PhpOffice\PhpSpreadsheet\Spreadsheet();

        $patientResponseColor = [
            'fill' => [
                'type' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'color' => ['rgb' => '18bc9c'],
            ],
        ];
        $referenceColor = [
            'fill' => [
                'type' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'color' => ['rgb' => 'F0E68C'],
            ],
        ];

        $query = $db->select()->from('shipment')
            ->where('shipment_id = ?', $shipmentId);
        $result = $db->fetchRow($query);

        $refQuery = $db->select()->from(['refRes' => 'reference_result_eid'])
            ->where('refRes.shipment_id = ?', $shipmentId);
        $refResult = $db->fetchAll($refQuery);

        $firstSheet = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($excel, 'EID PT Results');
        $excel->addSheet($firstSheet, 0);

        $firstSheet->mergeCells('A1:A2');
        $firstSheet->getCell('A1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Lab ID'));

        $firstSheet->mergeCells('B1:B2');
        $firstSheet->getCell('B1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Lab Name'));

        $firstSheet->mergeCells('C1:C2');
        $firstSheet->getCell('C1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Country'));

        $firstSheet->mergeCells('D1:D2');
        $firstSheet->getCell('D1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Institute'));

        $firstSheet->mergeCells('E1:E2');
        $firstSheet->getCell('E1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Department'));

        $firstSheet->mergeCells('F1:F2');
        $firstSheet->getCell('F1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Region'));

        $firstSheet->mergeCells('G1:G2');
        $firstSheet->getCell('G1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Site Type'));

        $firstSheet->mergeCells('H1:H2');
        $firstSheet->getCell('H1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Assay'));

        $firstSheet->mergeCells('I1:I2');
        $firstSheet->getCell('I1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Date Received'));

        $firstSheet->mergeCells('J1:J2');
        $firstSheet->getCell('J1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Date Tested'));

        $firstSheet->mergeCells('K1:K2');
        $firstSheet->getCell('K1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Date Reported'));

        $firstSheet->mergeCells('L1:L2');
        $firstSheet->getCell('L1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Response Status'));

        $firstSheet->mergeCells('M1:M2');
        $firstSheet->getCell('M1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Final Score'));

        $firstSheet->getDefaultRowDimension()->setRowHeight(15);

        $colNameCount = 13;
        $cellName1 = $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNameCount + 1) . '1')
            ->getColumn();

        foreach ($refResult as $refRow) {
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNameCount + 1) . 2)
                ->setValueExplicit(html_entity_decode($refRow['sample_label'], ENT_QUOTES, 'UTF-8'));
            $colNameCount++;
        }

        $cellName2 = $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNameCount) . '1')
            ->getColumn();
        $firstSheet->mergeCells($cellName1 . '1:' . $cellName2 . '1');
        $firstSheet->getCell($cellName1 . '1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('PARTICIPANT RESPONSE'));

        $firstSheet->getStyle($cellName1 . '1:' . $cellName2 . '2')->applyFromArray($patientResponseColor, true);

        $cellName3 = $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNameCount + 1) . '1')
            ->getColumn();
        $colNumberforReference = $colNameCount + 1;
        foreach ($refResult as $refRow) {
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNameCount + 1) . 2)
                ->setValueExplicit(html_entity_decode($refRow['sample_label'], ENT_QUOTES, 'UTF-8'));
            $colNameCount++;
        }
        $cellName4 = $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNameCount) . '1')
            ->getColumn();
        $firstSheet->mergeCells($cellName3 . '1:' . $cellName4 . '1');
        $firstSheet->getCell($cellName3 . '1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('REFERENCE RESULTS'));
        $firstSheet->getStyle($cellName3 . '1:' . $cellName4 . '2')->applyFromArray($referenceColor, true);

        $reasonColumn = $colNameCount + 1;
        $reasonCell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($reasonColumn);
        $firstSheet->mergeCells($reasonCell . '1:' . $reasonCell . '2');
        $firstSheet->getCell($reasonCell . '1')->setValue(Pt_Commons_TranslateUtility::safeTranslate('Not Tested Reason'));

        $firstSheet->setTitle('EID PT Results', true);

        $queryOverAll = $db->select()->from(['s' => 'shipment'])
            ->joinLeft(['spm' => 'shipment_participant_map'], 'spm.shipment_id = s.shipment_id')
            ->joinLeft(['p' => 'participant'], 'p.participant_id = spm.participant_id')
            ->joinLeft(['c' => 'countries'], 'c.id = p.country', ['country_name' => 'iso_name'])
            ->joinLeft(['st' => 'r_site_type'], 'st.r_stid=p.site_type')
            ->joinLeft(['ntr' => 'r_response_not_tested_reasons'], 'ntr.ntr_id = spm.pt_not_tested_reason', ['ntTestedReason' => 'ntr.ntr_reason'])
            ->where('s.shipment_id = ?', $shipmentId);
        // Admin pages see every lab; a data manager sees only their own labs.
        $scopedDmId = Application_Service_Common::getScopedDmId();
        if ($scopedDmId !== null) {
            $queryOverAll = $queryOverAll
                ->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.participant_id=p.participant_id', [])
                ->where('pmm.dm_id = ?', $scopedDmId);
        }
        $resultOverAll = $db->fetchAll($queryOverAll);

        $row = 2; // $row 0 is already the column headings

        $schemeService = new Application_Service_Schemes();
        $extractionAssayList = $schemeService->getEidExtractionAssay();

        foreach ($resultOverAll as $rowOverAll) {
            //Zend_Debug::dump($rowOverAll);
            $row++;

            $queryResponse = $db->select()->from(['res' => 'response_result_eid'])
                ->joinLeft(['pr' => 'r_possibleresult'], 'res.reported_result=pr.id')
                ->where('res.shipment_map_id = ?', $rowOverAll['map_id']);
            $resultResponse = $db->fetchAll($queryResponse);

            $attributes = Pt_Commons_JsonUtility::safeDecode($rowOverAll['attributes']);
            $extractionAssay = $attributes['extraction_assay'] ?? '';
            $extraction = (array_key_exists($extractionAssay, $extractionAssayList)) ? $extractionAssayList[$extractionAssay] : '';
            // $detection = (array_key_exists($attributes['detection_assay'], $detectionAssayList)) ? $detectionAssayList[$attributes['detection_assay']] : "";
            // $sampleRehydrationDate = (isset($attributes['sample_rehydration_date'])) ? Pt_Commons_DateUtility::humanReadableDateFormat($attributes['sample_rehydration_date']) : "";

            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(1) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['unique_identifier'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(2) . $row)
                ->setValueExplicit(html_entity_decode($rowOverAll['first_name'] . ' ' . $rowOverAll['last_name'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(3) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['country_name'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(4) . $row)
                ->setValueExplicit(html_entity_decode(ucwords((string) ($rowOverAll['institute_name'] ?? '')), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(5) . $row)
                ->setValueExplicit(html_entity_decode(ucwords((string) ($rowOverAll['department_name'] ?? '')), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(6) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['region'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(7) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['site_type'] ?? ''), ENT_QUOTES, 'UTF-8'));

            $col = 8;

            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($extraction, ENT_QUOTES, 'UTF-8'));
            // $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
            //->setValueExplicit(html_entity_decode($detection, ENT_QUOTES, 'UTF-8'));

            $receiptDate = ($rowOverAll['shipment_receipt_date'] != '' && $rowOverAll['shipment_receipt_date'] != '0000-00-00' && $rowOverAll['shipment_receipt_date'] != '1970-01-01') ? Pt_Commons_DateUtility::humanReadableDateFormat($rowOverAll['shipment_receipt_date']) : '';
            $testDate = ($rowOverAll['shipment_test_date'] != '' && $rowOverAll['shipment_test_date'] != '0000-00-00' && $rowOverAll['shipment_test_date'] != '1970-01-01') ? Pt_Commons_DateUtility::humanReadableDateFormat($rowOverAll['shipment_test_date']) : '';
            $reportedDate = Pt_Commons_DateUtility::responseDateForDisplay($rowOverAll['shipment_test_report_date'] ?? null) ?? '';
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($receiptDate, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($testDate, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($reportedDate, ENT_QUOTES, 'UTF-8'));
            if ($rowOverAll['is_pt_test_not_performed'] == 'yes') {
                $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                    ->setValueExplicit(html_entity_decode('PT Test Not Performed', ENT_QUOTES, 'UTF-8'));
            } elseif ((isset($rowOverAll['shipment_test_date']) && $rowOverAll['shipment_test_date'] != '0000-00-00' && $rowOverAll['shipment_test_date'] != '')) {
                $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                    ->setValueExplicit(html_entity_decode('Responded', ENT_QUOTES, 'UTF-8'));
            } else {
                $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                    ->setValueExplicit(html_entity_decode('Not Responded', ENT_QUOTES, 'UTF-8'));
            }

            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['shipment_score'] ?? ''), ENT_QUOTES, 'UTF-8'));

            foreach ($resultResponse as $responseRow) {
                $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $row)
                    ->setValueExplicit(html_entity_decode((string) ($responseRow['response'] ?? ''), ENT_QUOTES, 'UTF-8'));
            }
            $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($reasonColumn) . $row)
                ->setValueExplicit(Application_Model_DbTable_ResponseNotTestedReasons::exportText($rowOverAll));
        }

        $queryReference = $db->select()->from(['res' => 'reference_result_eid'])
            ->joinLeft(['pr' => 'r_possibleresult'], 'res.reference_result=pr.id')
            ->where('res.shipment_id = ?', $shipmentId);
        $referenceresult = $db->fetchAll($queryReference);
        $nRow = 3;
        for ($i = 3; $i < $row; $i++) {
            $col = $colNumberforReference;
            foreach ($referenceresult as $referenceRow) {
                $firstSheet->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col++) . $nRow)
                    ->setValueExplicit(html_entity_decode($referenceRow['response'], ENT_QUOTES, 'UTF-8'));
            }
            $nRow++;
        }

        $firstSheet = $this->common->centerAndBoldRowInSheet($firstSheet, 'A1');
        $firstSheet = $this->common->applyBordersToSheet($firstSheet);
        $firstSheet = $this->common->setAllColumnWidthsInSheet($firstSheet, 20);

        Application_Model_DbTable_AuditLog::record('Downloaded DTS EID Excel report - ' . ($result['shipment_code'] ?? '?'), 'shipment', [
            'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $result['shipment_code'] ?? ''],
        ]);

        $excel->setActiveSheetIndex(0);

        Pt_Commons_SpreadsheetUtility::removeEmptyDefaultSheet($excel);
        $writer = IOFactory::createWriter($excel, 'Xlsx');
        $filename = $result['shipment_code'] . '-' . date('d-M-Y-H-i-s') . rand() . '.xlsx';
        $writer->save(TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $filename);
        return $filename;
    }

    public function fetchEidAssayByShipmentId($sid)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $totalSubquery = 'SELECT COUNT(*) FROM shipment_participant_map WHERE shipment_id = ' . $db->quote($sid);

        // --- Query 1: detection_assay ---
        $detectionQuery = $db->select()
            ->from(
                ['da' => 'r_eid_detection_assay'],
                [
                    'assay_name' => 'da.name',
                    'total_participated' => new Zend_Db_Expr('COUNT(spm.map_id)'),
                    'percentage' => new Zend_Db_Expr(
                        "ROUND((COUNT(spm.map_id) * 100.0) / NULLIF(($totalSubquery), 0), 2)"
                    ),
                ]
            )
            ->joinLeft(
                ['spm' => 'shipment_participant_map'],
                new Zend_Db_Expr(
                    "JSON_UNQUOTE(JSON_EXTRACT(spm.attributes, '$.detection_assay')) = da.id
                 AND spm.shipment_id = " . $db->quote($sid)
                ),
                []
            )
            ->where("da.status LIKE 'active'")
            ->group(['da.id', 'da.name']);

        // --- Query 2: extraction_assay ---
        $extractionQuery = $db->select()
            ->from(
                ['ea' => 'r_eid_extraction_assay'],
                [
                    'assay_name' => 'ea.name',
                    'total_participated' => new Zend_Db_Expr('COUNT(spm.map_id)'),
                    'percentage' => new Zend_Db_Expr(
                        "ROUND((COUNT(spm.map_id) * 100.0) / NULLIF(($totalSubquery), 0), 2)"
                    ),
                ]
            )
            ->joinLeft(
                ['spm' => 'shipment_participant_map'],
                new Zend_Db_Expr(
                    "JSON_UNQUOTE(JSON_EXTRACT(spm.attributes, '$.extraction_assay')) = ea.id
                 AND spm.shipment_id = " . $db->quote($sid)
                ),
                []
            )
            ->where("ea.status LIKE 'active'")
            ->group(['ea.id', 'ea.name']);

        // --- UNION both ---
        $unionSql = '(' . $detectionQuery->__toString() . ')'
            . ' UNION ALL '
            . '(' . $extractionQuery->__toString() . ')';

        return $db->fetchAll($unionSql);
    }
}
