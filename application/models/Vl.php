<?php

use Application_Service_QuantitativeCalculations as QuantitativeCalculations;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class Application_Model_Vl
{
    public function __construct()
    {
    }

    public function evaluate($shipmentResult, $shipmentId, $reEvaluate)
    {
        $counter = 0;
        $maxScore = 0;
        $finalResult = null;
        $schemeService = new Application_Service_Schemes();
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // A kept manual override keeps its exclusion.
        $db->update('shipment_participant_map', ['is_excluded' => 'no'], ['shipment_id = ?' => $shipmentId, "manual_override <> 'yes'"]);
        $db->update('shipment_participant_map', ['is_excluded' => 'yes'], ['shipment_id = ?' => $shipmentId, "IFNULL(is_pt_test_not_performed, 'no') = 'yes'"]);

        $passPercentage = Pt_Commons_SchemeConfig::get('vl.passPercentage') ?? 100;

        // Corrective-action text paired with each failure/warning surfaced on the participant report.
        $caReportedWrongly = 'Review your testing procedure and SOPs for this sample, verify instrument performance and calibration, and repeat testing where appropriate.';
        $caScoreCriteria = 'Review your testing and reporting procedures, refer to your SOPs, and implement corrective measures to improve performance.';
        $caLateResponse = 'Ensure proficiency testing results are tested and submitted within the stipulated timeframe. Review your result submission workflow.';

        if ($reEvaluate) {
            //$beforeSetVlRange = $db->fetchAll($db->select()->from('reference_vl_calculation', array('*'))->where('shipment_id = ' . $shipmentId)->where('use_range = "manual"'));
            // when re-evaluating we will set the reset the range
            $this->setVlRange($shipmentId);
            $quantRange = $this->getVlRange($shipmentId);
            // if (isset($beforeSetVlRange) && !empty($beforeSetVlRange)) {
            //     foreach ($beforeSetVlRange as $row) {
            //         $db->update('reference_vl_calculation', $row, "shipment_id = " . $shipmentId . " and sample_id = " . $row['sample_id'] . " and " . " vl_assay = " . $row['vl_assay']);
            //     }
            // }
        } else {
            $quantRange = $this->getVlRange($shipmentId);
        }

        foreach ($shipmentResult as $shipment) {
            Pt_Commons_MiscUtility::updateHeartbeat('shipment', 'shipment_id', $shipmentId);
            $shipment['is_excluded'] = 'no'; // setting it as no by default. It will become 'yes' if some condition matches.
            // Per participant: the late-response branch appends without resetting, so a late
            // participant used to inherit the previous participant's warnings.
            $failureReason = [];

            // No response / could not test / late → EXCLUDED, never failed (shared rule).
            // VL's own late/no-response else-branch would otherwise mis-tag non-responders
            // as 'late' and never set final_result, so short-circuit here (same as DTS).
            if (Application_Service_Evaluation::excludeNonResponder($db, $shipment)) {
                $shipmentResult[$counter]['final_result'] = 3;
                $shipmentResult[$counter]['is_excluded'] = 'yes';
                $shipmentResult[$counter]['display_result'] = 'Excluded';
                $shipmentResult[$counter]['shipment_score'] = 0;
                $shipmentResult[$counter]['documentation_score'] = 0;
                $shipmentResult[$counter]['failure_reason'] = null;
                $counter++;
                continue;
            }

            $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($shipment['shipment_attributes']);

            $methodOfEvaluation = $shipmentAttributes['methodOfEvaluation'] ?? 'standard';

            if (!Application_Service_Evaluation::isLateResponse($shipment)) {
                $shipment['is_response_late'] = 'no';

                $results = $schemeService->getVlSamples($shipmentId, $shipment['participant_id']);

                $totalScore = 0;
                $maxScore = 0;
                $mandatoryResult = '';
                $scoreResult = '';
                $failureReason = [];

                foreach ($results as $result) {
                    // Per sample: a sample with no quant range must not keep the previous one's z-score
                    $zScore = null;
                    if ($result['control'] == 1) {
                        continue;
                    }
                    $calcResult = '';
                    $responseAssay = Pt_Commons_JsonUtility::safeDecode($result['attributes']);
                    $responseAssay = isset($responseAssay['vl_assay']) ? $responseAssay['vl_assay'] : '';
                    // if (!in_array($result['unique_identifier'], $meganda[$responseAssay]) && $shipment['is_pt_test_not_performed'] != 'yes') {
                    //     $meganda[$responseAssay][] = $result['unique_identifier'];
                    //     sort($meganda[$responseAssay]);
                    // }

                    if (isset($quantRange[$responseAssay])) {
                        if ($methodOfEvaluation == 'standard') {
                            // matching reported and low/high limits
                            if (isset($result['reported_viral_load']) && $result['reported_viral_load'] != null) {
                                if (isset($quantRange[$responseAssay][$result['sample_id']]) && $quantRange[$responseAssay][$result['sample_id']]['low'] <= $result['reported_viral_load'] && $quantRange[$responseAssay][$result['sample_id']]['high'] >= $result['reported_viral_load']) {
                                    $totalScore += $result['sample_score'];
                                    $calcResult = 'pass';
                                } else {
                                    if ($result['sample_score'] > 0) {
                                        $failureReason[] = ['warning' => 'Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly', 'correctiveAction' => $caReportedWrongly];
                                    }
                                    $calcResult = 'fail';
                                }
                            }
                        } elseif ($methodOfEvaluation == 'iso17043') {
                            // matching reported and low/high limits
                            if (!empty($result['is_result_invalid']) && in_array($result['is_result_invalid'], ['invalid', 'error'])) {
                                if ($result['sample_score'] > 0) {
                                    $failureReason[] = ['warning' => 'Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly', 'correctiveAction' => $caReportedWrongly];
                                }
                                $calcResult = 'fail';
                                $zScore = null;
                            } elseif (!empty($result['reported_viral_load'])) {
                                if (isset($quantRange[$responseAssay][$result['sample_id']])) {
                                    $sd = (float) $quantRange[$responseAssay][$result['sample_id']]['sd'];
                                    $median = (float) $quantRange[$responseAssay][$result['sample_id']]['median'];
                                    // With SD 0 there is no z-score, pass or fail, so store none.
                                    $zScore = null;
                                    if ($sd > 0) {
                                        $zScore = (float) (($result['reported_viral_load'] - $median) / $sd);
                                    }

                                    if (0 == $sd) {
                                        // If SD is 0 and there is a detectable result reported, then it is treated as fail
                                        if (0 == $result['reported_viral_load']) {
                                            $totalScore += $result['sample_score'];
                                            $calcResult = 'pass';
                                        } elseif ($result['reported_viral_load'] > 0) {
                                            //failed
                                            if ($result['sample_score'] > 0) {
                                                $failureReason[] = ['warning' => 'Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly', 'correctiveAction' => $caReportedWrongly];
                                            }
                                            $calcResult = 'fail';
                                        }
                                    } else {
                                        $absZScore = abs($zScore);
                                        if ($absZScore <= 2) {
                                            //passed
                                            $totalScore += $result['sample_score'];
                                            $calcResult = 'pass';
                                        } elseif ($absZScore > 2 && $absZScore <= 3) {
                                            //passed but with a warning
                                            $totalScore += $result['sample_score'];
                                            $calcResult = 'warn';
                                        } elseif ($absZScore > 3) {
                                            //failed
                                            if ($result['sample_score'] > 0) {
                                                $failureReason[] = ['warning' => 'Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly', 'correctiveAction' => $caReportedWrongly];
                                            }
                                            $calcResult = 'fail';
                                        }
                                    }
                                } else {
                                    if ($result['sample_score'] > 0) {
                                        $failureReason[] = ['warning' => 'Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly', 'correctiveAction' => $caReportedWrongly];
                                    }
                                    $calcResult = 'fail';
                                }
                            }
                        }
                    } else {
                        $totalScore = 'N.A.';
                        $calcResult = 'excluded';
                        $shipment['is_excluded'] = 'yes';
                        $failureReason[]['warning'] = 'Excluded from Shipment.';
                    }

                    $maxScore += $result['sample_score'];

                    $db->update('response_result_vl', ['z_score' => $zScore, 'calculated_score' => $calcResult], ['shipment_map_id = ?' => $result['map_id'], 'sample_id = ?' => $result['sample_id']]);

                    //// checking if mandatory fields were entered and were entered right
                    //if ($result['mandatory'] == 1) {
                    //	if ((!isset($result['reported_viral_load']) || $result['reported_viral_load'] == "" || $result['reported_viral_load'] == null)) {
                    //		$mandatoryResult = 'Fail';
                    //		$failureReason[]['warning'] = "Mandatory Sample <strong>" . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . "</strong> was not reported";
                    //	}
                    //	//else if(($result['reported_viral_load'] != $result['reported_viral_load'])){
                    //	//	$mandatoryResult = 'Fail';
                    //	//	$failureReason[]= "Mandatory Sample <strong>".$result['sample_label']."</strong> was reported wrongly";
                    //	//}
                    //}
                }

                // if we are excluding this result, then let us not give pass/fail
                if ($shipment['is_excluded'] == 'yes' || $shipment['is_pt_test_not_performed'] == 'yes') {
                    $finalResult = '';
                    $totalScore = 0;
                    $failureReason = [];
                    $shipmentResult[$counter]['shipment_score'] = 0;
                    $shipmentResult[$counter]['documentation_score'] = 0;
                    $shipmentResult[$counter]['display_result'] = 'Excluded';
                    $shipmentResult[$counter]['is_followup'] = 'yes';
                    $shipmentResult[$counter]['is_excluded'] = 'yes';
                    $failureReason[] = ['warning' => 'Excluded from Evaluation'];
                    $finalResult = 3;
                    $shipmentResult[$counter]['failure_reason'] = $failureReason;
                } else {

                    // checking if total score and maximum scores are the same
                    if ($totalScore == 'N.A.') {
                        $failureReason[] = [
                            'warning' => 'Could not determine score. Not enough responses found in the chosen VL Assay.',
                        ];
                        $scoreResult = 'Not Evaluated';
                        $shipment['is_excluded'] = 'yes';
                    } elseif ($totalScore != $maxScore) {
                        $scoreResult = 'Fail';
                        if ($maxScore != 0) {
                            $totalScore = ($totalScore / $maxScore) * 100;
                        }
                        $failureReason[] = ['warning' => "Participant did not meet the score criteria (Participant Score - <strong>$totalScore</strong> and Required Score - <strong>$passPercentage</strong>)", 'correctiveAction' => $caScoreCriteria];
                    } else {
                        if ($maxScore != 0) {
                            $totalScore = ($totalScore / $maxScore) * 100;
                        }
                        $scoreResult = 'Pass';
                    }

                    // if $finalResult == 3 , then  excluded

                    if ($scoreResult == 'Not Evaluated') {
                        $finalResult = 4;
                    } elseif ($scoreResult == 'Fail' || $mandatoryResult == 'Fail') {
                        $finalResult = 2;
                    } else {
                        $finalResult = 1;
                    }

                    $shipmentResult[$counter]['shipment_score'] = $totalScore;
                    $shipmentResult[$counter]['max_score'] = $passPercentage; //$maxScore;

                    $fRes = $db->fetchCol($db->select()->from('r_results', ['result_name'])->where('result_id = ?', $finalResult));

                    $shipmentResult[$counter]['display_result'] = $fRes[0];
                    $shipmentResult[$counter]['failure_reason'] = $failureReason;
                    //Zend_Debug::dump($shipmentResult[$counter]);
                    // let us update the total score in DB
                    if ($totalScore == 'N/A') {
                        $totalScore = 0;
                    }
                }
                /* Manual result override changes */
                if (isset($shipment['manual_override']) && $shipment['manual_override'] == 'yes') {
                    $sql = $db->select()->from('shipment_participant_map')->where('map_id = ?', $shipment['map_id']);
                    $shipmentOverall = $db->fetchRow($sql);
                    if (!empty($shipmentOverall)) {
                        $shipmentResult[$counter]['shipment_score'] = $shipmentOverall['shipment_score'];
                        if (!isset($shipmentOverall['final_result']) || $shipmentOverall['final_result'] == '') {
                            $shipmentOverall['final_result'] = 2;
                        }
                        $fRes = $db->fetchCol($db->select()->from('r_results', ['result_name'])->where('result_id = ?', $shipmentOverall['final_result']));
                        $shipmentResult[$counter]['display_result'] = $fRes[0];
                        $overrideUpdateData = [
                            'shipment_score' => $shipmentOverall['shipment_score'],
                            'final_result' => $shipmentOverall['final_result'],
                        ];
                        $db->update('shipment_participant_map', $overrideUpdateData, ['map_id = ?' => $shipment['map_id']]);
                    }
                } else {
                    $normalUpdateData = [
                        'shipment_score' => $totalScore,
                        'final_result' => $finalResult,
                        'is_excluded' => $shipment['is_excluded'],
                        'failure_reason' => json_encode($failureReason),
                        'is_response_late' => $shipment['is_response_late'],
                    ];
                    $db->update('shipment_participant_map', $normalUpdateData, ['map_id = ?' => $shipment['map_id']]);
                }
            } else {
                $shipment['is_response_late'] = 'yes';
                $failureReason[] = ['warning' => 'Response was submitted after the last response date.', 'correctiveAction' => $caLateResponse];
                $shipment['is_excluded'] = 'yes';

                $db->update('shipment_participant_map', [
                    'is_excluded' => 'yes',
                    'failure_reason' => json_encode($failureReason),
                    'is_response_late' => 'yes',
                ], ['map_id = ?' => $shipment['map_id']]);

                Application_Service_Evaluation::saveLateStatus($db, $shipment);
            }
            $counter++;
        }
        // Participant scores are stored as a percentage, so the shipment's maximum is 100.
        // Summary reports compare each lab's score with it to count full scores.
        $db->update('shipment', ['max_score' => 100, 'status' => 'evaluated'], ['shipment_id = ?' => $shipmentId]);

        return $shipmentResult;
    }

    public function generateDtsViralLoadExcelReport($shipmentId)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $excel = new Spreadsheet();

        $styleArray = [
            'font' => [
                'bold' => true,
            ],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'outline' => [
                    'style' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                ],
            ],
        ];

        $boldStyleArray = [
            'font' => [
                'bold' => true,
            ],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ],
        ];

        $borderStyle = [
            'font' => [
                'bold' => true,
                'size' => 12,
            ],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
            ],
            'borders' => [
                'outline' => [
                    'style' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                ],
            ],
        ];
        $vlBorderStyle = [
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
            ],
            'borders' => [
                'outline' => [
                    'style' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                ],
            ],
        ];

        $query = $db->select()->from('shipment')
            ->where('shipment_id = ?', $shipmentId);
        $result = $db->fetchRow($query);

        $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($result['shipment_attributes']);
        $methodOfEvaluation = isset($shipmentAttributes['methodOfEvaluation']) ? $shipmentAttributes['methodOfEvaluation'] : 'standard';

        $refQuery = $db->select()->from(['refRes' => 'reference_result_vl'])->where('refRes.shipment_id = ?', $shipmentId)->where('refRes.control!=1');
        $refResult = $db->fetchAll($refQuery);

        $colNamesArray = [];
        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Participant ID');
        //$colNamesArray[] = "Lab Name";
        //$colNamesArray[] = "Department Name";
        //$colNamesArray[] = "Region";
        //$colNamesArray[] = "Site Type";
        //$colNamesArray[] = "Assay";
        //$colNamesArray[] = "Assay Expiration Date";
        //$colNamesArray[] = "Assay Lot Number";
        //$colNamesArray[] = "Specimen Volume";

        $firstSheet = new Worksheet($excel, 'Overall Results');
        $excel->addSheet($firstSheet, 0);

        $firstSheet->getCell(Coordinate::stringFromColumnIndex(1) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Participant ID'));
        $firstSheet->getCell(Coordinate::stringFromColumnIndex(2) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Participant Name'));
        $firstSheet->getCell(Coordinate::stringFromColumnIndex(3) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Country'));
        $firstSheet->getCell(Coordinate::stringFromColumnIndex(4) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Response Status'));
        //$firstSheet->getCell(Coordinate::stringFromColumnIndex(4) . 1)
        //->setValueExplicit(html_entity_decode("Site Type", ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
        //$firstSheet->getCell(Coordinate::stringFromColumnIndex(5) . 1)
        //->setValueExplicit(html_entity_decode("Assay", ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
        //$firstSheet->getCell(Coordinate::stringFromColumnIndex(6) . 1)
        //->setValueExplicit(html_entity_decode("Assay Expiration Date", ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
        //$firstSheet->getCell(Coordinate::stringFromColumnIndex(7) . 1)
        //->setValueExplicit(html_entity_decode("Assay Lot Number", ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
        //$firstSheet->getCell(Coordinate::stringFromColumnIndex(8) . 1)
        //->setValueExplicit(html_entity_decode("Specimen Volume", ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);

        $firstSheet->getStyle(Coordinate::stringFromColumnIndex(1) . 1)->applyFromArray($borderStyle, true);
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex(2) . 1)->applyFromArray($borderStyle, true);
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex(3) . 1)->applyFromArray($borderStyle, true);
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex(4) . 1)->applyFromArray($borderStyle, true);
        //$firstSheet->getStyle(Coordinate::stringFromColumnIndex(4) . 1)->applyFromArray($borderStyle);
        //$firstSheet->getStyle(Coordinate::stringFromColumnIndex(5) . 1)->applyFromArray($borderStyle);
        //$firstSheet->getStyle(Coordinate::stringFromColumnIndex(6) . 1)->applyFromArray($borderStyle);
        //$firstSheet->getStyle(Coordinate::stringFromColumnIndex(7) . 1)->applyFromArray($borderStyle);
        //$firstSheet->getStyle(Coordinate::stringFromColumnIndex(8) . 1)->applyFromArray($borderStyle);

        $firstSheet->getDefaultRowDimension()->setRowHeight(15);

        $colNameCount = 5;
        foreach ($refResult as $refRow) {
            $colNamesArray[] = $refRow['sample_label'];
            if ($methodOfEvaluation == 'iso17043') {
                $colNamesArray[] = sprintf(Pt_Commons_TranslateUtility::safeTranslate('z Score for %s'), $refRow['sample_label']);

                $colNamesArray[] = sprintf(Pt_Commons_TranslateUtility::safeTranslate('Grade for %s'), $refRow['sample_label']);
            }
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
                ->setValueExplicit(html_entity_decode($refRow['sample_label'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
            $colNameCount++;
        }

        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Final Score'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Final Score');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Date Received'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Date Received');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Date Tested'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Date Tested');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Date Reported'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Date Reported');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Assay'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Assay');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Institute Name'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Institute Name');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Department Name'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Department Name');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Region'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Region');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Site Type'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Site Type');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Assay Expiration Date'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Assay Expiration Date');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Assay Lot Number'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Assay Lot Number');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Specimen Volume'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Specimen Volume');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Supervisor Name'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        $colNameCount++;

        $colNamesArray[] = Pt_Commons_TranslateUtility::safeTranslate('Supervisor Name');
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($colNameCount) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Participant Comment'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($colNameCount) . 1)->applyFromArray($borderStyle, true);
        // $colNameCount++;

        // OVERALL only. The assay sheets leave out participants who did not test.
        $reasonColumn = $colNameCount + 1;
        $firstSheet->getCell(Coordinate::stringFromColumnIndex($reasonColumn) . 1)
            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Not Tested Reason'));
        $firstSheet->getStyle(Coordinate::stringFromColumnIndex($reasonColumn) . 1)->applyFromArray($borderStyle, true);

        $firstSheet->setTitle('OVERALL', true);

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
                ->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.participant_id=p.participant_id', ['pmm.dm_id'])
                ->where('pmm.dm_id = ?', $scopedDmId);
        }
        $resultOverAll = $db->fetchAll($queryOverAll);

        $row = 1; // $row 0 is already the column headings

        $assayList = $this->getVlAssay();

        $assayWiseData = [];

        foreach ($resultOverAll as $rowOverAll) {
            $row++;

            $queryResponse = $db->select()
                ->from(['res' => 'response_result_vl'])
                ->joinLeft(['refRes' => 'reference_result_vl'], 'refRes.sample_id = res.sample_id')
                ->where('refRes.control!=1')
                ->where('refRes.shipment_id = ?', $shipmentId)
                ->where('res.shipment_map_id = ?', $rowOverAll['map_id']);
            //echo $queryResponse;
            $resultResponse = $db->fetchAll($queryResponse);

            $attributes = Pt_Commons_JsonUtility::safeDecode($rowOverAll['attributes']);
            $vlAssay = $attributes['vl_assay'] ?? '';

            if (isset($attributes['other_assay']) && $attributes['other_assay'] != '') {
                $assayName = 'Other - ' . $attributes['other_assay'];
            } else {
                $assayName = (array_key_exists($vlAssay, $assayList)) ? $assayList[$vlAssay] : '';
            }

            $assayExpirationDate = '';
            if (isset($attributes['assay_expiration_date']) && $attributes['assay_expiration_date'] != '') {
                $assayExpirationDate = Pt_Commons_DateUtility::humanReadableDateFormat($attributes['assay_expiration_date']);
            }

            $assayLotNumber = '';
            if (isset($attributes['assay_lot_number']) && $attributes['assay_lot_number'] != '') {
                $assayLotNumber = ($attributes['assay_lot_number']);
            }

            $specimenVolume = '';
            if (isset($attributes['specimen_volume']) && $attributes['specimen_volume'] != '') {
                $specimenVolume = ($attributes['specimen_volume']);
            }
            // we are also building the data required for other Assay Sheets
            if ($vlAssay > 0) {
                $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['unique_identifier'];
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['first_name']." ".$rowOverAll['last_name'];
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = ucwords($rowOverAll['institute_name']);
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = ucwords($rowOverAll['department_name']);
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['region'];
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['site_type'];
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $assayName;
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $assayExpirationDate;
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $assayLotNumber;
                //$assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $specimenVolume;
            }

            $firstSheet->getCell(Coordinate::stringFromColumnIndex(1) . $row)
                ->setValueExplicit(html_entity_decode($rowOverAll['unique_identifier'], ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(2) . $row)
                ->setValueExplicit(mb_convert_encoding($rowOverAll['lab_name'], 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex(3) . $row)
                ->setValueExplicit(html_entity_decode($rowOverAll['country_name'], ENT_QUOTES, 'UTF-8'));

            //$firstSheet->getCell(Coordinate::stringFromColumnIndex(4) . $row)
            //->setValueExplicit(html_entity_decode($rowOverAll['site_type'], ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
            //$firstSheet->getCell(Coordinate::stringFromColumnIndex(5) . $row)
            //->setValueExplicit(html_entity_decode($assayName, ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
            //$firstSheet->getCell(Coordinate::stringFromColumnIndex(6) . $row)
            //->setValueExplicit(html_entity_decode($assayExpirationDate, ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
            //$firstSheet->getCell(Coordinate::stringFromColumnIndex(7) . $row)
            //->setValueExplicit(html_entity_decode($assayLotNumber, ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);
            //$firstSheet->getCell(Coordinate::stringFromColumnIndex(8) . $row)
            //->setValueExplicit(html_entity_decode($specimenVolume, ENT_QUOTES, 'UTF-8'), PHPExcel_Cell_DataType::TYPE_STRING);

            if ($rowOverAll['is_pt_test_not_performed'] == 'yes') {
                $firstSheet->getCell(Coordinate::stringFromColumnIndex(4) . $row)
                    ->setValueExplicit(html_entity_decode('PT TEST NOT PERFORMED', ENT_QUOTES, 'UTF-8'));
                $col = 5 + count($refResult);
            } elseif (count($resultResponse) > 0) {
                $firstSheet->getCell(Coordinate::stringFromColumnIndex(4) . $row)
                    ->setValueExplicit(html_entity_decode('Responded', ENT_QUOTES, 'UTF-8'));
                $col = 5;
                foreach ($resultResponse as $responseRow) {
                    $yrResult = '';
                    if (isset($responseRow['is_result_invalid']) && !empty($responseRow['is_result_invalid'])) {
                        $yrResult = (isset($responseRow['is_result_invalid']) && !empty($responseRow['is_result_invalid']) && !empty($responseRow['error_code'])) ? ucwords($responseRow['is_result_invalid']) . ', ' . $responseRow['error_code'] : ucwords($responseRow['is_result_invalid']);
                    } else {
                        $yrResult = round($responseRow['reported_viral_load'], 2) ?? null;
                    }
                    $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                        ->setValueExplicit(html_entity_decode($yrResult, ENT_QUOTES, 'UTF-8'));
                    // we are also building the data required for other Assay Sheets
                    if ($vlAssay > 0) {
                        $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $yrResult;
                        if ($methodOfEvaluation == 'iso17043') {
                            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $responseRow['z_score'];
                            if (isset($responseRow['calculated_score']) && $responseRow['calculated_score'] == 'pass') {
                                $grade = 'Acceptable';
                            } elseif (isset($responseRow['calculated_score']) && $responseRow['calculated_score'] == 'fail') {
                                $grade = 'Unacceptable';
                            } elseif (isset($responseRow['calculated_score']) && $responseRow['calculated_score'] == 'warn') {
                                $grade = 'Warning';
                            } else {
                                $grade = 'N.A.';
                            }
                            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $grade;
                        }
                    }
                }
            } else {
                $firstSheet->getCell(Coordinate::stringFromColumnIndex(4) . $row)
                    ->setValueExplicit(html_entity_decode('Not Responded', ENT_QUOTES, 'UTF-8'));
                $col = 5 + count($refResult);
            }

            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit($rowOverAll['shipment_score']);

            $receiptDate = ($rowOverAll['shipment_receipt_date'] != '' && $rowOverAll['shipment_receipt_date'] != '0000-00-00') ? Pt_Commons_DateUtility::humanReadableDateFormat($rowOverAll['shipment_receipt_date']) : '';
            $testDate = ($rowOverAll['shipment_test_date'] != '' && $rowOverAll['shipment_test_date'] != '0000-00-00') ? Pt_Commons_DateUtility::humanReadableDateFormat($rowOverAll['shipment_test_date']) : '';
            $reportedDate = Pt_Commons_DateUtility::responseDateForDisplay($rowOverAll['shipment_test_report_date'] ?? null) ?? '';
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($receiptDate, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($testDate, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode($reportedDate, ENT_QUOTES, 'UTF-8'));

            // we are also building the data required for other Assay Sheets
            if ($vlAssay > 0) {
                $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['shipment_score'];
                $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $receiptDate;
                $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $testDate;
                $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $reportedDate;
            }

            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) ($assayName ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode(ucwords((string) ($rowOverAll['institute_name'] ?? '')), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode(ucwords((string) ($rowOverAll['department_name'] ?? '')), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['region'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['site_type'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) ($assayExpirationDate ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) $assayLotNumber, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) $specimenVolume, ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['participant_supervisor'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($col++) . $row)
                ->setValueExplicit(html_entity_decode((string) ($rowOverAll['user_comment'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $firstSheet->getCell(Coordinate::stringFromColumnIndex($reasonColumn) . $row)
                ->setValueExplicit(Application_Model_DbTable_ResponseNotTestedReasons::exportText($rowOverAll));

            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $assayName;
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['institute_name'];
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['department_name'];
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['region'];
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['site_type'];
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $assayExpirationDate;
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $assayLotNumber;
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $specimenVolume;
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['participant_supervisor'];
            $assayWiseData[$vlAssay][$rowOverAll['unique_identifier']][] = $rowOverAll['user_comment'];

            if ($rowOverAll['is_pt_test_not_performed'] == 'yes') {
                unset($assayWiseData[$vlAssay][$rowOverAll['unique_identifier']]);
            }
        }

        foreach (range('A', 'Z') as $columnID) {
            $firstSheet->getColumnDimension($columnID, true)
                ->setAutoSize(true);
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $assayRes = $db->fetchAll($db->select()->from('r_vl_assay')->where("`status` like 'active'"));

        $countOfVlAssaySheet = 1;

        // Reference platform for the small platforms: the largest with its own range, as picked in
        // setVlRange() ("Other" and clubbed assays never donate). Named in their tables' titles.
        $referenceAssayName = null;
        $clubbedAssayIds = array_merge(...self::getVlAssayGroups($result['shipment_attributes'] ?? null) ?: [[]]);
        $responsesByAssay = $db->fetchAll($db->select()
            ->from(['rvc' => 'reference_vl_calculation'], ['vl_assay', 'responses' => new Zend_Db_Expr('MAX(rvc.no_of_responses)')])
            ->join(['a' => 'r_vl_assay'], 'a.id = rvc.vl_assay', ['name'])
            ->where('rvc.shipment_id = ?', $shipmentId)
            ->group('rvc.vl_assay')
            ->order('responses DESC'));
        foreach ($responsesByAssay as $assayResponses) {
            if ($assayResponses['vl_assay'] != 6 && !in_array($assayResponses['vl_assay'], $clubbedAssayIds) && $assayResponses['responses'] >= 18) {
                $referenceAssayName = $assayResponses['name'];
                break;
            }
        }

        foreach ($assayRes as $assayRow) {
            $newsheet = new Worksheet($excel, '');
            $excel->addSheet($newsheet, $countOfVlAssaySheet);

            $newsheet->getDefaultRowDimension()->setRowHeight(15);

            $vlCalculation = [];
            $vlQuery = $db->select()->from(['vlCal' => 'reference_vl_calculation'], ['*'])
                ->join(['refVl' => 'reference_result_vl'], 'refVl.shipment_id=vlCal.shipment_id and vlCal.sample_id=refVl.sample_id', ['refVl.sample_label', 'refVl.mandatory'])
                ->join(['sp' => 'shipment_participant_map'], 'vlCal.shipment_id=sp.shipment_id', [])
                ->join(['res' => 'response_result_vl'], 'res.shipment_map_id = sp.map_id and res.sample_id = refVl.sample_id', [
                    'NumberPassed' => new Zend_Db_Expr("SUM(CASE WHEN calculated_score = 'pass' OR calculated_score = 'warn' THEN 1 ELSE 0 END)"),
                    // Denominator of the passing-results column: participants on THIS platform,
                    // which is not vlCal.no_of_responses once platforms share a pooled peer group.
                    'participants_on_platform' => new Zend_Db_Expr('COUNT(*)'),
                ])

                ->where('vlCal.shipment_id = ?', $shipmentId)
                ->where('vlCal.vl_assay = ?', $assayRow['id'])
                ->where('refVl.control != 1')
                ->where('sp.attributes->>"$.vl_assay" = ?', $assayRow['id'])
                ->where("sp.is_excluded not like 'yes' OR sp.is_excluded like '' OR sp.is_excluded is null")
                ->where(Application_Service_Evaluation::sqlScoredAs(1, 'sp') . ' OR ' . Application_Service_Evaluation::sqlScoredAs(2, 'sp'))
                ->group('refVl.sample_id');
            // Admin pages see every lab; a data manager sees only their own labs.
            $scopedDmId = Application_Service_Common::getScopedDmId();
            if ($scopedDmId !== null) {
                $vlQuery = $vlQuery
                    ->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.participant_id=sp.participant_id', ['pmm.dm_id'])
                    ->where('pmm.dm_id = ?', $scopedDmId);
            }
            $vlCalRes = $db->fetchAll($vlQuery);
            if ($assayRow['id'] == 6) {
                $cQuery = $db->select()
                    ->from(['sp' => 'shipment_participant_map'], ['sp.map_id', 'sp.attributes'])
                    ->where("sp.is_excluded not like 'yes'")
                    ->where('sp.attributes->>"$.vl_assay" = 6')
                    ->where('sp.shipment_id = ? ', $shipmentId);
                // Admin pages see every lab; a data manager sees only their own labs.
                // This scopes $cQuery; it used to join onto $vlQuery a second time,
                // which threw and left the "Other" assay list unscoped.
                $scopedDmId = Application_Service_Common::getScopedDmId();
                if ($scopedDmId !== null) {
                    $cQuery = $cQuery
                        ->join(['pmm' => 'participant_manager_map'], 'pmm.participant_id=sp.participant_id', [])
                        ->where('pmm.dm_id = ?', $scopedDmId);
                }
                $cResult = $db->fetchAll($cQuery);

                $otherAssayCounter = [];
                foreach ($cResult as $val) {
                    $valAttributes = Pt_Commons_JsonUtility::safeDecode($val['attributes']);
                    if (isset($valAttributes['other_assay'])) {
                        if (!empty($otherAssayCounter[$valAttributes['other_assay']])) {
                            $otherAssayCounter[$valAttributes['other_assay']]++;
                        } else {
                            $otherAssayCounter[$valAttributes['other_assay']] = 1;
                        }
                    }
                }
            }

            if (!empty($vlCalRes)) {
                $vlCalculation[$assayRow['id']] = $vlCalRes;
                $vlCalculation[$assayRow['id']]['vlAssay'] = $assayRow['name'];
                $vlCalculation[$assayRow['id']]['shortName'] = $assayRow['short_name'];
                $vlCalculation[$assayRow['id']]['participant_response_count'] = $vlCalRes[0]['no_of_responses'];
                if ($assayRow['id'] == 6) {
                    $vlCalculation[$assayRow['id']]['otherAssayName'] = $otherAssayCounter;
                }
            }
            $sample = [];
            foreach ($vlCalculation as $vlCal) {
                $row = 10;
                // Print the range participants were graded on: the manual figures where the admin set
                // Manual (a range entered as limits has no Q1/Q3, so the limits stand in). Same rule as
                // the ILB summary report, which also keeps manually-ranged platforms out of the pool.
                $hasManualRange = false;
                foreach ($vlCal as $calKey => $calVal) {
                    if (is_array($calVal) && isset($calVal['median']) && ($calVal['use_range'] ?? '') === 'manual') {
                        $hasManualRange = true;
                        $vlCal[$calKey]['median'] = (float) ($calVal['manual_median'] ?? 0);
                        $vlCal[$calKey]['sd'] = (float) ($calVal['manual_sd'] ?? 0);
                        $vlCal[$calKey]['low_limit'] = $calVal['manual_q1'] ?? $calVal['manual_low_limit'] ?? null;
                        $vlCal[$calKey]['high_limit'] = $calVal['manual_q3'] ?? $calVal['manual_high_limit'] ?? null;
                    }
                }
                if (!$hasManualRange && (isset($vlCal['participant_response_count']) && $vlCal['participant_response_count'] < 18 || $vlCal['vlAssay'] == 'Other')) {
                    $t = 0;

                    foreach ($vlCal as $k => $val) {

                        if (isset($val['median'])) {

                            $sample[$k]['response'] ??= 0;
                            $sample[$k]['response'] += (int) ($val['participants_on_platform'] ?? $val['no_of_responses']);
                            $sample[$k]['median'] = $val['median'];
                            $sample[$k]['lowLimit'] = $val['low_limit'];
                            $sample[$k]['highLimit'] = $val['high_limit'];
                            $sample[$k]['sd'] = $val['sd'];
                            $sample[$k]['NumberPassed'] ??= 0;
                            $sample[$k]['NumberPassed'] += !empty($val['NumberPassed']) ? $val['NumberPassed'] : 0;
                            $sample[$t]['label'] = $val['sample_label'];
                            $t++;
                        }
                    }
                    // $responseTxt = $val['no_of_responses'];
                } else {
                    $newsheet->mergeCells('A10:H10');
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 10)
                        ->setValueExplicit(html_entity_decode(sprintf(Pt_Commons_TranslateUtility::safeTranslate('Platform/Assay Name: %s'), $vlCal['vlAssay']), ENT_QUOTES, 'UTF-8'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Specimen ID'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(2) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Number Of Participants'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(3) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Assigned Value (log10 copies/mL)'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(4) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Lower limit (Q1)'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(5) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Upper limit (Q3)'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(6) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Robust SD'));
                    $newsheet->mergeCells('G11:H11');
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(7) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Participants with Passing Results (|z| <3.0)'));

                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 10)->applyFromArray($boldStyleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 11)->applyFromArray($borderStyle, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(2) . 11)->applyFromArray($borderStyle, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(3) . 11)->applyFromArray($borderStyle, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(4) . 11)->applyFromArray($borderStyle, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(5) . 11)->applyFromArray($borderStyle, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(6) . 11)->applyFromArray($borderStyle, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(7) . 11)->applyFromArray($borderStyle, true);
                    $row = 12;
                    foreach ($vlCal as $key => $val) {
                        $col = 1;

                        if (isset($val['median'])) {
                            // Denominator is the participants on THIS platform, not the n behind the
                            // assigned value -- those differ whenever platforms share a pooled peer group.
                            $platformN = (int) ($val['participants_on_platform'] ?? $val['no_of_responses']);
                            $score = $platformN > 0 ? (int) round(($val['NumberPassed'] / $platformN) * 100) : 0;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode($val['sample_label'], ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $col++;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode((string) $platformN, ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $col++;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode(number_format(round($val['median'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $col++;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode(number_format(round($val['low_limit'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $col++;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode(number_format(round($val['high_limit'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $col++;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode(number_format(round($val['sd'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $col++;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode($val['NumberPassed'], ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $col++;
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($col) . $row)
                                ->setValueExplicit(html_entity_decode($score . '%', ENT_QUOTES, 'UTF-8'));
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . $row)->applyFromArray($vlBorderStyle, true);
                            $row++;
                        }
                    }
                    // $assayName[] = $vlCal['vlAssay'];
                }
            }
            $row = (isset($row) && $row > 0) ? $row : 10;
            if (isset($sample) && count($sample) > 0) {
                $newsheet->mergeCells('A' . $row . ':H' . $row);
                $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . $row)
                    // Each tab holds one platform, so its table is titled with that platform, not the pooled group
                    ->setValueExplicit(html_entity_decode(sprintf(Pt_Commons_TranslateUtility::safeTranslate('Platform/Assay Name: %s'), $assayRow['name']) . ' ' . (!empty($referenceAssayName) ? sprintf(Pt_Commons_TranslateUtility::safeTranslate('(evaluated against %s)'), $referenceAssayName) : Pt_Commons_TranslateUtility::safeTranslate('(platform with < 18 participants)')), ENT_QUOTES, 'UTF-8'));
                $newsheet->getCell(
                    Coordinate::stringFromColumnIndex(1) . ($row + 1)
                )->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Specimen ID'));
                $newsheet->getCell(
                    Coordinate::stringFromColumnIndex(2) . ($row + 1)
                )->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Number Of Participants'));
                $newsheet->getCell(
                    Coordinate::stringFromColumnIndex(3) . ($row + 1)
                )->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Assigned Value (log10 copies/mL)'));
                $newsheet->getCell(
                    Coordinate::stringFromColumnIndex(4) . ($row + 1)
                )->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Lower limit (Q1)'));
                $newsheet->getCell(
                    Coordinate::stringFromColumnIndex(5) . ($row + 1)
                )->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Upper limit (Q3)'));
                $newsheet->getCell(
                    Coordinate::stringFromColumnIndex(6) . ($row + 1)
                )->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Robust SD'));
                $newsheet->mergeCells('G' . ($row + 1) . ':H' . ($row + 1));
                $newsheet->getCell(
                    Coordinate::stringFromColumnIndex(7) . ($row + 1)
                )->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Participants with Passing Results (|z| <3.0)'));

                $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . $row)->applyFromArray($boldStyleArray, true);
                $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . ($row + 1))->applyFromArray($borderStyle, true);
                $newsheet->getStyle(Coordinate::stringFromColumnIndex(2) . ($row + 1))->applyFromArray($borderStyle, true);
                $newsheet->getStyle(Coordinate::stringFromColumnIndex(3) . ($row + 1))->applyFromArray($borderStyle, true);
                $newsheet->getStyle(Coordinate::stringFromColumnIndex(4) . ($row + 1))->applyFromArray($borderStyle, true);
                $newsheet->getStyle(Coordinate::stringFromColumnIndex(5) . ($row + 1))->applyFromArray($borderStyle, true);
                $newsheet->getStyle(Coordinate::stringFromColumnIndex(6) . ($row + 1))->applyFromArray($borderStyle, true);
                $newsheet->getStyle(Coordinate::stringFromColumnIndex(7) . ($row + 1))->applyFromArray($borderStyle, true);

                $row++;
                foreach ($sample as $label) {
                    $col = 1;
                    $score = round((($label['NumberPassed'] / $label['response']) * 100));

                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode($label['label'], ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $col++;
                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode((string) $label['response'], ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $col++;
                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode(number_format(round($label['median'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $col++;
                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode(number_format(round($label['lowLimit'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $col++;
                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode(number_format(round($label['highLimit'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $col++;
                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode(number_format(round($label['sd'], 2), 2, '.', ''), ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $col++;
                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode((string) $label['NumberPassed'], ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $col++;
                    $newsheet->getCell(
                        Coordinate::stringFromColumnIndex($col) . ($row + 1)
                    )->setValueExplicit(html_entity_decode($score . '%', ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($col) . ($row + 1))->applyFromArray($vlBorderStyle, true);
                    $row++;
                }
                // $assayName[] = 'VL platforms with < 18 participants';
            }

            foreach (range('A', 'Z') as $columnID) {
                $newsheet->getColumnDimension($columnID, true)->setAutoSize(true);
            }

            $i = 0;
            $startAt = 28;
            foreach ($colNamesArray as $colName) {
                $newsheet->getCell(Coordinate::stringFromColumnIndex($i + 1) . $startAt)
                    ->setValueExplicit(html_entity_decode($colName, ENT_QUOTES, 'UTF-8'));
                $newsheet->getStyle(Coordinate::stringFromColumnIndex($i + 1) . $startAt)->applyFromArray($borderStyle, true);
                $i++;
            }
            //get vl_assay wise low high limit
            $refVlCalci = $db->fetchAll($db->select()->from(['rvc' => 'reference_vl_calculation'])
                ->join(['rrv' => 'reference_result_vl'], $db->quoteInto('rrv.sample_id=rvc.sample_id AND rrv.shipment_id = ?', $result['shipment_id']), ['sample_label'])
                ->where('rvc.shipment_id = ?', $result['shipment_id'])->where('rvc.vl_assay = ?', $assayRow['id'])
                ->where('rrv.control!=1'));
            if (count($refVlCalci) > 0) {

                if ($methodOfEvaluation == 'standard') {

                    //write in excel low and high limit title
                    $newsheet->mergeCells('A1:F1');
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 1)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('System Generated'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 2)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Sample'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 3)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Q1'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 4)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Q3'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 5)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('IQR'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 6)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Quartile Low'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 7)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Quartile High'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 8)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Mean'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 9)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('SD'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 10)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('CV'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 11)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Low Limit'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 12)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('High Limit'));

                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 1)->applyFromArray($boldStyleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 2)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 3)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 4)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 5)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 6)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 7)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 8)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 9)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 10)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 11)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 12)->applyFromArray($styleArray, true);

                    $k = 1;
                    $manual = [];
                    foreach ($refVlCalci as $calculation) {
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 2)
                            ->setValueExplicit(html_entity_decode($calculation['sample_label'], ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 3)
                            ->setValueExplicit(html_entity_decode(round($calculation['q1'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 4)
                            ->setValueExplicit(html_entity_decode(round($calculation['q3'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 5)
                            ->setValueExplicit(html_entity_decode(round($calculation['iqr'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 6)
                            ->setValueExplicit(html_entity_decode(round($calculation['quartile_low'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 7)
                            ->setValueExplicit(html_entity_decode(round($calculation['quartile_high'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 8)
                            ->setValueExplicit(html_entity_decode(round($calculation['mean'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 9)
                            ->setValueExplicit(html_entity_decode(round($calculation['sd'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 10)
                            ->setValueExplicit(html_entity_decode(round($calculation['cv'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 11)
                            ->setValueExplicit(html_entity_decode(round($calculation['low_limit'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 12)
                            ->setValueExplicit(html_entity_decode(round($calculation['high_limit'], 4), ENT_QUOTES, 'UTF-8'));

                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 2)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 3)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 4)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 5)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 6)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 7)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 8)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 9)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 10)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 11)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 12)->applyFromArray($vlBorderStyle, true);
                        $keys = ['manual_mean', 'manual_sd', 'manual_low_limit', 'manual_high_limit', 'manual_cv', 'manual_q1', 'manual_q3', 'manual_iqr', 'manual_quartile_low', 'manual_quartile_high'];

                        foreach ($keys as $key) {
                            if ($calculation[$key] != 0) {
                                $manual[] = 'yes';
                                break;
                            }
                        }
                        $k++;
                    }
                    if (count($manual) > 0) {
                        $newsheet->mergeCells('A15:F15');
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 15)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual Generated'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 16)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Sample'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 17)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual Q1'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 18)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual Q3'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 19)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual IQR'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 20)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual Quartile Low'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 21)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual Quartile High'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 22)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual Mean'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 23)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual SD'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 24)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual CV'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 25)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual Low Limit'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 26)
                            ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Manual High Limit'));

                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 15)->applyFromArray($boldStyleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 16)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 17)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 18)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 19)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 20)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 21)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 22)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 23)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 24)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 25)->applyFromArray($styleArray, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 26)->applyFromArray($styleArray, true);
                        $k = 1;
                        foreach ($refVlCalci as $calculation) {
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 16)
                                ->setValueExplicit(html_entity_decode($calculation['sample_label'], ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 17)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_q1'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 18)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_q3'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 19)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_iqr'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 20)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_quartile_low'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 21)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_quartile_high'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 22)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_mean'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 23)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_sd'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 24)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_cv'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 25)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_low_limit'], 4), ENT_QUOTES, 'UTF-8'));
                            $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 26)
                                ->setValueExplicit(html_entity_decode(round($calculation['manual_high_limit'], 4), ENT_QUOTES, 'UTF-8'));

                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 16)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 17)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 18)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 19)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 20)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 21)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 22)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 23)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 24)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 25)->applyFromArray($vlBorderStyle, true);
                            $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 26)->applyFromArray($vlBorderStyle, true);

                            $k++;
                        }
                    }
                } elseif ($methodOfEvaluation == 'iso17043') {
                    $newsheet->mergeCells('A1:F1');
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 1)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('System Generated'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 2)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Sample'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 3)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Median'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 4)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Upper Limit (Q3)'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 5)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Lower Limit (Q1)'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 6)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Robust SD'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 7)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Standard Uncertainty'));
                    $newsheet->getCell(Coordinate::stringFromColumnIndex(1) . 8)
                        ->setValueExplicit(Pt_Commons_TranslateUtility::safeTranslate('Is Uncertainty Acceptable?'));

                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 1)->applyFromArray($boldStyleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 2)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 3)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 4)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 5)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 6)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 7)->applyFromArray($styleArray, true);
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex(1) . 8)->applyFromArray($styleArray, true);

                    $k = 1;
                    $manual = [];
                    foreach ($refVlCalci as $calculation) {
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 2)
                            ->setValueExplicit(html_entity_decode($calculation['sample_label'], ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 3)
                            ->setValueExplicit(html_entity_decode(round($calculation['median'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 4)
                            ->setValueExplicit(html_entity_decode(round($calculation['q3'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 5)
                            ->setValueExplicit(html_entity_decode(round($calculation['q1'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 6)
                            ->setValueExplicit(html_entity_decode(round($calculation['sd'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 7)
                            ->setValueExplicit(html_entity_decode(round($calculation['standard_uncertainty'], 4), ENT_QUOTES, 'UTF-8'));
                        $newsheet->getCell(Coordinate::stringFromColumnIndex($k + 1) . 8)
                            ->setValueExplicit(html_entity_decode($calculation['is_uncertainty_acceptable'], ENT_QUOTES, 'UTF-8'));

                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 2)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 3)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 4)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 5)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 6)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 7)->applyFromArray($vlBorderStyle, true);
                        $newsheet->getStyle(Coordinate::stringFromColumnIndex($k + 1) . 8)->applyFromArray($vlBorderStyle, true);

                        $k++;
                    }
                }
            }
            //

            $assayData = isset($assayWiseData[$assayRow['id']]) ? $assayWiseData[$assayRow['id']] : [];
            $newsheet->setTitle(strtoupper($assayRow['short_name']), true);
            $row = $startAt; // $row 1-$startAt already occupied

            foreach ($assayData as $assayRow) {
                $row++;
                $noOfCols = count($assayRow);
                for ($c = 0; $c < $noOfCols; $c++) {
                    $newsheet->getCell(Coordinate::stringFromColumnIndex($c + 1) . $row)
                        ->setValueExplicit(html_entity_decode((string) ($assayRow[$c] ?? ''), ENT_QUOTES, 'UTF-8'));
                    $newsheet->getStyle(Coordinate::stringFromColumnIndex($c + 1) . $row)->applyFromArray($vlBorderStyle, true);
                }
            }

            $countOfVlAssaySheet++;
        }

        // Statistics inputs: every submitted result, whether it fed its sample's statistics and why not.
        $inputs = $this->getStatisticsInputs((int) $shipmentId);
        $inputsSheet = new Worksheet($excel, '');
        $excel->addSheet($inputsSheet, $countOfVlAssaySheet);
        $inputsSheet->setTitle('Statistics Inputs', true);
        $methodText = ('iso17043' === $inputs['method'])
            ? 'Assigned value = median, SD = normalized IQR (0.7413 x IQR), ISO 13528 simple robust estimators; not iterative'
            : 'Mean and SD after removing results outside Q1 - 1.5 x IQR and Q3 + 1.5 x IQR';
        $headerLines = [
            'Statistics inputs - ' . ($result['shipment_code'] ?? ''),
            'Method: ' . $methodText,
            'Values: log10 copies/mL as reported (Target Not Detected recorded as 0)',
            'Minimum group size: more than ' . $inputs['minimum'] . ' on-time responses per platform and sample; smaller platforms and the reserved "Other" platform (ID 6) are scored against the largest platform',
        ];
        $row = 1;
        foreach ($headerLines as $i => $line) {
            $inputsSheet->getCell('A' . $row)->setValueExplicit($line);
            if (0 === $i) {
                $inputsSheet->getStyle('A' . $row)->applyFromArray($boldStyleArray, true);
            }
            $row++;
        }

        $writeTableRow = static function (Worksheet $sheet, int $rowNumber, array $values, bool $header) use ($vlBorderStyle, $boldStyleArray): void {
            foreach (array_values($values) as $c => $value) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $rowNumber;
                if (is_int($value) || is_float($value)) {
                    $sheet->getCell($cell)->setValue($value);
                } else {
                    $sheet->getCell($cell)->setValueExplicit((string) $value);
                }
                $sheet->getStyle($cell)->applyFromArray($header ? $boldStyleArray : $vlBorderStyle, true);
            }
        };

        $row++;
        $writeTableRow($inputsSheet, $row++, [Pt_Commons_TranslateUtility::safeTranslate('Statistics Group'), Pt_Commons_TranslateUtility::safeTranslate('Sample'), Pt_Commons_TranslateUtility::safeTranslate('Results Used'), Pt_Commons_TranslateUtility::safeTranslate('Results Not Used')], true);
        foreach ($inputs['summary'] as $summaryRow) {
            $writeTableRow($inputsSheet, $row++, [$summaryRow['group'], $summaryRow['sample'], $summaryRow['used'], $summaryRow['not_used']], false);
        }

        $row++;
        $writeTableRow($inputsSheet, $row++, [Pt_Commons_TranslateUtility::safeTranslate('Participant ID'), Pt_Commons_TranslateUtility::safeTranslate('Lab Name'), Pt_Commons_TranslateUtility::safeTranslate('Platform'), Pt_Commons_TranslateUtility::safeTranslate('Sample'), Pt_Commons_TranslateUtility::safeTranslate('Reported Result (log10 copies/mL)'), Pt_Commons_TranslateUtility::safeTranslate('Used in Statistics'), Pt_Commons_TranslateUtility::safeTranslate('Reason Not Used'), Pt_Commons_TranslateUtility::safeTranslate('Statistics Group')], true);
        foreach ($inputs['rows'] as $inputRow) {
            $writeTableRow($inputsSheet, $row++, [
                $inputRow['lab_id'],
                $inputRow['lab_name'],
                $inputRow['platform'],
                $inputRow['sample'],
                $inputRow['result'],
                $inputRow['used'] ? 'Yes' : 'No',
                $inputRow['reason'],
                $inputRow['group'],
            ], false);
        }
        foreach (range('A', 'H') as $column) {
            $inputsSheet->getColumnDimension($column)->setAutoSize(true);
        }
        // Keep the long method lines from stretching column A.
        $inputsSheet->getColumnDimension('A')->setAutoSize(false)->setWidth(18);

        Application_Model_DbTable_AuditLog::record('Downloaded DTS Viral Load report - ' . ($result['shipment_code'] ?? '?'), 'shipment', [
            'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $result['shipment_code'] ?? ''],
        ]);

        $excel->setActiveSheetIndex(0);

        // $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($excel, 'Xlsx');
        Pt_Commons_SpreadsheetUtility::removeEmptyDefaultSheet($excel);
        $writer = IOFactory::createWriter($excel, 'Xlsx');
        $filename = $result['shipment_code'] . '-' . date('d-M-Y-H-i-s') . '.xlsx';
        $writer->save(TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $filename);
        return $filename;
    }

    /**
     * Batch fetch VL data for multiple participants to avoid N+1 queries.
     * Returns processed results keyed by map_id.
     *
     * @param int $shipmentId
     * @param array $mapIds Array of map_ids
     * @param string $shipmentAttributesJson JSON string of shipment attributes
     * @return array keyed by map_id, each containing the processed VL data
     */
    public function getDataForIndividualPDFBatch(int $shipmentId, array $mapIds, string $shipmentAttributesJson): array
    {
        $mapIds = array_values(array_filter(array_map('intval', $mapIds)));
        if (empty($mapIds)) {
            return [];
        }

        $schemeService = new Application_Service_Schemes();
        $vlAssayResultSet = $this->getVlAssay();
        $vlRange = $this->getVlRange($shipmentId);
        $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($shipmentAttributesJson);
        $methodOfEvaluation = $shipmentAttributes['methodOfEvaluation'] ?? 'standard';

        // Ensure vlRange is populated
        if ($vlRange == null || $vlRange == '' || count($vlRange) == 0) {
            $this->setVlRange($shipmentId);
            $vlRange = $this->getVlRange($shipmentId);
        }

        // Batch fetch all VL samples for all participants
        $samplesByMapId = $schemeService->getVlSamplesBatch($shipmentId, $mapIds);

        $result = [];
        foreach ($mapIds as $mapId) {
            $samples = $samplesByMapId[$mapId] ?? [];
            if (empty($samples)) {
                $result[$mapId] = [];
                continue;
            }

            // Process this participant's samples

            $toReturn = [];
            $counter = 0;

            foreach ($samples as $sample) {
                $responseAssay = Pt_Commons_JsonUtility::safeDecode($sample['attributes']);
                $assayId = $responseAssay['vl_assay'] ?? null;

                $toReturn[$counter]['vl_assay'] = $vlAssayResultSet[$assayId] ?? '';
                $toReturn[$counter]['sample_label'] = $sample['sample_label'];
                $toReturn[$counter]['shipment_map_id'] = $sample['map_id'];
                $toReturn[$counter]['shipment_id'] = $sample['shipment_id'];
                $toReturn[$counter]['responseDate'] = $sample['responseDate'] ?? $sample['created_on'] ?? null;
                $toReturn[$counter]['shipment_score'] = $sample['shipment_score'];
                $toReturn[$counter]['shipment_test_date'] = $sample['shipment_test_date'];
                $toReturn[$counter]['shipment_test_report_date'] = $sample['shipment_test_report_date'];
                $toReturn[$counter]['user_comment'] = $sample['user_comment'];
                $toReturn[$counter]['is_excluded'] = $sample['is_excluded'];
                $toReturn[$counter]['failure_reason'] = $sample['failure_reason'] ?? '';
                $toReturn[$counter]['is_pt_test_not_performed'] = $sample['is_pt_test_not_performed'];
                $toReturn[$counter]['shipment_receipt_date'] = $sample['shipment_receipt_date'];
                $toReturn[$counter]['max_score'] = $sample['max_score'] ?? null;
                $toReturn[$counter]['reported_viral_load'] = $sample['reported_viral_load'];
                $toReturn[$counter]['is_result_invalid'] = $sample['is_result_invalid'];
                $toReturn[$counter]['error_code'] = $sample['error_code'];

                $grade = 'Not Applicable';
                if (isset($vlRange[$assayId]) && isset($sample['sample_id']) && isset($vlRange[$assayId][$sample['sample_id']])) {
                    $sampleRange = $vlRange[$assayId][$sample['sample_id']];
                    $toReturn[$counter]['no_of_participants'] = $sampleRange['no_of_responses'] ?? 0;

                    if ($methodOfEvaluation == 'standard') {
                        $reportedVl = $sample['reported_viral_load'];
                        if (isset($reportedVl) && $reportedVl !== null && trim($reportedVl) !== '') {
                            $low = $sampleRange['low'] ?? 0;
                            $high = $sampleRange['high'] ?? 0;
                            if ($low <= $reportedVl && $high >= $reportedVl) {
                                $grade = 'Acceptable';
                            } else {
                                $sampleScore = $sample['sample_score'] ?? 0;
                                $grade = ($sampleScore > 0) ? 'Unacceptable' : '-';
                            }
                        } else {
                            $grade = 'Unacceptable';
                        }

                        $toReturn[$counter]['low'] = $sampleRange['low'] ?? 'Not Applicable';
                        $toReturn[$counter]['high'] = $sampleRange['high'] ?? 'Not Applicable';
                        $toReturn[$counter]['sd'] = $sampleRange['sd'] ?? 'Not Applicable';
                        $toReturn[$counter]['mean'] = $sampleRange['mean'] ?? 'Not Applicable';
                        $toReturn[$counter]['median'] = $sampleRange['median'] ?? 'Not Applicable';
                        $toReturn[$counter]['manualMean'] = $sampleRange['manual_mean'] ?? null;
                        $toReturn[$counter]['manualSd'] = $sampleRange['manual_sd'] ?? null;
                        $toReturn[$counter]['manualMedian'] = $sampleRange['manual_median'] ?? null;
                        $toReturn[$counter]['manual_low'] = $sampleRange['manual_low_limit'] ?? null;
                        $toReturn[$counter]['manual_high'] = $sampleRange['manual_high_limit'] ?? null;
                        $toReturn[$counter]['useRange'] = $sampleRange['use_range'] ?? 'calculated';
                        $toReturn[$counter]['zscore'] = $sample['z_score'] ?? 0;
                    } elseif ($methodOfEvaluation == 'iso17043') {
                        $calculatedScore = $sample['calculated_score'] ?? '';
                        if ($calculatedScore == 'pass') {
                            $grade = 'Acceptable';
                        } elseif ($calculatedScore == 'fail') {
                            $grade = 'Unacceptable';
                        } elseif ($calculatedScore == 'warn') {
                            $grade = 'Warning';
                        }

                        // A manual range entered as limits has no Q1/Q3: fall back to the entered limits
                        $toReturn[$counter]['low'] = $sampleRange['q1'] ?? $sampleRange['low'] ?? 'Not Applicable';
                        $toReturn[$counter]['high'] = $sampleRange['q3'] ?? $sampleRange['high'] ?? 'Not Applicable';
                        // The range exists, so a null here is a blank manual entry -- graded as 0 by evaluate()
                        $toReturn[$counter]['sd'] = $sampleRange['sd'] ?? 0;
                        $toReturn[$counter]['median'] = $sampleRange['median'] ?? 0;
                        // Standard uncertainty of the assigned value u(x_pt) = 1.25 * s* / sqrt(p) (ISO 13528).
                        $toReturn[$counter]['standard_uncertainty'] = $sampleRange['standard_uncertainty'] ?? null;
                        $toReturn[$counter]['zscore'] = $sample['z_score'] ?? 0;
                    }
                } else {
                    $toReturn[$counter]['low'] = 'Not Applicable';
                    $toReturn[$counter]['high'] = 'Not Applicable';
                    $toReturn[$counter]['sd'] = 'Not Applicable';
                    $toReturn[$counter]['mean'] = 'Not Applicable';
                    $toReturn[$counter]['median'] = 'Not Applicable';
                    $toReturn[$counter]['zscore'] = 0;
                }

                $toReturn[$counter]['grade'] = $grade;
                $counter++;
            }

            $result[$mapId] = $toReturn;
        }

        return $result;
    }

    public function getVlAssay($option = true)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $res = $db->fetchAll($db->select()->from('r_vl_assay')->where("`status` like 'active'"));
        $response = [];
        if ($option) {
            foreach ($res as $row) {
                $response[$row['id']] = $row['name'];
            }
            return $response;
        } else {
            return $res;
        }
    }

    public function fetchVlAssayByShipmentId($sid)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $totalSubquery = 'SELECT COUNT(*) FROM shipment_participant_map WHERE shipment_id = ' . $db->quote($sid);

        $query = $db->select()
            ->from(
                ['va' => 'r_vl_assay'],
                [
                    'assay_name' => 'va.short_name',
                    'total_participated' => new Zend_Db_Expr('COUNT(spm.map_id)'),
                    'percentage' => new Zend_Db_Expr(
                        "ROUND((COUNT(spm.map_id) * 100.0) / NULLIF(($totalSubquery), 0), 2)"
                    ),
                ]
            )
            ->joinLeft(
                ['spm' => 'shipment_participant_map'],
                new Zend_Db_Expr(
                    "JSON_UNQUOTE(JSON_EXTRACT(spm.attributes, '$.vl_assay')) = va.id
                 AND spm.shipment_id = " . $db->quote($sid)
                ),
                []
            )
            ->where("va.status LIKE 'active'")
            ->group(['va.id', 'va.short_name']);

        return $db->fetchAll($query);
    }

    /**
     * Reference statistics for one data set, by method of evaluation.
     *
     * Extracted from setVlRange() so a pooled peer group (several assays evaluated together)
     * is computed by exactly the same code as a single assay -- when the two drifted apart
     * they produced subtly different assigned values for the same numbers.
     *
     * @param array<int|float> $values reported viral loads, nulls already removed
     */
    private function calculateVlRangeStats(array $values, string $method): array
    {
        sort($values);

        if ('iso17043' === $method) {
            $median = QuantitativeCalculations::calculateMedian($values);
            $q1 = QuantitativeCalculations::calculateQuantile($values, 0.25);
            $q3 = QuantitativeCalculations::calculateQuantile($values, 0.75);
            $iqr = $q3 - $q1;
            $sd = 0.7413 * $iqr;
            $standardUncertainty = !empty($values) ? (1.25 * $sd) / sqrt(count($values)) : 0;

            if ($median == 0) {
                $isUncertaintyAcceptable = 'NA';
            } elseif ($standardUncertainty < (0.3 * $sd)) {
                $isUncertaintyAcceptable = 'yes';
            } else {
                $isUncertaintyAcceptable = 'no';
            }

            return [
                'q1' => $q1,
                'q3' => $q3,
                'iqr' => $iqr,
                'quartile_low' => $q1,
                'quartile_high' => $q3,
                'mean' => 0,
                'median' => $median,
                'sd' => $sd,
                'standard_uncertainty' => $standardUncertainty,
                'is_uncertainty_acceptable' => $isUncertaintyAcceptable,
                'cv' => 0,
                'low_limit' => $q1,
                'high_limit' => $q3,
            ];
        }

        // standard: drop outliers outside the 1.5 x IQR fence, then mean +/- 3 SD
        $q1 = QuantitativeCalculations::calculateQuantile($values, 0.25);
        $q3 = QuantitativeCalculations::calculateQuantile($values, 0.75);
        $iqr = $q3 - $q1;
        $iqrMultiplier = $iqr * 1.5;
        $quartileLowLimit = $q1 - $iqrMultiplier;
        $quartileHighLimit = $q3 + $iqrMultiplier;

        $newDataSet = [];
        foreach ($values as $a) {
            if ($a >= round($quartileLowLimit, 2) && $a <= round($quartileHighLimit, 2)) {
                $newDataSet[] = $a;
            }
        }

        $avg = QuantitativeCalculations::calculateMean($newDataSet);
        $sd = QuantitativeCalculations::calculateStandardDeviation($newDataSet);
        $cv = QuantitativeCalculations::calculateCoefficientOfVariation($newDataSet, $avg, $sd);

        return [
            'q1' => $q1,
            'q3' => $q3,
            'iqr' => $iqr,
            'quartile_low' => $quartileLowLimit,
            'quartile_high' => $quartileHighLimit,
            'mean' => $avg,
            'median' => 0,
            'sd' => $sd,
            'standard_uncertainty' => 0,
            'is_uncertainty_acceptable' => 'NA',
            'cv' => $cv,
            'low_limit' => $avg - ($sd * 3),
            'high_limit' => $avg + ($sd * 3),
        ];
    }

    /**
     * Assay groups configured on a shipment, as a list of lists of assay ids.
     *
     * A group makes several platforms share one peer group: their responses are pooled and the
     * resulting assigned value written to every member. Used where a platform family (e.g. the
     * Roche Cobas 5800/6800/8800) is too small individually to support its own consensus.
     * Per-shipment by design -- grouping is a judgement call about one round's participants.
     *
     * Singletons, unknown ids and duplicates are discarded; an assay may sit in only one group.
     */
    public static function getVlAssayGroups(?string $shipmentAttributesJson): array
    {
        $attributes = Pt_Commons_JsonUtility::safeDecode($shipmentAttributesJson);
        $raw = $attributes['vlAssayGroups'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $groups = [];
        $claimed = [];
        foreach ($raw as $members) {
            if (!is_array($members)) {
                continue;
            }
            $clean = [];
            foreach ($members as $assayId) {
                $assayId = (int) $assayId;
                if ($assayId > 0 && !isset($claimed[$assayId])) {
                    $claimed[$assayId] = true;
                    $clean[] = $assayId;
                }
            }
            // a group of one is just the assay on its own
            if (count($clean) > 1) {
                sort($clean);
                $groups[] = $clean;
            }
        }

        return $groups;
    }

    /**
     * Persist the assay groups for a shipment, merging into shipment_attributes.
     *
     * Stored per shipment rather than globally: which platforms may share a peer group depends
     * on who actually participated in that round. Returns the normalised groups as saved.
     */
    /**
     * Participants who reported on each assay in a shipment, keyed by assay id.
     *
     * Shown beside each platform when grouping, because "is this platform big enough on its own"
     * is the whole question the admin is answering.
     */
    public static function getVlAssayParticipantCounts($shipmentId): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $rows = $db->fetchAll(
            $db->select()
                ->from(['sp' => 'shipment_participant_map'], [
                    'assay' => new Zend_Db_Expr('sp.attributes->>"$.vl_assay"'),
                    'participants' => new Zend_Db_Expr('COUNT(DISTINCT sp.map_id)'),
                ])
                ->where('sp.shipment_id = ?', (int) $shipmentId)
                ->where("(sp.is_pt_test_not_performed LIKE 'yes') IS NOT TRUE")
                ->group('assay')
        );

        $counts = [];
        foreach ($rows as $row) {
            if ($row['assay'] !== null && $row['assay'] !== '') {
                $counts[(int) $row['assay']] = (int) $row['participants'];
            }
        }

        return $counts;
    }

    public static function saveVlAssayGroups($shipmentId, array $groups): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $shipmentId = (int) $shipmentId;

        $current = $db->fetchOne(
            $db->select()->from('shipment', ['shipment_attributes'])->where('shipment_id = ?', $shipmentId)
        );
        $attributes = Pt_Commons_JsonUtility::safeDecode($current);
        if (!is_array($attributes)) {
            $attributes = [];
        }

        // Normalise through the same reader the calculation uses, so what is stored is exactly
        // what will be honoured -- no silently-dropped singletons or duplicated members.
        $attributes['vlAssayGroups'] = $groups;
        $normalised = self::getVlAssayGroups(json_encode($attributes));
        $attributes['vlAssayGroups'] = $normalised;

        $db->update(
            'shipment',
            ['shipment_attributes' => json_encode($attributes)],
            $db->quoteInto('shipment_id = ?', $shipmentId)
        );

        return $normalised;
    }

    /**
     * Read-only audit of the statistics inputs: for every submitted result, whether it was used
     * in its sample's statistics and, if not, why. Mirrors the selection rules in setVlRange()
     * (on-time responses, invalid results dropped, minimum group size counted on all eligible
     * responses, pooled groups, "Other" and small platforms scored against the largest
     * platform, and the 1.5 x IQR fence for the standard method). Keep the two in step.
     *
     * @return array{method: string, minimum: int, rows: list<array<string, mixed>>, summary: list<array<string, mixed>>}
     */
    public function getStatisticsInputs(int $shipmentId): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $shipment = $db->fetchRow($db->select()->from('shipment')->where('shipment_id = ?', $shipmentId));
        $attributes = Pt_Commons_JsonUtility::safeDecode($shipment['shipment_attributes'] ?? null);
        $method = $attributes['methodOfEvaluation'] ?? 'standard';
        $minimum = ('iso17043' === $method) ? 18 : 6;

        $assayNames = $this->getVlAssay();
        $groups = self::getVlAssayGroups($shipment['shipment_attributes'] ?? null);
        $groupOf = [];
        $groupLabels = [];
        foreach ($groups as $groupIndex => $members) {
            foreach ($members as $memberAssayId) {
                $groupOf[$memberAssayId] = $groupIndex;
            }
            $groupLabels[$groupIndex] = 'Pooled: ' . implode(' + ', array_map(
                static fn ($id) => $assayNames[$id] ?? (string) $id,
                $members
            ));
        }

        $results = $db->fetchAll($db->select()
            ->from(['ref' => 'reference_result_vl'], ['sample_id', 'sample_label'])
            ->join(['s' => 'shipment'], 's.shipment_id = ref.shipment_id', [])
            ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id = s.shipment_id', [
                'map_id',
                'assay' => new Zend_Db_Expr('sp.attributes->>"$.vl_assay"'),
                'other_assay' => new Zend_Db_Expr('sp.attributes->>"$.other_assay"'),
                'is_pt_test_not_performed',
                'on_time' => new Zend_Db_Expr(Application_Service_Evaluation::sqlResponseAccepted()),
            ])
            ->join(['p' => 'participant'], 'p.participant_id = sp.participant_id', ['unique_identifier', 'lab_name'])
            ->joinLeft(['res' => 'response_result_vl'], 'res.shipment_map_id = sp.map_id AND res.sample_id = ref.sample_id', ['reported_viral_load', 'is_result_invalid'])
            ->where('ref.shipment_id = ?', $shipmentId)
            ->where('ref.control != 1')
            ->where("sp.shipment_test_report_date IS NOT NULL OR sp.is_pt_test_not_performed = 'yes'")
            ->order(['p.unique_identifier', 'ref.sample_id']));

        // Eligible = would be selected by setVlRange(). Group size counts every eligible row
        // (a blank or invalid result still counts towards the minimum), values exclude them.
        $eligibleCount = [];
        $usable = [];
        foreach ($results as $i => $row) {
            $invalid = in_array($row['is_result_invalid'] ?? '', ['invalid', 'error'], true);
            $eligible = $row['is_pt_test_not_performed'] !== 'yes' && (int) $row['on_time'] === 1;
            $results[$i]['eligible'] = $eligible;
            $results[$i]['has_value'] = !$invalid && $row['reported_viral_load'] !== null;
            if ($eligible) {
                $eligibleCount[$row['assay']][$row['sample_id']] = ($eligibleCount[$row['assay']][$row['sample_id']] ?? 0) + 1;
                if ($results[$i]['has_value']) {
                    $usable[$row['assay']][$row['sample_id']][] = (float) $row['reported_viral_load'];
                }
            }
        }

        // Which group each assay/sample was computed in, the same way setVlRange() decides it.
        $computed = [];
        $donorAssay = null;
        $donorCount = 0;
        foreach ($assayNames as $assayId => $assayName) {
            if (isset($groupOf[$assayId]) || $assayId == 6 || !isset($eligibleCount[$assayId])) {
                continue;
            }
            foreach ($eligibleCount[$assayId] as $sampleId => $count) {
                if ($count > $minimum) {
                    $computed[$assayId][$sampleId] = ['label' => $assayName, 'values' => $usable[$assayId][$sampleId] ?? []];
                    if ($count > $donorCount) {
                        $donorAssay = $assayId;
                        $donorCount = $count;
                    }
                }
            }
        }
        foreach ($groups as $groupIndex => $members) {
            $sampleIds = [];
            foreach ($members as $memberAssayId) {
                $sampleIds += array_fill_keys(array_keys($eligibleCount[$memberAssayId] ?? []), true);
            }
            foreach (array_keys($sampleIds) as $sampleId) {
                $pooled = [];
                foreach ($members as $memberAssayId) {
                    $pooled = array_merge($pooled, $usable[$memberAssayId][$sampleId] ?? []);
                }
                if (count($pooled) > $minimum) {
                    foreach ($members as $memberAssayId) {
                        $computed[$memberAssayId][$sampleId] = ['label' => $groupLabels[$groupIndex], 'values' => $pooled];
                    }
                }
            }
        }

        // Standard method drops values outside the 1.5 x IQR fence before the mean and SD.
        $fences = [];
        if ('standard' === $method) {
            foreach ($computed as $assayId => $samples) {
                foreach ($samples as $sampleId => $group) {
                    $stats = $this->calculateVlRangeStats($group['values'], 'standard');
                    $fences[$assayId][$sampleId] = [round($stats['quartile_low'], 2), round($stats['quartile_high'], 2)];
                }
            }
        }

        $donorLabel = null !== $donorAssay ? ($assayNames[$donorAssay] ?? (string) $donorAssay) : null;
        $rows = [];
        $summary = [];
        foreach ($results as $row) {
            $assayId = $row['assay'];
            $sampleId = $row['sample_id'];
            $platform = $assayNames[$assayId] ?? ('' !== (string) $assayId ? (string) $assayId : 'Not reported');
            if ($assayId == 6 && !empty($row['other_assay'])) {
                $platform .= ' - ' . $row['other_assay'];
            }
            $group = $computed[$assayId][$sampleId]['label'] ?? null;
            $used = false;
            $reason = '';

            if ($row['is_pt_test_not_performed'] === 'yes') {
                $reason = 'PT not performed';
            } elseif (!$row['eligible']) {
                $reason = 'Late response';
            } elseif (!isset($assayNames[$assayId])) {
                $reason = 'Platform not recognised';
            } elseif (!$row['has_value']) {
                $reason = in_array($row['is_result_invalid'] ?? '', ['invalid', 'error'], true)
                    ? 'Invalid / error result'
                    : 'No result reported for this sample';
            } elseif (null === $group) {
                // Platform ID 6 is the reserved "Other" slot: never analysed on its own, even if renamed.
                $reason = ($assayId == 6 ? 'Platform recorded under the reserved "Other" slot, which is never analysed on its own' : 'Platform has ' . $minimum . ' or fewer results for this sample')
                    . (null !== $donorLabel
                        ? '; scored against ' . $donorLabel . ' statistics'
                        : '; no platform reached the minimum, so not evaluated');
                $group = null !== $donorLabel ? 'Scored against: ' . $donorLabel : 'Not evaluated';
            } elseif (isset($fences[$assayId][$sampleId])
                && ((float) $row['reported_viral_load'] < $fences[$assayId][$sampleId][0] || (float) $row['reported_viral_load'] > $fences[$assayId][$sampleId][1])) {
                $reason = 'Outside the 1.5 x IQR outlier fence';
            } else {
                $used = true;
            }

            $rows[] = [
                'lab_id' => $row['unique_identifier'],
                'lab_name' => $row['lab_name'],
                'platform' => $platform,
                'sample' => $row['sample_label'],
                'result' => $row['has_value'] ? (float) $row['reported_viral_load'] : ($row['is_result_invalid'] ? ucwords($row['is_result_invalid']) : ''),
                'used' => $used,
                'reason' => $reason,
                'group' => $group ?? '',
            ];

            if (null !== $group && !str_starts_with($group, 'Scored against') && 'Not evaluated' !== $group) {
                $key = $group . "\0" . $row['sample_label'];
                $summary[$key] ??= ['group' => $group, 'sample' => $row['sample_label'], 'used' => 0, 'not_used' => 0];
                $summary[$key][$used ? 'used' : 'not_used']++;
            }
        }

        return ['method' => $method, 'minimum' => $minimum, 'rows' => $rows, 'summary' => array_values($summary)];
    }

    public function setVlRange($shipmentId)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['s' => 'shipment'])
            ->where('shipment_id = ? ', $shipmentId);
        $shipment = $db->fetchRow($sql);

        $beforeSetVlRangeData = $db->fetchAll($db->select()->from('reference_vl_calculation', ['*'])
            ->where('shipment_id = ?', $shipmentId));
        $oldQuantRange = [];
        foreach ($beforeSetVlRangeData as $beforeSetVlRangeRow) {
            $oldQuantRange[$beforeSetVlRangeRow['vl_assay']][$beforeSetVlRangeRow['sample_id']] = $beforeSetVlRangeRow;
        }

        $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($shipment['shipment_attributes']);

        $method = isset($shipmentAttributes['methodOfEvaluation']) ? $shipmentAttributes['methodOfEvaluation'] : 'standard';

        // Assays configured to share a peer group on this shipment. Members are handled by the
        // grouped pass further down, never by the per-assay loop, so their responses are pooled
        // once and the same assigned value written to each of them.
        $assayGroups = self::getVlAssayGroups($shipment['shipment_attributes']);
        $groupOfAssay = [];
        foreach ($assayGroups as $groupIndex => $members) {
            foreach ($members as $memberAssayId) {
                $groupOfAssay[$memberAssayId] = $groupIndex;
            }
        }

        $db->delete('reference_vl_calculation', "use_range IS NOT NULL and use_range not like 'manual' AND " . $db->quoteInto('shipment_id = ?', $shipmentId));

        $sql = $db->select()->from(['ref' => 'reference_result_vl'], ['shipment_id', 'sample_id'])
            ->join(['s' => 'shipment'], 's.shipment_id=ref.shipment_id', [])
            ->join(['sp' => 'shipment_participant_map'], 's.shipment_id=sp.shipment_id', ['participant_id', 'assay' => new Zend_Db_Expr('sp.attributes->>"$.vl_assay"')])
            ->joinLeft(['res' => 'response_result_vl'], 'res.shipment_map_id = sp.map_id and res.sample_id = ref.sample_id', ['reported_viral_load', 'z_score', 'is_result_invalid'])
            ->where('sp.shipment_id = ? ', $shipmentId)
            ->where(Application_Service_Evaluation::sqlResponseAccepted())
            //->where("(sp.is_excluded LIKE 'yes') IS NOT TRUE")
            ->where("(sp.is_pt_test_not_performed LIKE 'yes') IS NOT TRUE");

        $response = $db->fetchAll($sql);

        $sampleWise = [];
        foreach ($response as $row) {
            $invalidValues = ['invalid', 'error'];

            if (!empty($row['is_result_invalid']) && in_array($row['is_result_invalid'], $invalidValues)) {
                $row['reported_viral_load'] = null;
            }

            $sampleWise[$row['assay']][$row['sample_id']][] = $row['reported_viral_load'];
        }

        $vlAssayArray = $this->getVlAssay();

        $skippedAssays = [];
        $skippedAssays[] = 6; // adding "Others" to skippedAssays as it will always be skipped

        $responseCounter = [];

        // Fewest responses an assay needs for its own range (inclusive). ISO 17043 needs at
        // least 18; standard keeps its historical "more than 6".
        $minimumRequiredResponses = 7;
        if ('iso17043' == $method) {
            $minimumRequiredResponses = 18;
        }

        foreach ($vlAssayArray as $vlAssayId => $vlAssayName) {

            if (!isset($sampleWise[$vlAssayId])) {
                continue;
            }

            // Grouped assays are computed from the pooled data set below. Skipping here also keeps
            // them out of $skippedAssays, so they never borrow another platform's range.
            if (isset($groupOfAssay[$vlAssayId])) {
                continue;
            }

            // IMPORTANT: If the reported samples for an Assay are < $minimumRequiredResponses
            // then we use the ranges of the Assay with maximum responses

            foreach ($sampleWise[$vlAssayId] as $sample => $reportedVl) {

                if ($vlAssayId != 6 && !empty($reportedVl) && count($reportedVl) >= $minimumRequiredResponses) {
                    $responseCounter[$vlAssayId] = count($reportedVl);

                    $inputArray = array_filter(
                        $reportedVl,
                        static function ($value) {
                            return !is_null($value);
                        }
                    );

                    $data = $this->calculateVlRangeStats($inputArray, $method) + [
                        'shipment_id' => $shipmentId,
                        'vl_assay' => $vlAssayId,
                        'no_of_responses' => count($inputArray),
                        'sample_id' => $sample,
                        'calculated_on' => new Zend_Db_Expr('now()'),
                    ];

                    // Carry manual figures across on EVERY recalculation, not only when the row is
                    // currently set to Manual. Storing a manual value and using it are separate
                    // questions: this used to delete an admin's typed numbers the moment a sample
                    // was switched back to System and the ranges were recalculated.
                    $previous = $oldQuantRange[$vlAssayId][$sample] ?? null;
                    if (!empty($previous)) {
                        foreach ([
                            'manual_q1', 'manual_q3', 'manual_cv', 'manual_iqr',
                            'manual_quartile_high', 'manual_quartile_low',
                            'manual_low_limit', 'manual_high_limit', 'manual_mean',
                            'manual_median', 'manual_sd', 'manual_standard_uncertainty',
                            'manual_is_uncertainty_acceptable', 'updated_on',
                        ] as $manualColumn) {
                            $data[$manualColumn] = $previous[$manualColumn] ?? null;
                        }
                        if (($previous['use_range'] ?? '') === 'manual') {
                            $data['use_range'] = 'manual';
                        }
                    }

                    $db->delete('reference_vl_calculation', $db->quoteInto('vl_assay = ?', $vlAssayId) . ' AND ' . $db->quoteInto('sample_id = ?', $sample) . ' AND ' . $db->quoteInto('shipment_id = ?', $shipmentId));

                    $db->insert('reference_vl_calculation', $data);
                } else {

                    if (isset($oldQuantRange[$vlAssayId][$sample]) && !empty($oldQuantRange[$vlAssayId][$sample]) && $oldQuantRange[$vlAssayId][$sample]['use_range'] != 'manual') {
                        $db->delete('reference_vl_calculation', $db->quoteInto('vl_assay = ?', $vlAssayId) . ' AND ' . $db->quoteInto('shipment_id = ?', $shipmentId));
                    }

                    $skippedAssays[] = $vlAssayId;
                    $skippedResponseCounter[$vlAssayId] = count($reportedVl);
                }
            }
        }

        // Grouped assays: pool the members' responses per sample, compute one range from the
        // combined data set, and write it to every member of the group. A group that is still
        // under the threshold falls back to the donor range exactly like a lone small assay.
        foreach ($assayGroups as $groupIndex => $members) {
            $pooled = [];
            foreach ($members as $memberAssayId) {
                foreach ($sampleWise[$memberAssayId] ?? [] as $sample => $reportedVl) {
                    $pooled[$sample] = array_merge($pooled[$sample] ?? [], $reportedVl);
                }
            }

            foreach ($pooled as $sample => $reportedVl) {
                $inputArray = array_filter(
                    $reportedVl,
                    static function ($value) {
                        return !is_null($value);
                    }
                );

                if (count($inputArray) < $minimumRequiredResponses) {
                    foreach ($members as $memberAssayId) {
                        $skippedAssays[] = $memberAssayId;
                        $skippedResponseCounter[$memberAssayId] = count($sampleWise[$memberAssayId][$sample] ?? []);
                    }
                    continue;
                }

                $stats = $this->calculateVlRangeStats($inputArray, $method);

                foreach ($members as $memberAssayId) {
                    $data = $stats + [
                        'shipment_id' => $shipmentId,
                        'vl_assay' => $memberAssayId,
                        'no_of_responses' => count($inputArray),
                        'sample_id' => $sample,
                        'calculated_on' => new Zend_Db_Expr('now()'),
                        // Grouping and a manual range are competing answers to the same question,
                        // and grouping is the more specific instruction, so it wins. The manual
                        // values are carried over untouched so nothing the admin typed is lost.
                        'use_range' => 'calculated',
                    ];

                    $previous = $oldQuantRange[$memberAssayId][$sample] ?? null;
                    if (!empty($previous)) {
                        foreach ([
                            'manual_q1', 'manual_q3', 'manual_cv', 'manual_iqr',
                            'manual_quartile_high', 'manual_quartile_low',
                            'manual_low_limit', 'manual_high_limit', 'manual_mean',
                            'manual_median', 'manual_sd', 'manual_standard_uncertainty',
                            'manual_is_uncertainty_acceptable', 'updated_on',
                        ] as $manualColumn) {
                            $data[$manualColumn] = $previous[$manualColumn] ?? null;
                        }
                    }

                    $db->delete(
                        'reference_vl_calculation',
                        $db->quoteInto('vl_assay = ?', $memberAssayId)
                            . ' AND ' . $db->quoteInto('sample_id = ?', $sample)
                            . ' AND ' . $db->quoteInto('shipment_id = ?', $shipmentId)
                    );
                    $db->insert('reference_vl_calculation', $data);
                }
            }
        }

        // Okay now we are going to take the assay with maximum responses and use its range for assays having < $minimumRequiredResponses

        $skippedAssays = array_unique($skippedAssays);
        arsort($responseCounter);
        reset($responseCounter);
        $maxResponsesAssay = key($responseCounter);

        $sql = $db->select()->from(['rvc' => 'reference_vl_calculation'])
            // ->where('rvc.vl_assay = ?', $maxAssay)
            ->where('rvc.shipment_id = ?', $shipmentId);

        if (isset($maxResponsesAssay) && $maxResponsesAssay != '') {
            $sql->where('rvc.vl_assay = ?', $maxResponsesAssay);
        }
        $res = $db->fetchAll($sql);

        foreach ($skippedAssays as $vlAssayId) {
            foreach ($res as $row) {

                $sample = $row['sample_id'];
                $row['vl_assay'] = $vlAssayId;
                $row['no_of_responses'] = $skippedResponseCounter[$vlAssayId] ?? 0;

                // if there are no responses then continue
                // (this is especially put to check and remove vl assay = 6 if no one used "Others")
                // Why? because we manually inserted "6" into skippedAssays at the top of this function
                if (empty($row['no_of_responses']) || $row['no_of_responses'] == 0) {
                    continue;
                }

                // Same rule as above: preserve what was typed, regardless of what is in force.
                $previous = $oldQuantRange[$vlAssayId][$sample] ?? null;
                if (!empty($previous)) {
                    foreach ([
                        'manual_q1', 'manual_q3', 'manual_cv', 'manual_iqr',
                        'manual_quartile_high', 'manual_quartile_low',
                        'manual_low_limit', 'manual_high_limit', 'manual_mean',
                        'manual_median', 'manual_sd', 'manual_standard_uncertainty',
                        'manual_is_uncertainty_acceptable', 'updated_on',
                    ] as $manualColumn) {
                        $row[$manualColumn] = $previous[$manualColumn] ?? null;
                    }
                    if (($previous['use_range'] ?? '') === 'manual') {
                        $row['use_range'] = 'manual';
                    }
                }

                $db->delete('reference_vl_calculation', ['vl_assay = ?' => $row['vl_assay'], 'sample_id = ?' => $row['sample_id'], 'shipment_id = ?' => $row['shipment_id']]);
                $db->insert('reference_vl_calculation', $row);
            }
        }
    }

    public function getVlRange($sId, $sampleId = null)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['rvc' => 'reference_vl_calculation'])
            ->join(['ref' => 'reference_result_vl'], 'rvc.sample_id = ref.sample_id', ['sample_label'])
            ->join(['a' => 'r_vl_assay'], 'a.id = rvc.vl_assay', ['assay_name' => 'name'])
            ->where('rvc.shipment_id = ?', $sId);

        if ($sampleId != null) {
            $sql = $sql->where('rvc.sample_id = ?', $sampleId);
        }

        $res = $db->fetchAll($sql);
        $response = [];
        foreach ($res as $row) {

            $assay = $row['vl_assay'];
            $sampleId = $row['sample_id'];

            $response[$assay][$sampleId]['sample_id'] = $row['sample_id'];
            $response[$assay][$sampleId]['vl_assay'] = $row['vl_assay'];
            $response[$assay][$sampleId]['no_of_responses'] = $row['no_of_responses'];
            $response[$assay][$sampleId]['assay_name'] = $row['assay_name'];
            $response[$assay][$sampleId]['sample_label'] = $row['sample_label'];
            $response[$assay][$sampleId]['use_range'] = $row['use_range'] ?? 'calculated';

            if (!empty($row['use_range']) && $row['use_range'] == 'manual') {
                $response[$assay][$sampleId]['q1'] = $row['manual_q1'];
                $response[$assay][$sampleId]['q3'] = $row['manual_q3'];
                $response[$assay][$sampleId]['quartile_low'] = $row['manual_quartile_low'];
                $response[$assay][$sampleId]['quartile_high'] = $row['manual_quartile_high'];
                $response[$assay][$sampleId]['low'] = $row['manual_low_limit'];
                $response[$assay][$sampleId]['high'] = $row['manual_high_limit'];
                $response[$assay][$sampleId]['mean'] = $row['manual_mean'];
                $response[$assay][$sampleId]['median'] = $row['manual_median'];
                $response[$assay][$sampleId]['sd'] = $row['manual_sd'];
                $response[$assay][$sampleId]['standard_uncertainty'] = $row['manual_standard_uncertainty'];
                $response[$assay][$sampleId]['is_uncertainty_acceptable'] = $row['manual_is_uncertainty_acceptable'];
            } else {
                $response[$assay][$sampleId]['q1'] = $row['q1'];
                $response[$assay][$sampleId]['q3'] = $row['q3'];
                $response[$assay][$sampleId]['quartile_low'] = $row['quartile_low'];
                $response[$assay][$sampleId]['quartile_high'] = $row['quartile_high'];
                $response[$assay][$sampleId]['low'] = $row['low_limit'];
                $response[$assay][$sampleId]['high'] = $row['high_limit'];
                $response[$assay][$sampleId]['mean'] = $row['mean'];
                $response[$assay][$sampleId]['median'] = $row['median'];
                $response[$assay][$sampleId]['sd'] = $row['sd'];
                $response[$assay][$sampleId]['standard_uncertainty'] = $row['standard_uncertainty'];
                $response[$assay][$sampleId]['is_uncertainty_acceptable'] = $row['is_uncertainty_acceptable'];
            }
        }
        return $response;
    }

    public function getVlRangeInformation($sId, $sampleId = null)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['rvc' => 'reference_vl_calculation'], ['*'])
            ->join(['ref' => 'reference_result_vl'], $db->quoteInto('rvc.sample_id = ref.sample_id AND ref.shipment_id = ?', $sId), ['sample_label'])
            ->joinLeft(['a' => 'r_vl_assay'], 'a.id = rvc.vl_assay', ['assay_name' => 'name'])
            ->join(['s' => 'shipment'], 'rvc.shipment_id = s.shipment_id')
            ->where('rvc.shipment_id = ?', $sId)
            ->order(['sample_label', 'assay_name']);

        if (!empty($sampleId)) {
            $sql = $sql->where('rvc.sample_id = ?', $sampleId);
        }

        $res = $db->fetchAll($sql);

        // if no data found, then it means we do not have enough responses to calculate
        // get the data from r_vl_assay table and show blank or 0 values for all fields
        if (empty($res)) {
            $sql = $db->select()->from(['a' => 'r_vl_assay'], ['assay_name' => 'name', 'vl_assay' => 'id'])
                ->joinLeft(['s' => 'shipment'], $db->quoteInto('s.shipment_id = ?', $sId))
                ->join(['ref' => 'reference_result_vl'], $db->quoteInto('ref.shipment_id = ?', $sId), ['sample_label', 'sample_id'])
                ->order(['sample_label', 'assay_name']);

            $res = $db->fetchAll($sql);
        }

        $shipmentAttributes = !empty($res[0]['shipment_attributes']) ? Pt_Commons_JsonUtility::safeDecode($res[0]['shipment_attributes']) : null;
        $methodOfEvaluation = $shipmentAttributes['methodOfEvaluation'] ?? 'standard';

        $response = [];

        $response['method_of_evaluation'] = $methodOfEvaluation;

        foreach ($res as $row) {

            $response[$row['sample_id']][$row['vl_assay']]['shipment_id'] = $row['shipment_id'] ?? null;
            $response[$row['sample_id']][$row['vl_assay']]['sample_label'] = $row['sample_label'] ?? null;
            $response[$row['sample_id']][$row['vl_assay']]['sample_id'] = $row['sample_id'] ?? null;
            $response[$row['sample_id']][$row['vl_assay']]['vl_assay'] = $row['vl_assay'] ?? null;
            $response[$row['sample_id']][$row['vl_assay']]['assay_name'] = $row['assay_name'] ?? null;
            $response[$row['sample_id']][$row['vl_assay']]['low'] = $row['low_limit'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['high'] = $row['high_limit'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['mean'] = $row['mean'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['median'] = $row['median'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['sd'] = $row['sd'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['standard_uncertainty'] = $row['standard_uncertainty'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['is_uncertainty_acceptable'] = $row['is_uncertainty_acceptable'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['manual_mean'] = $row['manual_mean'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['manual_median'] = $row['manual_median'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['manual_sd'] = $row['manual_sd'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['manual_low_limit'] = $row['manual_low_limit'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['manual_high_limit'] = $row['manual_high_limit'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['use_range'] = $row['use_range'] ?? 0;
            $response[$row['sample_id']][$row['vl_assay']]['method_of_evaluation'] = $methodOfEvaluation;

            if (!isset($response['updated_on'])) {
                $response['updated_on'] = $row['updated_on'] ?? null;
            }
            if (!isset($response['calculated_on'])) {
                $response['calculated_on'] = $row['calculated_on'] ?? null;
            }
        }

        return $response;
    }

    public function updateVlInformation($params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        foreach ($params['sampleId'] as $assayId => $samples) {
            foreach ($samples as $sampid) {
                //$data['manual_low_limit'] = $params['manualLow'][$assayId][$sampid];
                //$data['manual_high_limit'] = $params['manualHigh'][$assayId][$sampid];
                $data['use_range'] = $params['useRange'][$assayId][$sampid];
                $data['updated_on'] = new Zend_Db_Expr('now()');
                //echo "shipment_id = ".base64_decode($params['sid'])." and sample_id = " . $sampid . " and "." vl_assay = " . $assayId ;
                $db->update('reference_vl_calculation', $data, ['shipment_id = ?' => base64_decode($params['sid']), 'sample_id = ?' => $sampid, 'vl_assay = ?' => $assayId]);
            }
        }
    }

    /**
     * Fetch the manual/system range values for ALL samples of a single assay in a
     * shipment. Powers the per-assay bulk manual-range editor.
     */
    public function getVlBulkAssayValues($shipmentId, $vlAssay)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $shipmentId = (int) $shipmentId;
        $vlAssay = (int) $vlAssay;

        $shipment = $db->fetchRow($db->select()->from('shipment', ['shipment_attributes'])->where('shipment_id = ?', $shipmentId));
        $shipmentAttributes = !empty($shipment['shipment_attributes']) ? Pt_Commons_JsonUtility::safeDecode($shipment['shipment_attributes']) : null;
        $method = $shipmentAttributes['methodOfEvaluation'] ?? 'standard';

        $assayName = $db->fetchOne($db->select()->from('r_vl_assay', ['name'])->where('id = ?', $vlAssay));

        // every sample for the shipment, left-joined to any existing calc row for this assay
        $sql = $db->select()
            ->from(['ref' => 'reference_result_vl'], ['sample_id', 'sample_label'])
            ->joinLeft(
                ['rvc' => 'reference_vl_calculation'],
                'rvc.sample_id = ref.sample_id AND rvc.shipment_id = ref.shipment_id AND ' . $db->quoteInto('rvc.vl_assay = ?', $vlAssay),
                ['low_limit', 'high_limit', 'mean', 'median', 'sd', 'use_range', 'manual_q1', 'manual_q3', 'manual_iqr', 'manual_quartile_low', 'manual_quartile_high', 'manual_mean', 'manual_median', 'manual_sd', 'manual_cv', 'manual_standard_uncertainty', 'manual_low_limit', 'manual_high_limit']
            )
            ->where('ref.shipment_id = ?', $shipmentId)
            ->order(['ref.sample_label', 'ref.sample_id']);

        return [
            'method'      => $method,
            'assay_name'  => $assayName,
            'vl_assay'    => $vlAssay,
            'shipment_id' => $shipmentId,
            'samples'     => $db->fetchAll($sql),
        ];
    }

    /**
     * Save manual ranges for every sample of a single assay in one go. A sample with
     * at least one manual value entered is flipped to use_range='manual'; a sample left
     * entirely blank reverts to use_range='calculated' (manual columns cleared).
     */
    public function updateVlManualValueBulk($params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $shipmentId = (int) base64_decode($params['shipmentId'] ?? '');
        $vlAssay = (int) base64_decode($params['vlAssay'] ?? '');

        if (empty($shipmentId) || empty($vlAssay) || empty($params['sampleIds']) || !is_array($params['sampleIds'])) {
            return null;
        }

        // POST array key => DB column
        $fieldMap = [
            'manualQ1'                  => 'manual_q1',
            'manualQ3'                  => 'manual_q3',
            'manualIqr'                 => 'manual_iqr',
            'manualQuartileLow'         => 'manual_quartile_low',
            'manualQuartileHigh'        => 'manual_quartile_high',
            'manualMean'                => 'manual_mean',
            'manualMedian'              => 'manual_median',
            'manualSd'                  => 'manual_sd',
            'manualCv'                  => 'manual_cv',
            'manualStandardUncertainty' => 'manual_standard_uncertainty',
            'manualLowLimit'            => 'manual_low_limit',
            'manualHighLimit'           => 'manual_high_limit',
        ];

        $db->beginTransaction();
        try {
            foreach ($params['sampleIds'] as $sampleId) {
                $sampleId = (int) $sampleId;
                if (empty($sampleId)) {
                    continue;
                }

                $data = [];
                $hasAnyValue = false;
                foreach ($fieldMap as $postKey => $col) {
                    $val = isset($params[$postKey][$sampleId]) ? trim((string) $params[$postKey][$sampleId]) : '';
                    $data[$col] = ($val === '') ? null : $val;
                    if ($val !== '') {
                        $hasAnyValue = true;
                    }
                }

                if ($hasAnyValue) {
                    $data['use_range'] = 'manual';
                    $data['updated_on'] = new Zend_Db_Expr('now()');
                } else {
                    $data['use_range'] = 'calculated';
                }

                $where = $db->quoteInto('shipment_id = ?', $shipmentId)
                    . $db->quoteInto(' AND sample_id = ?', $sampleId)
                    . $db->quoteInto(' AND vl_assay = ?', $vlAssay);

                // a calc row may not exist yet (e.g. sub-threshold assay) - insert if missing
                $exists = $db->fetchOne($db->select()->from('reference_vl_calculation', ['shipment_id'])
                    ->where('shipment_id = ?', $shipmentId)
                    ->where('sample_id = ?', $sampleId)
                    ->where('vl_assay = ?', $vlAssay));

                if ($exists !== false && $exists !== null) {
                    $db->update('reference_vl_calculation', $data, $where);
                } else {
                    $data['shipment_id'] = $shipmentId;
                    $data['sample_id'] = $sampleId;
                    $data['vl_assay'] = $vlAssay;
                    $db->insert('reference_vl_calculation', $data);
                }
            }
            $db->commit();
            return $params['shipmentId'];
        } catch (Throwable $e) {
            $db->rollBack();
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }
}
