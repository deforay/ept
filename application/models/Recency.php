<?php

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class Application_Model_Recency
{
    private $db = null;
    public $failureReason = [];
    public function __construct($db = null)
    {
        $this->db = $db;
    }

    public function evaluate($shipmentResult, $shipmentId)
    {

        $counter = 0;
        $maxScore = 0;
        $scoreHolder = [];
        $finalResult = null;
        $schemeService = new Application_Service_Schemes();

        $possibleResultsArray = $schemeService->getPossibleResults('recency');
        $possibleResults = [];
        foreach ($possibleResultsArray as $row) {
            $possibleResults[$row['result_code']] = $row['id'];
        }

        $recencyDocumentationScore = Pt_Commons_SchemeConfig::get('recency.documentationScore') ?? 10;
        $recencyPassPercentage = Pt_Commons_SchemeConfig::get('recency.passPercentage') ?? 100;

        Application_Service_Evaluation::clearExclusions($shipmentResult);

        foreach ($shipmentResult as $shipment) {
            Pt_Commons_MiscUtility::updateHeartbeat('shipment', 'shipment_id', $shipmentId);
            $shipment['is_excluded'] = 'no'; // setting it as no by default. It will become 'yes' if some condition matches.
            $lateResponse = false;

            // No response / could not test / late → EXCLUDED, never failed (shared rule).
            // Recency fetches results only inside the on-time block, so guard at the top.
            if (Application_Service_Evaluation::excludeNonResponder(Zend_Db_Table_Abstract::getDefaultAdapter(), $shipment)) {
                $shipment['is_excluded'] = 'yes';
            }

            if (!Application_Service_Evaluation::isLateResponse($shipment)) {

                $attributes = Pt_Commons_JsonUtility::safeDecode($shipment['attributes']);
                $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($shipment['shipment_attributes']);
                $results = $schemeService->getRecencySamples($shipmentId, $shipment['participant_id']);

                $documentationScoreArray = $this->getDocumentationScore($results, $attributes, $shipmentAttributes);
                $documentationScore = $documentationScoreArray['documentationScore'];

                $totalScore = 0;
                $maxScore = 0;
                $mandatoryResult = '';
                $scoreResult = '';
                $this->failureReason = [];

                foreach ($results as $result) {

                    $controlLine = strtolower($result['control_line']);
                    $verificationLine = strtolower($result['diagnosis_line']);
                    $longtermLine = strtolower($result['longterm_line']);

                    // CHECK 1: RTRI Final Interpretation Correctness
                    // matching reported and reference results
                    if (isset($result['reported_result']) && $result['reported_result'] != null) {
                        if ($result['reference_result'] == $result['reported_result']) {
                            $score = 'Pass';
                        } else {
                            if ($result['sample_score'] > 0) {
                                $this->failureReason[] = [
                                    'warning' => 'Final interpretation for sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> reported wrongly',
                                    'correctiveAction' => 'Final interpretation not matching with the expected results. Please review the RTRI SOP and/or job aide to ensure test procedures are followed and  interpretation of results are reported accurately.',
                                ];
                            }
                            $score = 'Fail';
                        }
                    } else {
                        $score = 'Fail';
                    }
                    if (0 == $result['control']) {
                        $maxScore += $result['sample_score'];
                    }

                    // CHECK 2: RTRI Algorithm Correctness
                    $isAlgoWrong = false;

                    if (empty($controlLine) && empty($verificationLine) && empty($longtermLine)) {
                        $isAlgoWrong = true;
                    } elseif (empty($controlLine) || $controlLine == 'absent') {
                        $isAlgoWrong = true;
                    }
                    // elseif ($verificationLine == 'absent') {
                    //     $isAlgoWrong = true;
                    // }

                    // if final result was expected as Negative
                    if (isset($possibleResults['N']) && $result['reference_result'] == $possibleResults['N']) {
                        if ($controlLine == 'present' && $verificationLine == 'absent' && $longtermLine == 'absent') {
                        } else {
                            $isAlgoWrong = true;
                        }
                    }

                    // if final result was expected as Recent
                    if (isset($possibleResults['R']) && $result['reference_result'] == $possibleResults['R']) {
                        if ($controlLine == 'present' && $verificationLine == 'present' && $longtermLine == 'absent') {
                        } else {
                            $isAlgoWrong = true;
                        }
                    }

                    // if final result was expected as Long term
                    if (isset($possibleResults['LT']) && $result['reference_result'] == $possibleResults['LT']) {
                        if ($controlLine == 'present' && $verificationLine == 'present' && $longtermLine == 'present') {
                        } else {
                            $isAlgoWrong = true;
                        }
                    }
                    if ($isAlgoWrong) {
                        $score = 'Fail';
                        $this->failureReason[] = [
                            'warning' => 'Algorithm reported wrongly for sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong>',
                            'correctiveAction' => 'Identification of the presence or absence of RTRI lines/bands do not match the Final Interpretation reported. Please follow the RTRI SOP and/or job aide to report the presence or absence of RTRI lines/bands correctly.',
                        ];
                    }

                    if (0 == $result['control'] && $score == 'Pass') {
                        $totalScore += $result['sample_score'];
                    }

                    if ($score == 'Fail' || (!isset($result['reported_result']) || $result['reported_result'] == '' || $result['reported_result'] == null) || ($result['reference_result'] != $result['reported_result'])) {
                        $this->db->update('response_result_recency', ['calculated_score' => 'Fail'], ['shipment_map_id = ?' => $result['map_id'], 'sample_id = ?' => $result['sample_id']]);
                    } else {
                        $this->db->update('response_result_recency', ['calculated_score' => 'Pass'], ['shipment_map_id = ?' => $result['map_id'], 'sample_id = ?' => $result['sample_id']]);
                    }
                }

                $configuredDocScore = ((isset($recencyDocumentationScore) && $recencyDocumentationScore != '' && $recencyDocumentationScore != null) ? $recencyDocumentationScore : 10);

                // Response Score
                if ($maxScore == 0 || $totalScore == 0) {
                    $responseScore = 0;
                } else {
                    $responseScore = round(($totalScore / $maxScore) * 100 * (100 - $configuredDocScore) / 100, 2);
                }

                $grandTotal = ($responseScore + $documentationScore);
                if ($grandTotal < $recencyPassPercentage) {
                    $scoreResult = 'Fail';
                    $this->failureReason[] = [
                        'warning' => 'Participant did not meet the score criteria (Participant Score is <strong>' . $grandTotal . '</strong> and Required Score is <strong>' . $recencyPassPercentage . '</strong>)',
                        'correctiveAction' => 'Participant did not meet the score criteria (Participant Score is <strong>' . $grandTotal . '</strong> and Required Score is <strong>' . $recencyPassPercentage . '</strong>)',
                    ];
                    $correctiveActionList[] = 15;
                } else {
                    $scoreResult = 'Pass';
                }

                if (!empty($documentationScoreArray['failureReasons'])) {
                    $this->failureReason = array_merge($this->failureReason, $documentationScoreArray['failureReasons']);
                }

                // echo "<pre>";
                // var_dump($this->failureReason);
                // echo "</pre>";

                // if we are excluding this result, then let us not give pass/fail
                if ($shipment['is_excluded'] == 'yes' || $shipment['is_pt_test_not_performed'] == 'yes') {
                    $finalResult = '';
                    $totalScore = 0;
                    $shipmentResult[$counter]['shipment_score'] = $responseScore = 0;
                    // An excluded response earns no documentation points either.
                    $shipmentResult[$counter]['documentation_score'] = $documentationScore = 0;
                    $shipmentResult[$counter]['display_result'] = '';
                    //$shipmentResult[$counter]['is_followup'] = 'yes';
                    $shipmentResult[$counter]['is_excluded'] = 'yes';
                    // The scoring findings do not apply to a response that is not scored.
                    $this->failureReason = [[
                        'warning' => 'Excluded from Evaluation',
                    ]];
                    $finalResult = 3;
                    $shipmentResult[$counter]['final_result'] = $finalResult;
                    $shipmentResult[$counter]['failure_reason'] = $this->failureReason = json_encode($this->failureReason);
                } else {
                    $shipment['is_excluded'] = 'no';

                    // if any of the results have failed, then the final result is fail
                    if ($scoreResult == 'Fail' || $mandatoryResult == 'Fail') {
                        $finalResult = 2;
                    } else {
                        $finalResult = 1;
                    }
                    $shipmentResult[$counter]['shipment_score'] = $responseScore = round($responseScore, 2);
                    $shipmentResult[$counter]['documentation_score'] = $documentationScore;
                    $scoreHolder[$shipment['map_id']] = ($responseScore + $documentationScore);
                    $shipmentResult[$counter]['max_score'] = 100; //$maxScore;
                    $shipmentResult[$counter]['final_result'] = $finalResult;

                    $fRes = $this->db->fetchCol($this->db->select()->from('r_results', ['result_name'])->where('result_id = ?', $finalResult));

                    $shipmentResult[$counter]['display_result'] = $fRes[0];
                    $shipmentResult[$counter]['failure_reason'] = $this->failureReason = json_encode($this->failureReason);
                }
                /* Manual result override changes */
                if (isset($shipment['manual_override']) && $shipment['manual_override'] == 'yes') {
                    $sql = $this->db->select()->from('shipment_participant_map')->where('map_id = ?', $shipment['map_id']);
                    $shipmentOverall = $this->db->fetchRow($sql);
                    if (!empty($shipmentOverall)) {
                        $shipmentResult[$counter]['shipment_score'] = $shipmentOverall['shipment_score'];
                        $shipmentResult[$counter]['documentation_score'] = $shipmentOverall['documentation_score'];
                        if (!isset($shipmentOverall['final_result']) || $shipmentOverall['final_result'] == '') {
                            $shipmentOverall['final_result'] = 2;
                        }
                        $fRes = $this->db->fetchCol($this->db->select()->from('r_results', ['result_name'])->where('result_id = ?', $shipmentOverall['final_result']));
                        $shipmentResult[$counter]['display_result'] = $fRes[0];
                        $this->db->update('shipment_participant_map', ['shipment_score' => $shipmentOverall['shipment_score'], 'documentation_score' => $shipmentOverall['documentation_score'], 'final_result' => $shipmentOverall['final_result']], ['map_id = ?' => $shipment['map_id']]);
                    }
                } else {
                    // let us update the total score in DB
                    $this->db->update('shipment_participant_map', ['shipment_score' => $responseScore, 'documentation_score' => $documentationScore, 'final_result' => $finalResult, 'failure_reason' => $this->failureReason], ['map_id = ?' => $shipment['map_id']]);
                }
                //$counter++;
            } else {
                // Not scored, because it came after the deadline: exclude it, as custom tests do.
                $shipment['is_excluded'] = 'yes';
                $failureReason = json_encode([[
                    'warning' => 'Response was submitted after the last response date.',
                ]]);
                $this->db->update('shipment_participant_map', ['failure_reason' => $failureReason], ['map_id = ?' => $shipment['map_id']]);
                $lateResponse = true;
            }
            Application_Service_Evaluation::saveExclusion($shipment);
            // The returned row shows what evaluation saved, including a status that
            // the shared rule restored.
            $saved = $this->db->fetchRow(
                $this->db->select()->from('shipment_participant_map', ['final_result', 'is_excluded', 'shipment_score', 'documentation_score', 'failure_reason', 'response_status', 'is_response_late'])
                    ->where('map_id = ?', $shipment['map_id'])
            );
            if ($saved) {
                $shipmentResult[$counter] = $saved + ($lateResponse ? ['display_result' => ''] : []) + $shipmentResult[$counter];
            }
            $counter++;
        }

        if (count($scoreHolder) > 0) {
            $averageScore = round(array_sum($scoreHolder) / count($scoreHolder), 2);
        } else {
            $averageScore = 0;
        }

        // Participant scores are stored as a percentage, so the shipment's maximum is 100.
        // Summary reports compare each lab's score with it to count full scores.
        $this->db->update('shipment', ['max_score' => 100, 'average_score' => $averageScore, 'status' => 'evaluated'], ['shipment_id = ?' => $shipmentId]);

        return $shipmentResult;
    }

    // public function getSampleScore()
    // {
    //     $sampleScore = 0;
    //     return $sampleScore;
    // }

    public function getDocumentationScore($results, $attributes, $shipmentAttributes)
    {

        $failureReasonsArray = [];

        $recencyDocumentationScore = Pt_Commons_SchemeConfig::get('recency.documentationScore') ?? 10;

        //Let us now calculate documentation score
        $documentationScore = 0;
        $documentationPercentage = !empty($recencyDocumentationScore) ? $recencyDocumentationScore : 10;

        if (empty($shipmentAttributes['sampleType'])) {
            $shipmentAttributes['sampleType'] = 'dried'; // in case sampleType is not set, we will treat it as dried
        }

        if (isset($shipmentAttributes['sampleType']) && $shipmentAttributes['sampleType'] == 'dried') {
            // for Dried Samples, we will have rehydration as one of the documentation scores
            $documentationScorePerItem = ($documentationPercentage / 5);
        } else {
            // for Non Dried Samples, we will NOT have rehydration documentation scores
            // there are 2 conditions for rehydration so 5 - 2 = 3
            $documentationScorePerItem = ($documentationPercentage / 3);
        }

        // D.1
        if (isset($results[0]['shipment_receipt_date']) && strtolower($results[0]['shipment_receipt_date']) != '') {
            $documentationScore += $documentationScorePerItem;
        } else {
            $failureReasonsArray[] = [
                'warning' => 'Panel Receipt date not provided',
                'correctiveAction' => 'Review and refer to SOP for testing. Panel Receipt Date needs to be provided.',
            ];
        }

        //D.3
        if (isset($shipmentAttributes['sampleType']) && $shipmentAttributes['sampleType'] == 'dried') {
            // Only for Dried Samples we will check Sample Rehydration
            if (isset($attributes['sample_rehydration_date']) && trim($attributes['sample_rehydration_date']) != '') {
                $documentationScore += $documentationScorePerItem;
            } else {
                $failureReasonsArray[] = [
                    'warning' => 'Specimen Rehydration date not provided',
                    'correctiveAction' => 'Review and refer to National SOP for testing.  Specimen Rehydration date needs to be provided.',
                ];
            }
        }

        //D.5
        if (isset($results[0]['shipment_test_date']) && trim($results[0]['shipment_test_date']) != '') {
            $documentationScore += $documentationScorePerItem;
        } else {
            $failureReasonsArray[] = [
                'warning' => 'Panel test date not provided',
                'correctiveAction' => 'Review and refer to National SOP for testing. Panel test date needs to be provided.',
            ];
        }

        //D.7
        if (isset($shipmentAttributes['sampleType']) && $shipmentAttributes['sampleType'] == 'dried') {

            // Only for Dried samples we will do this check

            // Testing should be done within 24*($sampleRehydrateDays) hours of rehydration.
            $rehydratedOn = trim((string) ($attributes['sample_rehydration_date'] ?? ''));
            $testedOn = trim((string) ($results[0]['shipment_test_date'] ?? ''));
            // null when either date is missing. A missing date never counts as tested in time.
            $daysToTest = ($rehydratedOn !== '' && $testedOn !== '')
                ? (new DateTime($rehydratedOn))->diff(new DateTime($testedOn))->days
                : null;

            $recencySampleRehydrateDays = Pt_Commons_SchemeConfig::get('recency.sampleRehydrateDays') ?? 1;

            // we can allow testers to test upto sampleRehydrateDays or sampleRehydrateDays + 1
            if ($daysToTest === null || $daysToTest < $recencySampleRehydrateDays || $daysToTest > ($recencySampleRehydrateDays + 1)) {
                $failureReasonsArray[] = [
                    'warning' => 'Testing not done within specified time of rehydration as per SOP.',
                    'correctiveAction' => 'Review and refer to National SOP for testing. Testing should be done within specified time of rehydration.',
                ];
            } else {
                $documentationScore += $documentationScorePerItem;
            }
        }

        //D.8
        if (isset($results[0]['supervisor_approval']) && strtolower($results[0]['supervisor_approval']) == 'yes' && trim($results[0]['participant_supervisor']) != '') {
            $documentationScore += $documentationScorePerItem;
        } else {
            $failureReasonsArray[] = [
                'warning' => 'Supervisor approval not recorded',
                'correctiveAction' => 'Review and refer to National SOP for testing. Supervisor approval is mandatory',
            ];
        }
        return ['documentationScore' => $documentationScore, 'failureReasons' => $failureReasonsArray];
    }

    public function generateRecencyExcelReport($shipmentId)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $excel = new Spreadsheet();

        $borderStyle = [
            'font' => [
                'bold' => true,
                'size' => 12,
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
            ],
            'borders' => [
                'outline' => [
                    'style' => Border::BORDER_THIN,
                ],
            ],
        ];
        $patientResponseColor = [
            'fill' => [
                'type' => Fill::FILL_SOLID,
                'color' => ['rgb' => '18bc9c'],
            ],
        ];
        $referenceColor = [
            'fill' => [
                'type' => Fill::FILL_SOLID,
                'color' => ['rgb' => 'F0E68C'],
            ],
        ];

        $query = $db->select()->from('shipment')
            ->where('shipment_id = ?', $shipmentId);
        $result = $db->fetchRow($query);

        $refQuery = $db->select()->from(['refRes' => 'reference_result_recency'])
            ->joinLeft(['pr' => 'r_possibleresult'], 'refRes.reference_result=pr.id')
            ->where('refRes.shipment_id = ?', $shipmentId);
        $refResult = $db->fetchAll($refQuery);

        $firstSheet = new Worksheet($excel, 'Recency PT Results');
        $excel->addSheet($firstSheet, 0);

        $firstSheet->mergeCells('A1:A2');
        $firstSheet->getCell('A1')->setValue(html_entity_decode('Lab ID', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('A1:A2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('B1:B2');
        $firstSheet->getCell('B1')->setValue(html_entity_decode('Lab Name', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('B1:B2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('C1:C2');
        $firstSheet->getCell('C1')->setValue(html_entity_decode('Institute', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('C1:C2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('D1:D2');
        $firstSheet->getCell('D1')->setValue(html_entity_decode('Department', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('D1:D2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('E1:E2');
        $firstSheet->getCell('E1')->setValue(html_entity_decode('Region', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('E1:E2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('F1:F2');
        $firstSheet->getCell('F1')->setValue(html_entity_decode('Site Type', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('F1:F2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('G1:G2');
        $firstSheet->getCell('G1')->setValue(html_entity_decode('Sample Rehydration Date', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('G1:G2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('H1:H2');
        $firstSheet->getCell('H1')->setValue(html_entity_decode('Recency Assay', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('H1:H2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('I1:I2');
        $firstSheet->getCell('I1')->setValue(html_entity_decode('Recency Assay Lot No', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('I1:I2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('J1:J2');
        $firstSheet->getCell('J1')->setValue(html_entity_decode('Date Received', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('J1:J2')->applyFromArray($borderStyle, true);

        $firstSheet->mergeCells('K1:K2');
        $firstSheet->getCell('K1')->setValue(html_entity_decode('Date Tested', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle('K1:K2')->applyFromArray($borderStyle, true);

        $firstSheet->getDefaultRowDimension()->setRowHeight(15);

        $colNameCount = 11;
        $cellName1 = $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount + 1) . '1')
            ->getColumn();

        foreach ($refResult as $refRow) {
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount + 1) . 2)
                ->setValueExplicit(html_entity_decode($refRow['sample_label'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount + 1) . 2)->applyFromArray($borderStyle, true);
            $colNameCount++;
        }

        $cellName2 = $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount - 2) . '1')
            ->getColumn();
        $firstSheet->mergeCells($cellName1 . '1:' . $cellName2 . '1');
        $firstSheet->getCell($cellName1 . '1')->setValue(html_entity_decode('PARTICIPANT RESPONSE', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle($cellName1 . '1:' . $cellName2 . '1')->applyFromArray($borderStyle, true);
        $firstSheet->getStyle($cellName1 . '1:' . $cellName2 . '2')->applyFromArray($patientResponseColor, true);

        $cellName3 = $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount + 1) . '1')
            ->getColumn();
        foreach ($refResult as $refRow) {
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount + 1) . 2)
                ->setValueExplicit(html_entity_decode($refRow['sample_label'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount + 1) . 2)->applyFromArray($borderStyle, true);
            $colNameCount++;
        }
        $cellName4 = $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount - 2) . '1')
            ->getColumn();
        $firstSheet->mergeCells($cellName3 . '1:' . $cellName4 . '1');
        $firstSheet->getCell($cellName3 . '1')->setValue(html_entity_decode('REFERENCE RESULTS', ENT_QUOTES, 'UTF-8'));
        $firstSheet->getStyle($cellName3 . '1:' . $cellName4 . '1')->applyFromArray($borderStyle, true);
        $firstSheet->getStyle($cellName3 . '1:' . $cellName4 . '2')->applyFromArray($referenceColor, true);

        $firstSheet->setTitle('Recency PT Results', true);

        $queryOverAll = $db->select()->from(['s' => 'shipment'])
            ->joinLeft(['spm' => 'shipment_participant_map'], 'spm.shipment_id = s.shipment_id')
            ->joinLeft(['p' => 'participant'], 'p.participant_id = spm.participant_id')
            ->joinLeft(['st' => 'r_site_type'], 'st.r_stid=p.site_type')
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
        $assayList = $schemeService->getRecencyAssay();

        foreach ($resultOverAll as $rowOverAll) {
            //Zend_Debug::dump($rowOverAll);
            $row++;

            $queryResponse = $db->select()->from(['res' => 'response_result_recency'])
                ->joinLeft(['pr' => 'r_possibleresult'], 'res.reported_result=pr.id')
                ->where('res.shipment_map_id = ?', $rowOverAll['map_id']);
            $resultResponse = $db->fetchAll($queryResponse);

            $rqResponse = $db->select()->from(['ref' => 'reference_result_recency'])
                ->joinLeft(['pr' => 'r_possibleresult'], 'ref.reference_result=pr.id')
                ->where('ref.shipment_id = ?', $shipmentId);
            $refResponse = $db->fetchAll($rqResponse);

            $attributes = Pt_Commons_JsonUtility::safeDecode($rowOverAll['attributes']);
            // A lab with no response has no attributes.
            $extraction = $assayList[$attributes['recency_assay'] ?? ''] ?? '';
            $assayLot = $attributes['recency_assay_lot_no'] ?? '';
            $sampleRehydrationDate = (isset($attributes['sample_rehydration_date'])) ? Pt_Commons_DateUtility::humanReadableDateFormat($attributes['sample_rehydration_date']) : '';

            $firstSheet->getCell(Coordinate::stringFromColumnIndex(1) . $row)
                ->setValueExplicit(html_entity_decode($rowOverAll['unique_identifier'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(2) . $row)
                ->setValueExplicit(html_entity_decode($rowOverAll['first_name'] . ' ' . $rowOverAll['last_name'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(3) . $row)
                ->setValueExplicit(html_entity_decode(ucwords($rowOverAll['institute_name']), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(4) . $row)
                ->setValueExplicit(html_entity_decode(ucwords($rowOverAll['department_name']), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(5) . $row)
                ->setValueExplicit(html_entity_decode($rowOverAll['region'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(6) . $row)
                ->setValueExplicit(html_entity_decode($rowOverAll['site_type'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(7) . $row)
                ->setValueExplicit(html_entity_decode($sampleRehydrationDate, ENT_QUOTES, 'UTF-8'));

            $col = 7;

            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($extraction, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($assayLot, ENT_QUOTES, 'UTF-8'));

            $receiptDate = ($rowOverAll['shipment_receipt_date'] != '' && $rowOverAll['shipment_receipt_date'] != '0000-00-00' && $rowOverAll['shipment_receipt_date'] != '1970-01-01') ? Pt_Commons_DateUtility::humanReadableDateFormat($rowOverAll['shipment_receipt_date']) : '';
            $testDate = ($rowOverAll['shipment_test_date'] != '' && $rowOverAll['shipment_test_date'] != '0000-00-00' && $rowOverAll['shipment_test_date'] != '1970-01-01') ? Pt_Commons_DateUtility::humanReadableDateFormat($rowOverAll['shipment_test_date']) : '';
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($receiptDate, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($testDate, ENT_QUOTES, 'UTF-8'));

            foreach ($resultResponse as $responseRow) {
                $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                    ->setValueExplicit(html_entity_decode($responseRow['response'], ENT_QUOTES, 'UTF-8'));
            }
            foreach ($refResponse as $responseRow) {
                $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                    ->setValueExplicit(html_entity_decode($responseRow['response'], ENT_QUOTES, 'UTF-8'));
            }
        }

        //<------------ Participant List Details Start -----

        $headings = [Pt_Commons_TranslateUtility::safeTranslate('Participant Code'), Pt_Commons_TranslateUtility::safeTranslate('Participant Name'), Pt_Commons_TranslateUtility::safeTranslate('Institute Name'), Pt_Commons_TranslateUtility::safeTranslate('Department'), Pt_Commons_TranslateUtility::safeTranslate('Country'), Pt_Commons_TranslateUtility::safeTranslate('Address'), Pt_Commons_TranslateUtility::safeTranslate('Province'), Pt_Commons_TranslateUtility::safeTranslate('District'), Pt_Commons_TranslateUtility::safeTranslate('City'), Pt_Commons_TranslateUtility::safeTranslate('Facility Telephone'), Pt_Commons_TranslateUtility::safeTranslate('Email')];

        $sheet = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($excel, 'Participant List');
        $excel->addSheet($sheet, 1);
        $sheet->setTitle('Participant List', true);

        $sql = $db->select()->from(['s' => 'shipment'], ['s.shipment_id', 's.shipment_code', 's.number_of_samples'])
            ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id=s.shipment_id', ['sp.map_id', 'sp.participant_id', 'sp.attributes', 'sp.shipment_test_date', 'sp.shipment_receipt_date', 'sp.shipment_test_report_date', 'sp.supervisor_approval', 'sp.participant_supervisor', 'sp.shipment_score', 'sp.documentation_score', 'sp.final_result', 'sp.user_comment', 'sp.is_pt_test_not_performed', 'sp.pt_test_not_performed_comments'])
            ->joinLeft(['ntr' => 'r_response_not_tested_reasons'], 'ntr.ntr_id = sp.pt_not_tested_reason', ['ntTestedReason' => 'ntr.ntr_reason'])
            ->joinLeft(['rr' => 'r_results'], 'rr.result_id = sp.final_result', ['rr.result_name'])
            ->join(['p' => 'participant'], 'p.participant_id=sp.participant_id', ['p.unique_identifier', 'p.institute_name', 'p.department_name', 'p.lab_name', 'p.region', 'p.first_name', 'p.last_name', 'p.address', 'p.city', 'p.mobile', 'p.email', 'p.status', 'province' => 'p.state', 'p.district'])
            ->joinLeft(['pmp' => 'participant_manager_map'], 'pmp.participant_id=p.participant_id', ['pmp.dm_id'])
            ->joinLeft(['dm' => 'data_manager'], 'dm.dm_id=pmp.dm_id', ['dm.institute', 'dataManagerFirstName' => 'dm.first_name', 'dataManagerLastName' => 'dm.last_name'])
            ->joinLeft(['c' => 'countries'], 'c.id=p.country', ['iso_name'])
            ->joinLeft(['st' => 'r_site_type'], 'st.r_stid=p.site_type', ['st.site_type'])
            ->joinLeft(['en' => 'enrollments'], 'en.participant_id=p.participant_id', ['en.enrolled_on'])
            ->where('s.shipment_id = ?', $shipmentId)
            ->group(['sp.map_id']);
        // Admin pages see every lab; a data manager sees only their own labs.
        $scopedDmId = Application_Service_Common::getScopedDmId();
        if ($scopedDmId !== null) {
            $sql = $sql
                ->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.participant_id=p.participant_id', ['pmm.dm_id'])
                ->where('pmm.dm_id = ?', $scopedDmId);
        }
        $shipmentResult = $db->fetchAll($sql);
        $colNo = 0;
        $currentRow = 1;
        $sheet->getDefaultColumnDimension()->setWidth(24);
        $sheet->getDefaultRowDimension()->setRowHeight(18);

        foreach ($headings as $value) {
            $sheet->getCell(Coordinate::stringFromColumnIndex($colNo + 1) . $currentRow)
                ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
            // $sheet->getStyle(Coordinate::stringFromColumnIndex($colNo) . $currentRow)->getFont()->setBold(true);
            $cellName = $sheet->getCell(Coordinate::stringFromColumnIndex($colNo + 1) . $currentRow)
                ->getColumn();
            $sheet->getStyle($cellName . $currentRow)->applyFromArray($borderStyle, true);
            $colNo++;
        }

        if (isset($shipmentResult) && count($shipmentResult) > 0) {
            $currentRow += 1;
            foreach ($shipmentResult as $key => $aRow) {
                if ($result['scheme_type'] == 'recency') {
                    $resQuery = $db->select()->from(['rrr' => 'response_result_recency'])
                        ->joinLeft(['r' => 'r_possibleresult'], 'r.id=rrr.reported_result', ['finalResult' => 'r.response'])
                        ->where('rrr.shipment_map_id = ?', $aRow['map_id']);
                    $shipmentResult[$key]['response'] = $db->fetchAll($resQuery);
                }

                $sheet->getCell(Coordinate::stringFromColumnIndex(1) . $currentRow)
                    ->setValueExplicit(ucwords($aRow['unique_identifier']));
                $sheet->getCell(Coordinate::stringFromColumnIndex(2) . $currentRow)
                    ->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(3) . $currentRow)
                    ->setValueExplicit($aRow['institute_name']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(4) . $currentRow)
                    ->setValueExplicit($aRow['department_name']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(5) . $currentRow)
                    ->setValueExplicit($aRow['iso_name']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(6) . $currentRow)
                    ->setValueExplicit($aRow['address']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(7) . $currentRow)
                    ->setValueExplicit($aRow['province']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(8) . $currentRow)
                    ->setValueExplicit($aRow['district']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(9) . $currentRow)
                    ->setValueExplicit($aRow['city']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(10) . $currentRow)
                    ->setValueExplicit($aRow['mobile']);
                $sheet->getCell(Coordinate::stringFromColumnIndex(11) . $currentRow)
                    ->setValueExplicit(strtolower($aRow['email']));

                for ($i = 0; $i <= 11; $i++) {
                    $cellName = $sheet->getCell(Coordinate::stringFromColumnIndex($i + 1) . $currentRow)
                        ->getColumn();
                    $sheet->getStyle($cellName . $currentRow)->applyFromArray($borderStyle, true);
                }

                $currentRow++;
            }
        }

        //------------- Participant List Details End ------>
        //<-------- Second sheet start
        $reportHeadings = [Pt_Commons_TranslateUtility::safeTranslate('Participant Code'), Pt_Commons_TranslateUtility::safeTranslate('Participant Name'), Pt_Commons_TranslateUtility::safeTranslate('Point of Contact'), Pt_Commons_TranslateUtility::safeTranslate('Region'), Pt_Commons_TranslateUtility::safeTranslate('Shipment Receipt Date'), Pt_Commons_TranslateUtility::safeTranslate('Sample Rehydration Date'), Pt_Commons_TranslateUtility::safeTranslate('Testing Date'), Pt_Commons_TranslateUtility::safeTranslate('Date Reported')];

        // Each sample has four columns, in the order the rows below write them.
        $sampleColumns = [Pt_Commons_TranslateUtility::safeTranslate('Control Line'), Pt_Commons_TranslateUtility::safeTranslate('Verification Line'), Pt_Commons_TranslateUtility::safeTranslate('Long Term Line'), Pt_Commons_TranslateUtility::safeTranslate('Final Result')];
        $firstSampleColumn = count($reportHeadings) + 1;
        $numberOfSamples = (int) $result['number_of_samples'];
        for ($i = 0; $i < $numberOfSamples; $i++) {
            array_push($reportHeadings, ...$sampleColumns);
        }
        array_push($reportHeadings, Pt_Commons_TranslateUtility::safeTranslate('Comments'), Pt_Commons_TranslateUtility::safeTranslate('Not Tested Reason'));
        $n = $reasonColumn = count($reportHeadings);

        $sheet = new Worksheet($excel, 'Results Reported');
        $excel->addSheet($sheet, 2);
        $sheet->setTitle('Results Reported', true);
        $sheet->getDefaultColumnDimension()->setWidth(24);
        $sheet->getDefaultRowDimension()->setRowHeight(18);

        $currentRow = 2;
        $yellow = 'FFFFFF00';
        foreach ($reportHeadings as $index => $value) {
            $cell = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->getCell($cell . $currentRow)->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
            $sheet->getStyle($cell . $currentRow)->getFont()->setBold(true);
            $sheet->getStyle($cell . $currentRow)->applyFromArray($borderStyle, true);
            $sheet->getStyle($cell . '3')->applyFromArray($borderStyle, true);
            $sheet->getStyle($cell . '3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFA0A0A0');
            $sheet->getStyle($cell . '3')->getFont()->getColor()->setARGB($yellow);
        }

        // Row 1 names the sample over its four columns.
        $samples = array_values($this->addRecencySampleNameInArray($shipmentId));
        for ($i = 0; $i < $numberOfSamples; $i++) {
            $groupStart = $firstSampleColumn + ($i * count($sampleColumns));
            $first = Coordinate::stringFromColumnIndex($groupStart);
            $last = Coordinate::stringFromColumnIndex($groupStart + count($sampleColumns) - 1);
            $sheet->mergeCells($first . '1:' . $last . '1');
            $sheet->getCell($first . '1')->setValueExplicit(html_entity_decode((string) ($samples[$i] ?? ''), ENT_QUOTES, 'UTF-8'));
            $sheet->getStyle($first . '1:' . $last . '1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB($yellow);
            $sheet->getStyle($first . '1:' . $last . '1')->applyFromArray($borderStyle, true);
            $sheet->getStyle($first . '2:' . $last . '2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB($yellow);
        }

        $sheet->getStyle('A2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
        $sheet->getStyle('B2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
        $sheet->getStyle('C2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
        $sheet->getStyle('D2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');

        //$sheet->getStyle("D2")->getFill()->setFillType(PHPExcel_Style_Fill::FILL_SOLID)->getStartColor()->setARGB('#A7A7A7');
        //$sheet->getStyle("E2")->getFill()->setFillType(PHPExcel_Style_Fill::FILL_SOLID)->getStartColor()->setARGB('#A7A7A7');
        //$sheet->getStyle("F2")->getFill()->setFillType(PHPExcel_Style_Fill::FILL_SOLID)->getStartColor()->setARGB('#A7A7A7');

        $sheet->getCell(Coordinate::stringFromColumnIndex($n + 1) . 3);
        //$sheet->getStyle('A3:'.$cellName.'3')->getFill()->setFillType(\PHPExcel_Style_Fill::FILL_SOLID)->getStartColor()->setARGB('#969696');
        //$sheet->getStyle('A3:'.$cellName.'3')->applyFromArray($borderStyle);

        //<-------- Sheet three heading -------
        $sheetThree = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($excel, 'Panel Score');
        $excel->addSheet($sheetThree, 3);
        $sheetThree->setTitle('Panel Score', true);
        $sheetThree->getDefaultColumnDimension()->setWidth(20);
        $sheetThree->getDefaultRowDimension()->setRowHeight(18);
        // The sample labels sit after the two participant columns - the data rows below
        // write participant code + name first. addRecencySampleNameInArray() returns just
        // the labels (its other caller wants them on their own), so merge rather than assign.
        $panelScoreHeadings = [Pt_Commons_TranslateUtility::safeTranslate('Participant Code'), Pt_Commons_TranslateUtility::safeTranslate('Participant Name')];
        $panelScoreHeadings = array_merge($panelScoreHeadings, $this->addRecencySampleNameInArray($shipmentId));
        array_push($panelScoreHeadings, Pt_Commons_TranslateUtility::safeTranslate('Test# Correct'), Pt_Commons_TranslateUtility::safeTranslate('% Correct'));
        $sheetThreeColNo = 0;
        $sheetThreeRow = 1;
        $panelScoreHeadingCount = count($panelScoreHeadings);
        $sheetThreeColor = 1 + $result['number_of_samples'];
        foreach ($panelScoreHeadings as $sheetThreeHK => $value) {
            $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeColNo + 1) . $sheetThreeRow)
                ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
            $sheetThree->getStyle(Coordinate::stringFromColumnIndex($sheetThreeColNo + 1) . $sheetThreeRow, null, null)->getFont()->setBold(true);
            $cellName = $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeColNo + 1) . $sheetThreeRow)
                ->getColumn();
            $sheetThree->getStyle($cellName . $sheetThreeRow)->applyFromArray($borderStyle, true);

            if ($sheetThreeHK > 1 && $sheetThreeHK <= $sheetThreeColor) {
                $cellName = $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeColNo + 1) . $sheetThreeRow)
                    ->getColumn();
                $sheetThree->getStyle($cellName . $sheetThreeRow)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
            }

            $sheetThreeColNo++;
        }
        //---------- Sheet Three heading ------->
        //<-------- Document Score Sheet Heading (Sheet Four)-------

        if ($result['scheme_type'] == 'recency') {
            $recencyDocumentationScore = Pt_Commons_SchemeConfig::get('recency.documentationScore') ?? 10;
            $documentationScorePerItem = ($recencyDocumentationScore > 0) ? ($recencyDocumentationScore / 5) : 0;
        }

        $docScoreSheet = new Worksheet($excel, 'Documentation Score');
        $excel->addSheet($docScoreSheet, 4);
        $docScoreSheet->setTitle('Documentation Score', true);
        $docScoreSheet->getDefaultColumnDimension()->setWidth(20);
        //$docScoreSheet->getDefaultRowDimension()->setRowHeight(20);
        $docScoreSheet->getDefaultRowDimension()->setRowHeight(25);

        $docScoreHeadings = [Pt_Commons_TranslateUtility::safeTranslate('Participant Code'), Pt_Commons_TranslateUtility::safeTranslate('Participant Name'), Pt_Commons_TranslateUtility::safeTranslate('Supervisor signature'), Pt_Commons_TranslateUtility::safeTranslate('Panel Receipt Date'), Pt_Commons_TranslateUtility::safeTranslate('Rehydration Date'), Pt_Commons_TranslateUtility::safeTranslate('Tested Date'), Pt_Commons_TranslateUtility::safeTranslate('Rehydration Test In Specified Time'), Pt_Commons_TranslateUtility::safeTranslate('Documentation Score %')];

        $docScoreSheetCol = 0;
        $docScoreRow = 1;
        $docScoreHeadingsCount = count($docScoreHeadings);
        foreach ($docScoreHeadings as $sheetThreeHK => $value) {
            $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreSheetCol + 1) . $docScoreRow)
                ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
            $docScoreSheet->getStyle(Coordinate::stringFromColumnIndex($docScoreSheetCol + 1) . $docScoreRow, null, null)->getFont()->setBold(false);
            $cellName = $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreSheetCol + 1) . $docScoreRow)
                ->getColumn();
            $docScoreSheet->getStyle($cellName . $docScoreRow)->applyFromArray($borderStyle, true);
            $docScoreSheet->getStyle(Coordinate::stringFromColumnIndex($docScoreSheetCol + 1) . $docScoreRow, null, null)->getAlignment()->setWrapText(true);
            $docScoreSheetCol++;
        }
        $docScoreRow = 2;
        $secondRowcellName = $docScoreSheet->getCell(Coordinate::stringFromColumnIndex(2) . $docScoreRow);
        $secondRowcellName->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Points Breakdown'));
        $docScoreSheet->getStyle(Coordinate::stringFromColumnIndex(2) . $docScoreRow, null, null)->getFont()->setBold(true);
        $cellName = $secondRowcellName->getColumn();
        $docScoreSheet->getStyle($cellName . $docScoreRow)->applyFromArray($borderStyle, true);

        for ($r = 2; $r <= 7; $r++) {
            $secondRowcellName = $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($r + 1) . $docScoreRow);
            if ($r != 7) {
                $secondRowcellName->setValueExplicit(html_entity_decode($documentationScorePerItem, ENT_QUOTES, 'UTF-8'));
            }
            $docScoreSheet->getStyle(Coordinate::stringFromColumnIndex($r + 1) . $docScoreRow, null, null)->getFont()->setBold(false);
            $cellName = $secondRowcellName->getColumn();
            $docScoreSheet->getStyle($cellName . $docScoreRow)->applyFromArray($borderStyle, true);
        }

        //---------- Document Score Sheet Heading (Sheet Four)------->
        //<-------- Total Score Sheet Heading (Sheet Four)-------

        $totalScoreSheet = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($excel, 'Total Score');
        $excel->addSheet($totalScoreSheet, 5);
        $totalScoreSheet->setTitle('Total Score', true);
        $totalScoreSheet->getDefaultColumnDimension()->setWidth(20);
        $totalScoreSheet->getDefaultRowDimension()->setRowHeight(30);
        $totalScoreHeadings = [Pt_Commons_TranslateUtility::safeTranslate('Participant Code'), Pt_Commons_TranslateUtility::safeTranslate('Participant Name'), sprintf(Pt_Commons_TranslateUtility::safeTranslate('No. of Panels Correct (N=%s)'), $result['number_of_samples']), Pt_Commons_TranslateUtility::safeTranslate('Panel Score(100% Conv.)'), Pt_Commons_TranslateUtility::safeTranslate('Panel Score(90% Conv.)'), Pt_Commons_TranslateUtility::safeTranslate('Documentation Score(100% Conv.)'), Pt_Commons_TranslateUtility::safeTranslate('Documentation Score(10% Conv.)'), Pt_Commons_TranslateUtility::safeTranslate('Total Score'), Pt_Commons_TranslateUtility::safeTranslate('Overall Performance')];

        $totScoreSheetCol = 0;
        $totScoreRow = 1;
        $totScoreHeadingsCount = count($totalScoreHeadings);
        foreach ($totalScoreHeadings as $sheetThreeHK => $value) {
            $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreSheetCol + 1) . $totScoreRow)->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
            $totalScoreSheet->getStyle(Coordinate::stringFromColumnIndex($totScoreSheetCol + 1) . $totScoreRow)->getFont()->setBold(true);
            $cellName = $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreSheetCol + 1) . $totScoreRow)->getColumn();
            $totalScoreSheet->getStyle($cellName . $totScoreRow)->applyFromArray($borderStyle, true);
            $totalScoreSheet->getStyle(Coordinate::stringFromColumnIndex($totScoreSheetCol + 1) . $totScoreRow)->getAlignment()->setWrapText(true);
            $totScoreSheetCol++;
        }

        //---------- Document Score Sheet Heading (Sheet Four)------->
        // Row 3 holds the expected lines and result under each sample's four columns.
        foreach (array_values($refResult) as $i => $row) {
            $groupStart = $firstSampleColumn + ($i * count($sampleColumns));
            $expected = [$row['reference_control_line'], $row['reference_diagnosis_line'], $row['reference_longterm_line'], $row['response']];
            foreach ($expected as $offset => $value) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($groupStart + $offset) . 3)
                    ->setValueExplicit(html_entity_decode((string) ($value ?? ''), ENT_QUOTES, 'UTF-8'));
            }
        }
        $currentRow = 4;
        $sheetThreeRow = 2;
        $docScoreRow = 3;
        $totScoreRow = 2;
        if (isset($shipmentResult) && !empty($shipmentResult)) {

            foreach ($shipmentResult as $aRow) {
                // Column counters are 1-based: PhpSpreadsheet's stringFromColumnIndex()
                // starts at 1 (PHPExcel's started at 0). The heading loops above already
                // compensate with a "+ 1"; these row counters are passed straight through.
                $r = 1;
                $k = 0;
                $rehydrationDate = '';
                $shipmentTestDate = '';
                $sheetThreeCol = 1;
                $docScoreCol = 1;
                $totScoreCol = 1;
                $countCorrectResult = 0;

                $colCellObj = $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow);
                $colCellObj->setValueExplicit(ucwords($aRow['unique_identifier']));
                //$sheet->getStyle($cellName.$currentRow)->getFill()->setFillType(PHPExcel_Style_Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
                //$sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['unique_identifier']), PHPExcel_Cell_DataType::TYPE_STRING);
                $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name']);
                $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['dataManagerFirstName'] . ' ' . $aRow['dataManagerLastName']);
                $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['region']);
                $shipmentReceiptDate = '';
                if (isset($aRow['shipment_receipt_date']) && trim($aRow['shipment_receipt_date']) != '') {
                    $shipmentReceiptDate = $aRow['shipment_receipt_date'] = Pt_Commons_General::excelDateFormat($aRow['shipment_receipt_date']);
                }

                if (isset($aRow['shipment_test_date']) && trim($aRow['shipment_test_date']) != '' && trim($aRow['shipment_test_date']) != '0000-00-00') {
                    $shipmentTestDate = Pt_Commons_General::excelDateFormat($aRow['shipment_test_date']);
                }

                $reportedDate = Pt_Commons_DateUtility::responseDateForDisplay($aRow['shipment_test_report_date'] ?? null, 'd/m/Y') ?? '';

                // A lab with no response has no attributes, so no rehydration date.
                $attributes = Pt_Commons_JsonUtility::safeDecode($aRow['attributes']);
                $sampleRehydrationDate = null;
                if (!empty($attributes['sample_rehydration_date'])) {
                    $sampleRehydrationDate = new Zend_Date($attributes['sample_rehydration_date']);
                    $rehydrationDate = Pt_Commons_General::excelDateFormat($attributes['sample_rehydration_date']);
                }

                $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['shipment_receipt_date']);
                $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($rehydrationDate);
                $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($shipmentTestDate);
                $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($reportedDate);

                $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeCol++) . $sheetThreeRow)->setValueExplicit(ucwords($aRow['unique_identifier']));
                $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeCol++) . $sheetThreeRow)->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name']);

                //<-------------Document score sheet------------

                $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit(ucwords($aRow['unique_identifier']));
                $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name']);

                if (isset($shipmentReceiptDate) && trim($shipmentReceiptDate) != '') {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit($documentationScorePerItem);
                } else {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit(0);
                }

                if (isset($aRow['supervisor_approval']) && strtolower($aRow['supervisor_approval']) == 'yes' && isset($aRow['participant_supervisor']) && trim($aRow['participant_supervisor']) != '') {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit($documentationScorePerItem);
                } else {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit(0);
                }

                if (isset($rehydrationDate) && trim($rehydrationDate) != '') {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit($documentationScorePerItem);
                } else {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit(0);
                }

                if (isset($aRow['shipment_test_date']) && trim($aRow['shipment_test_date']) != '' && trim($aRow['shipment_test_date']) != '0000-00-00') {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit($documentationScorePerItem);
                } else {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit(0);
                }

                if (isset($sampleRehydrationDate) && trim($aRow['shipment_test_date']) != '' && trim($aRow['shipment_test_date']) != '0000-00-00') {

                    $sampleRehydrationDate = new DateTime($attributes['sample_rehydration_date']);
                    $testedOnDate = new DateTime($aRow['shipment_test_date']);
                    $interval = $sampleRehydrationDate->diff($testedOnDate);

                    // Testing should be done within 24*($sampleRehydrateDays) hours of rehydration.
                    //$sampleRehydrateDays = $sampleRehydrateDays;
                    $dtsSampleRehydrateDays = Pt_Commons_SchemeConfig::get('dts.sampleRehydrateDays') ?? 1;
                    $dtsDocumentationScore = Pt_Commons_SchemeConfig::get('dts.documentationScore') ?? 10;

                    if ($interval->days < $dtsSampleRehydrateDays || $interval->days > ($dtsSampleRehydrateDays + 1)) {

                        $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit(0);
                    } else {
                        $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit($documentationScorePerItem);
                    }
                } else {
                    $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit(0);
                }

                $documentScore = !empty($dtsDocumentationScore) && (int) $dtsDocumentationScore > 0 ? (($aRow['documentation_score'] / $dtsDocumentationScore) * 100) : 0;
                $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($docScoreCol++) . $docScoreRow)->setValueExplicit($documentScore);

                //-------------Document score sheet------------>
                //<------------ Total score sheet ------------

                $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)->setValueExplicit(ucwords($aRow['unique_identifier']));
                $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name']);

                //------------ Total score sheet ------------>
                //Zend_Debug::dump($aRow['response']);
                if (count($aRow['response']) > 0) {

                    for ($k = 0; $k < $aRow['number_of_samples']; $k++) {
                        //$row[] = $aRow[$k]['testResult1'];
                        $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['response'][$k]['control_line']);
                        $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['response'][$k]['diagnosis_line']);
                        $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['response'][$k]['longterm_line']);
                        $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['response'][$k]['finalResult']);

                        // The Panel Score sheet has a column per sample between the participant
                        // columns and the totals - without this its totals landed under the
                        // sample headings.
                        $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeCol++) . $sheetThreeRow)
                            ->setValueExplicit($aRow['response'][$k]['calculated_score'] ?? '');

                        if (isset($aRow['response'][$k]['calculated_score']) && $aRow['response'][$k]['calculated_score'] == 'Pass' && $aRow['response'][$k]['sample_id'] == $refResult[$k]['sample_id']) {
                            $countCorrectResult++;
                        }
                    }

                    $sheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit($aRow['user_comment']);

                    $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeCol++) . $sheetThreeRow)
                        ->setValueExplicit($countCorrectResult);

                    $totPer = round((($countCorrectResult / $aRow['number_of_samples']) * 100), 2);
                    $sheetThree->getCell(Coordinate::stringFromColumnIndex($sheetThreeCol++) . $sheetThreeRow)
                        ->setValueExplicit($totPer);

                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit($countCorrectResult);
                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit($totPer);

                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit(($totPer * 0.9));
                } else {
                    // No response: leave the three panel columns empty so the scores below stay under their headings.
                    $totScoreCol += 3;
                }
                $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                    ->setValueExplicit($documentScore);
                $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                    ->setValueExplicit($aRow['documentation_score']);
                $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                    ->setValueExplicit(($aRow['shipment_score'] + $aRow['documentation_score']));
                // Same text as the shipment's results page: the instance's name for the result, or Not Evaluated.
                $overallPerformance = (!empty($aRow['final_result']) && !empty($aRow['result_name']))
                    ? $aRow['result_name'] : 'Not Evaluated';
                $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                    ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate($overallPerformance));

                for ($i = 0; $i < $panelScoreHeadingCount; $i++) {
                    $cellName = $sheetThree->getCell(Coordinate::stringFromColumnIndex($i + 1) . $sheetThreeRow)
                        ->getColumn();
                    $sheetThree->getStyle($cellName . $sheetThreeRow)->applyFromArray($borderStyle, true);
                }

                // A participant who did not test has no result cells, so write the reason by column number.
                $sheet->getCell(Coordinate::stringFromColumnIndex($reasonColumn) . $currentRow)
                    ->setValueExplicit(Application_Model_DbTable_ResponseNotTestedReasons::exportText($aRow));

                for ($i = 0; $i < $n; $i++) {
                    $cellName = $sheet->getCell(Coordinate::stringFromColumnIndex($i + 1) . $currentRow)
                        ->getColumn();
                    $sheet->getStyle($cellName . $currentRow)->applyFromArray($borderStyle, true);
                }

                for ($i = 0; $i < $docScoreHeadingsCount; $i++) {
                    $cellName = $docScoreSheet->getCell(Coordinate::stringFromColumnIndex($i + 1) . $docScoreRow)
                        ->getColumn();
                    $docScoreSheet->getStyle($cellName . $docScoreRow)->applyFromArray($borderStyle, true);
                }

                for ($i = 0; $i < $totScoreHeadingsCount; $i++) {
                    $cellName = $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($i + 1) . $totScoreRow)
                        ->getColumn();
                    $totalScoreSheet->getStyle($cellName . $totScoreRow)->applyFromArray($borderStyle, true);
                }

                $currentRow++;

                $sheetThreeRow++;
                $docScoreRow++;
                $totScoreRow++;
            }
        }

        Application_Model_DbTable_AuditLog::record('Downloaded Recency Excel report - ' . ($result['shipment_code'] ?? '?'), 'shipment', [
            'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $result['shipment_code'] ?? ''],
        ]);

        $excel->setActiveSheetIndex(0);

        Pt_Commons_SpreadsheetUtility::removeEmptyDefaultSheet($excel);
        $writer = IOFactory::createWriter($excel, 'Xlsx');
        $filename = $result['shipment_code'] . '-' . date('d-M-Y-H-i-s') . rand() . '.xlsx';
        $writer->save(TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $filename);
        return $filename;
    }

    public function addRecencySampleNameInArray($shipmentId)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()->from('reference_result_recency', ['sample_label'])
            ->where('shipment_id = ?', $shipmentId)->order('sample_id');
        $result = $db->fetchAll($query);
        $samples = [];
        foreach ($result as $row) {
            $samples[] = $row['sample_label'];
        }
        return $samples;
    }
}
