<?php

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf;

class Application_Model_Tb
{
    private $db = null;
    public $common;
    private $consensusCache = [];

    public function __construct()
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->common = new Application_Service_Common();
    }

    public function evaluate($shipmentResult, $shipmentId)
    {
        $counter = 0;
        $maxScore = 0;
        $finalResult = null;
        $passingScore = Pt_Commons_SchemeConfig::get('tb.passPercentage') ?? 100;

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $this->getConsensusResults($shipmentId);

        // A kept manual override keeps its result, findings and exclusion, so the reset
        // leaves those rows alone. The override branch below reads final_result back.
        $this->db->update(
            'shipment_participant_map',
            ['failure_reason' => null, 'is_followup' => 'no', 'is_excluded' => 'no', 'final_result' => null],
            ['shipment_id = ?' => $shipmentId, "manual_override <> 'yes'"]
        );
        $this->db->update(
            'shipment_participant_map',
            [
                'is_excluded' => 'yes',
                'shipment_score' => 0,
                'documentation_score' => 0,
                'final_result' => 3,
                'failure_reason' => json_encode([['warning' => 'Excluded from Evaluation']]),
            ],
            "shipment_id = $shipmentId AND ((IFNULL(is_pt_test_not_performed, 'no') = 'yes') OR (response_status is not null AND response_status = 'draft'))"
        );

        foreach ($shipmentResult as $shipment) {
            Pt_Commons_MiscUtility::updateHeartbeat('shipment', 'shipment_id', $shipmentId);
            if ($shipment['response_status'] === 'draft' || $shipment['is_pt_test_not_performed'] === 'yes') {
                continue;
            }

            // setting the following as no by default. Might become 'yes' if some conditions match
            $shipment['is_excluded'] = 'no';
            $shipment['is_followup'] = 'no';

            $totalScore = $calculatedScore = $maxScore = 0;
            $scoreResult = '';
            $failureReason = $results = [];

            $results = $this->getTbSamplesForParticipant($shipmentId, $shipment['participant_id']);

            // No response / could not test / late → EXCLUDED, never failed (shared rule).
            if (Application_Service_Evaluation::excludeNonResponder($db, $shipment, $results)) {
                $shipment['is_excluded'] = 'yes';
            }

            if (Application_Service_Evaluation::isLateResponse($shipment)) {
                $failureReason[] = [
                    'warning' => 'Response was submitted after the last response date.',
                ];
                $shipment['is_excluded'] = 'yes';
                $shipment['is_response_late'] = 'yes';
                $db->update(
                    'shipment_participant_map',
                    [
                        'failure_reason' => json_encode($failureReason),
                    ],
                    ['map_id = ?' => $shipment['map_id']]
                );
                Application_Service_Evaluation::saveLateStatus($db, $shipment);
            } else {
                $shipment['is_response_late'] = 'no';
            }
            if ($shipment['response_status'] === 'responded') {
                foreach ($results as $result) {
                    // Per sample: a sample with no result must not keep the previous one's points
                    $calculatedScore = 0;

                    //if Sample is not mandatory, we will skip the evaluation
                    if (0 == $result['mandatory']) {
                        $this->db->update('response_result_tb', ['calculated_score' => 'N.A.'], ['shipment_map_id = ?' => $result['map_id'], 'sample_id = ?' => $result['sample_id']]);
                        continue;
                    }

                    $assayShortName = '';
                    $attributes = isset($result['attributes']) ? Pt_Commons_JsonUtility::safeDecode($result['attributes']) : [];
                    if (isset($attributes['assay_name'])) {
                        $assayShortName = $this->getTbAssayShortName($attributes['assay_name']);
                    } elseif (isset($attributes['other_assay_name'])) {
                        $assayShortName = strtolower($attributes['other_assay_name']);
                    }

                    if (!empty($assayShortName) && $assayShortName == 'microscopy') {
                        // Assay is Microscopy
                        if (isset($result['mtb_detected']) && $result['mtb_detected'] != null) {
                            // For Negative Reference Results, the reported result should be negative
                            if ($result['reference_mtb_detected'] == 'negative') {
                                if ($result['mtb_detected'] == $result['reference_mtb_detected']) {
                                    if (0 == $result['control']) {
                                        $calculatedScore = $result['sample_score'];
                                        $totalScore += $calculatedScore;
                                    }
                                } else {
                                    if ($result['sample_score'] > 0) {
                                        $calculatedScore = 0;
                                        $totalScore += $calculatedScore;
                                        $failureReason[]['warning'] = 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly';
                                    }
                                }
                            } else {
                                // For Non-Negative Reference Results, the reported result can be a bit flexible
                                $positiveResults = ['scanty', '1+', '2+', '3+'];
                                $awardedScore = 0;
                                //If they detect any positive result, then they should be awarded 0.5
                                if (in_array($result['mtb_detected'], $positiveResults)) {
                                    // if they report any of the positive results, then they should be awarded 0.5
                                    $awardedScore = 0.5;
                                    if (!in_array($result['reference_mtb_detected'], $positiveResults)) {
                                        $calculatedScore = 0;
                                        $failureReason[]['warning'] = 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly';
                                    } elseif ($result['mtb_detected'] == $result['reference_mtb_detected']) {
                                        // if they report the same result as the reference, then they should be awarded 1
                                        $awardedScore = 1;
                                    } elseif ($result['reference_mtb_detected'] == 'scanty' && in_array($result['mtb_detected'], ['scanty', '1+'])) {
                                        // for scanty, if they report scanty or 1+, then they should be awarded 1
                                        $awardedScore = 1;
                                    } elseif ($result['reference_mtb_detected'] == '1+' && in_array($result['mtb_detected'], ['scanty', '1+', '2+'])) {
                                        // for 1+, if they report scanty, 1+ or 2+, then they should be awarded 1
                                        $awardedScore = 1;
                                    } elseif ($result['reference_mtb_detected'] == '2+' && in_array($result['mtb_detected'], ['1+', '2+', '3+'])) {
                                        // for 2+, if they report 1+, 2+ or 3+, then they should be awarded 1
                                        $awardedScore = 1;
                                    } elseif ($result['reference_mtb_detected'] == '3+' && in_array($result['mtb_detected'], ['2+', '3+'])) {
                                        // for 3+, if they report 2+ or 3+, then they should be awarded 1
                                        $awardedScore = 1;
                                    }
                                    if (0 == $result['control']) {
                                        $calculatedScore = $awardedScore * $result['sample_score'];
                                    }
                                    Pt_Commons_LoggerUtility::logInfo('Reference Result: ' . $result['reference_mtb_detected'] . ' - Reported Result: ' . $result['mtb_detected'] . ' - Awarded Score: ' . $calculatedScore);
                                } else {
                                    if ($result['sample_score'] > 0) {
                                        $calculatedScore = 0;
                                        $failureReason[]['warning'] = 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly';
                                    }
                                }
                                $totalScore += $calculatedScore;
                            }
                        } else {
                            if ($result['sample_score'] > 0) {
                                $calculatedScore = 0;
                                $totalScore += $calculatedScore;
                                $failureReason[]['warning'] = 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly';
                            }
                        }
                    } else {
                        // Assay is Xpert MTB/RIF

                        $result['mtb_detected'] = self::normalizeMTBDetection($result['mtb_detected']);
                        $result['reference_mtb_detected'] = self::normalizeMTBDetection($result['reference_mtb_detected']);

                        $notAControl = $result['control'] == 0;
                        if (isset($result['drug_resistance_test']) && !empty($result['drug_resistance_test']) && $result['drug_resistance_test'] != 'yes') {

                            // matching reported and reference results without Rif
                            if (isset($result['mtb_detected']) && !empty($result['mtb_detected'])) {
                                if ($result['mtb_detected'] == $result['reference_mtb_detected']) {
                                    // if it is not a control, we can award score
                                    if ($notAControl) {
                                        $calculatedScore = $result['sample_score'];
                                        $totalScore += $calculatedScore;
                                    }
                                } else {
                                    if ($result['sample_score'] > 0) {
                                        $failureReason[]['warning'] = 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly';
                                    }
                                }
                            } else {
                                if ($result['sample_score'] > 0) {
                                    $failureReason[]['warning'] = 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly';
                                }
                            }
                        } else {

                            // matching reported and reference results with rif
                            if (!empty($result['mtb_detected']) && !empty($result['rif_resistance'])) {
                                $mtbDetectedMatches = $result['mtb_detected'] == $result['reference_mtb_detected'];

                                // For participants who selected N/A for MTB Detected, we will treat RIF as indeterminate
                                // if ($result['mtb_detected'] == 'detected' && $result['rif_resistance'] == 'na') {
                                //     $result['rif_resistance'] = 'indeterminate';
                                // }

                                // // For samples that have N/A reference result for MTB Detected, we will treat RIF as indeterminate
                                // if ($result['reference_mtb_detected'] == 'detected' && $result['reference_rif_resistance'] == 'na') {
                                //     $result['reference_rif_resistance'] = 'indeterminate';
                                // }

                                // // For participants who selected N/A for MTB NOT Detected, we will treat RIF as Not Detected
                                // if ($result['mtb_detected'] == 'not-detected' && $result['rif_resistance'] == 'na') {
                                //     $result['rif_resistance'] = 'not-detected';
                                // }

                                // // For samples that have N/A reference result for MTB Detected, we will treat RIF as indeterminate
                                // if ($result['reference_mtb_detected'] == 'not-detected' && $result['reference_rif_resistance'] == 'na') {
                                //     $result['reference_rif_resistance'] = 'not-detected';
                                // }

                                $rifResistanceMatches = $result['rif_resistance'] == $result['reference_rif_resistance'];

                                // if it is not a control, we can award score
                                if ($notAControl) {
                                    $calculatedScore = 0;

                                    // Check for invalid, error, or no-result in mtb_detected
                                    if (in_array($result['mtb_detected'], ['invalid', 'error', 'no-result'])) {
                                        $calculatedScore = $result['sample_score'] * 0.25;
                                    }
                                    // mtb detected matches but rif resistance does not match
                                    elseif ($mtbDetectedMatches && !$rifResistanceMatches) {

                                        if (
                                            $result['mtb_detected'] == 'detected' &&
                                            (in_array($result['rif_resistance'], ['indeterminate']) ||
                                                in_array($result['reference_rif_resistance'], ['indeterminate', 'na']))
                                        ) {
                                            $calculatedScore = $result['sample_score'] * 0.5;
                                        } elseif ($result['mtb_detected'] == 'not-detected' && $result['rif_resistance'] == 'na') {
                                            $calculatedScore = $result['sample_score'];
                                        }
                                    }
                                    // both mtb detected and rif resistance matches
                                    elseif ($mtbDetectedMatches && $rifResistanceMatches) {
                                        $calculatedScore = $result['sample_score'];
                                    }

                                    // elseif ($mtbDetectedMatches && (in_array($result['reference_rif_resistance'], ['indeterminate', 'na']))) {
                                    //     if ($mtbDetectedMatches && $rifResistanceMatches) {
                                    //         $calculatedScore = $result['sample_score'];
                                    //     } elseif (in_array($result['rif_resistance'], ['detected', 'not-detected'])) {
                                    //         $calculatedScore = $result['sample_score'] * 0.5;
                                    //     }
                                    // } elseif ($mtbDetectedMatches && !$rifResistanceMatches && (in_array($result['rif_resistance'], ['indeterminate', 'na']))) {
                                    //     $calculatedScore = $result['sample_score'] * 0.5;
                                    // } elseif ($mtbDetectedMatches && $rifResistanceMatches) {
                                    //     $calculatedScore = $result['sample_score'];
                                    // } else {
                                    //     $calculatedScore = 0;
                                    // }

                                    $totalScore += $calculatedScore;
                                } else {
                                    $calculatedScore = 0;
                                }
                            } else {
                                if ($result['sample_score'] > 0) {
                                    $failureReason[]['warning'] = 'Control/Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was reported wrongly';
                                }
                            }
                        }
                    }

                    if (0 == $result['control']) {
                        $maxScore += $result['sample_score'];
                    }

                    $db->update(
                        'response_result_tb',
                        ['calculated_score' => $calculatedScore],
                        ['shipment_map_id = ?' => $result['map_id'], 'sample_id = ?' => $result['sample_id']]
                    );
                }
                if ($maxScore > 0 && $totalScore > 0) {
                    $totalScore = ($totalScore / $maxScore) * 100;
                }
            } else {
                $shipment['is_excluded'] = 'yes';
            }

            // if we are excluding this result, then let us not give pass/fail
            if ($shipment['is_excluded'] == 'yes' || $shipment['is_pt_test_not_performed'] == 'yes') {
                $finalResult = '';
                $totalScore = 0;
                $responseScore = 0;
                $shipmentResult[$counter]['shipment_score'] = $responseScore;
                $shipmentResult[$counter]['documentation_score'] = 0;
                // $shipmentResult[$counter]['display_result'] = '';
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
                    $failureReason[]['warning'] = "Participant did not meet the score criteria (Participant Score - <strong>$totalScore</strong> and Required Score - <strong>$passingScore</strong>)";
                }

                // if any of the results have failed, then the final result is fail
                if ($scoreResult == 'Fail') {
                    $finalResult = 2;
                } else {
                    $finalResult = 1;
                }
                $shipmentResult[$counter]['shipment_score'] = $totalScore = round($totalScore, 2);
                $shipmentResult[$counter]['max_score'] = 100; //$maxScore;
                $shipmentResult[$counter]['final_result'] = $finalResult;

                $shipmentResult[$counter]['failure_reason'] = $failureReason = json_encode($failureReason);
            }
            /* Manual result override changes */
            if (isset($shipment['manual_override']) && $shipment['manual_override'] == 'yes') {
                $sql = $db->select()
                    ->from('shipment_participant_map')
                    ->where('map_id = ?', $shipment['map_id']);
                $shipmentOverall = $db->fetchRow($sql);
                if (!empty($shipmentOverall)) {
                    $shipmentResult[$counter]['shipment_score'] = $shipmentOverall['shipment_score'];
                    $shipmentResult[$counter]['documentation_score'] = $shipmentOverall['documentation_score'];
                    if (!isset($shipmentOverall['final_result']) || $shipmentOverall['final_result'] == '') {
                        $shipmentOverall['final_result'] = 2;
                    }
                    $db->update(
                        'shipment_participant_map',
                        [
                            'shipment_score' => $shipmentOverall['shipment_score'],
                            'documentation_score' => $shipmentOverall['documentation_score'],
                            'final_result' => $shipmentOverall['final_result'],
                        ],
                        ['map_id = ?' => $shipment['map_id']]
                    );
                }
            } else {
                // let us update the total score in DB
                $db->update(
                    'shipment_participant_map',
                    [
                        'shipment_score' => $totalScore,
                        'final_result' => $finalResult,
                        'failure_reason' => $failureReason,
                    ],
                    ['map_id = ?' => $shipment['map_id']]
                );
            }
            $counter++;
        }

        // Participant scores are stored as a percentage, so the shipment's maximum is 100.
        // Summary reports compare each lab's score with it to count full scores.
        $db->update('shipment', [
            'max_score' => 100,
            'status' => 'evaluated',
        ], ['shipment_id = ?' => $shipmentId]);
        return $shipmentResult;
    }

    public static function normalizeMTBDetection($value)
    {
        return in_array(strtolower($value), ['very-low', 'low', 'medium', 'high', 'trace', 'very low']) ? 'detected' : $value;
    }

    public function getTbSamplesForParticipant($sId, $pId, $type = null)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(
                ['ref' => 'reference_result_tb'],
                [
                    'sample_id',
                    'sample_label',
                    'tb_isolate',
                    'reference_mtb_detected' => 'mtb_detected',
                    'reference_rif_resistance' => 'rif_resistance',
                    'control',
                    'mandatory',
                    'sample_score',
                    'request_attributes',
                ]
            )
            ->join(['s' => 'shipment'], 's.shipment_id=ref.shipment_id')
            ->join(['spm' => 'shipment_participant_map'], 's.shipment_id=spm.shipment_id')
            ->joinLeft(
                ['res' => 'response_result_tb'],
                'res.shipment_map_id = spm.map_id AND res.sample_id = ref.sample_id',
                [
                    'mtb_detected',
                    'rif_resistance',
                    'probe_d',
                    'probe_c',
                    'probe_e',
                    'probe_b',
                    'spc_xpert',
                    'spc_xpert_ultra',
                    'probe_a',
                    'is1081_is6110',
                    'rpo_b1',
                    'rpo_b2',
                    'rpo_b2',
                    'rpo_b3',
                    'rpo_b4',
                    'instrument_serial_no',
                    'gene_xpert_module_no',
                    'test_date',
                    'tester_name',
                    'error_code',
                    'calculated_score',
                    'responseDate' => 'res.created_on',
                    'response_attributes',
                ]
            )
            ->joinLeft(['rtb' => 'r_tb_assay'], 'spm.attributes->>"$.assay_name" =rtb.id')
            ->where('spm.shipment_id = ?', $sId)
            ->order('ref.sample_id ASC');
        // ->where("spm.participant_id = ?", $pId)
        if (!empty($pId)) {
            $sql = $sql->where('spm.participant_id = ?', $pId);
        }
        if (isset($type) && $type == 'shipment') {
            $sql = $sql->group('ref.sample_id');
        }
        $rows = $db->fetchAll($sql);

        return Pt_Commons_MiscUtility::sortBySampleLabelNatural($rows);
    }

    public function getAllTbAssays()
    {
        $tbAssayDb = new Application_Model_DbTable_TbAssay();
        return $tbAssayDb->fetchAllTbAssay();
    }

    public function getTbAssayName($assayId)
    {
        $tbAssayDb = new Application_Model_DbTable_TbAssay();
        return $tbAssayDb->getTbAssayName($assayId);
    }

    public function getTbAssayShortName($assayId)
    {
        $tbAssayDb = new Application_Model_DbTable_TbAssay();
        return $tbAssayDb->getTbAssayShortName($assayId);
    }

    public function getTbAssayDrugResistanceStatus($assayId)
    {
        $tbAssayDb = new Application_Model_DbTable_TbAssay();
        return $tbAssayDb->fetchTbAssayDrugResistanceStatus($assayId);
    }

    /**
     * The Response Status cell of the results export. A participant who submitted a
     * "could not test" declaration still responded, so 'nottested' reads as Responded.
     * The "Is PT Panel Not Tested?" column carries the tested or not tested split.
     */
    public static function responseStatusForExport(?string $status): string
    {
        $status = (string) $status;
        if ($status === 'nottested') {
            return 'Responded';
        }
        return ucwords($status);
    }

    public function generateTbExcelReport($shipmentId)
    {
        try {
            ini_set('memory_limit', '-1');
            $config = Pt_Commons_SchemeConfig::get('tb');

            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $excel = new \PhpOffice\PhpSpreadsheet\Spreadsheet();

            $query = $db->select()->from('shipment', ['shipment_id', 'shipment_code', 'scheme_type', 'number_of_samples'])
                ->where('shipment_id = ?', $shipmentId);
            $result = $db->fetchRow($query);
            $refResult = [];

            if ($result['scheme_type'] == 'tb') {

                $refQuery = $db->select()->from(['refRes' => 'reference_result_tb'])
                    ->where('refRes.shipment_id = ?', $shipmentId);
                $refResult = $db->fetchAll($refQuery);
            }

            //<------------ Participant List Details Start -----

            $headings = [
                'Participant Code',
                'Participant Name',
                'Institute Name',
                'Department',
                'Country',
                'Address',
                'Province',
                'District',
                'City',
                'Facility Telephone',
                'Email',
                'Report PDF Downloaded On',
                'Summary PDF Downloaded On',
            ];

            $participantSheet = new Worksheet($excel, 'Participant List');
            $excel->addSheet($participantSheet, 0);
            $participantSheet->setTitle('Participant List', true);

            $sql = $db->select()->from(['s' => 'shipment'], ['s.shipment_id', 's.shipment_code', 's.number_of_samples'])
                ->join(['spm' => 'shipment_participant_map'], 'spm.shipment_id=s.shipment_id', [
                    'spm.map_id',
                    'spm.participant_id',
                    'spm.attributes',
                    'spm.shipment_test_date',
                    'spm.shipment_receipt_date',
                    'spm.shipment_test_report_date',
                    'spm.supervisor_approval',
                    'spm.participant_supervisor',
                    'spm.shipment_score',
                    'spm.documentation_score',
                    'spm.user_comment',
                    'spm.final_result',
                    'pt_test_not_performed_comments',
                    'pt_not_tested_reason',
                    'failure_reason',
                    'report_download_metadata',
                    'is_pt_test_not_performed' => new Zend_Db_Expr("
                    CASE WHEN
                        (is_pt_test_not_performed = '' OR is_pt_test_not_performed IS NULL OR is_pt_test_not_performed like 'no') AND (response_status = 'responded')
                    THEN
                        'Tested'
                    ELSE
                        IF((response_status like 'noresponse'), 'No Response' ,  IF((is_pt_test_not_performed like 'yes'), 'Not Tested' ,'No Response'))
                    END
                    "),
                    'response_status' => new Zend_Db_Expr("CASE WHEN (response_status = 'noresponse') THEN 'No Response' ELSE response_status END"),
                ])
                ->join(['p' => 'participant'], 'p.participant_id=spm.participant_id', ['p.unique_identifier', 'p.institute_name', 'p.department_name', 'p.lab_name', 'p.region', 'p.first_name', 'p.last_name', 'p.address', 'p.city', 'p.mobile', 'p.email', 'p.status', 'province' => 'p.state', 'p.district'])
                ->joinLeft(['pmp' => 'participant_manager_map'], 'pmp.participant_id=p.participant_id', ['pmp.dm_id'])
                ->joinLeft(['dm' => 'data_manager'], 'dm.dm_id=pmp.dm_id', ['dm.institute', 'dataManagerFirstName' => 'dm.first_name', 'dataManagerLastName' => 'dm.last_name'])
                ->joinLeft(['c' => 'countries'], 'c.id=p.country', ['iso_name'])
                ->joinLeft(['st' => 'r_site_type'], 'st.r_stid=p.site_type', ['st.site_type'])
                ->joinLeft(['en' => 'enrollments'], 'en.participant_id=p.participant_id', ['en.enrolled_on'])
                ->joinLeft(['rtb' => 'r_tb_assay'], 'spm.attributes->>"$.assay_name" =rtb.id', ['short_name', 'assayName' => 'name'])
                ->joinLeft(['ntr' => 'r_response_not_tested_reasons'], 'spm.pt_not_tested_reason = ntr.ntr_id', ['ntTestedReason' => 'ntr_reason'])
                ->where('s.shipment_id = ?', $shipmentId)
                ->group(['spm.map_id']);
            // Admin pages see every lab; a data manager sees only their own labs.
            $scopedDmId = Application_Service_Common::getScopedDmId();
            if ($scopedDmId !== null) {
                $sql = $sql
                    ->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.participant_id=p.participant_id', ['pmm.dm_id'])
                    ->where('pmm.dm_id = ?', $scopedDmId);
            }
            $shipmentResult = $db->fetchAll($sql);
            $currentRow = 1;

            $participantListSheetData = [];

            if (isset($shipmentResult) && !empty($shipmentResult)) {
                $currentRow += 1;
                foreach ($shipmentResult as $key => $aRow) {
                    if ($result['scheme_type'] == 'tb') {
                        $resQuery = $db->select()->from(
                            ['rrtb' => 'response_result_tb'],
                            [
                                'sample_id',
                                'response_attributes',
                                'assay_id',
                                'mtb_detected' => new Zend_Db_Expr("IF((mtb_detected like 'na' AND mtb_detected like 'NA'), 'N/A', mtb_detected)"),
                                'rif_resistance' => new Zend_Db_Expr("IF((rif_resistance like 'na' AND rif_resistance like 'NA'), 'N/A', rif_resistance)"),
                                'probe_d' => new Zend_Db_Expr("IF((probe_d like 'na' AND probe_d like 'NA'), 'N/A', probe_d)"),
                                'probe_c' => new Zend_Db_Expr("IF((probe_c like 'na' AND probe_c like 'NA'), 'N/A', probe_c)"),
                                'probe_e' => new Zend_Db_Expr("IF((probe_e like 'na' AND probe_e like 'NA'), 'N/A', probe_e)"),
                                'probe_b' => new Zend_Db_Expr("IF((probe_b like 'na' AND probe_b like 'NA'), 'N/A', probe_b)"),
                                'spc_xpert' => new Zend_Db_Expr("IF((spc_xpert like 'na' AND spc_xpert like 'NA'), 'N/A', spc_xpert)"),
                                'spc_xpert_ultra' => new Zend_Db_Expr("IF((spc_xpert_ultra like 'na' AND spc_xpert_ultra like 'NA'), 'N/A', spc_xpert_ultra)"),
                                'probe_a' => new Zend_Db_Expr("IF((probe_a like 'na' AND probe_a like 'NA'), 'N/A', probe_a)"),
                                'test_date' => new Zend_Db_Expr("IF((test_date like 'na' AND test_date like 'NA'), 'N/A', test_date)"),
                                'is1081_is6110' => new Zend_Db_Expr("IF((is1081_is6110 like 'na' AND is1081_is6110 like 'NA'), 'N/A', is1081_is6110)"),
                                'rpo_b1' => new Zend_Db_Expr("IF((rpo_b1 like 'na' AND rpo_b1 like 'NA'), 'N/A', rpo_b1)"),
                                'rpo_b2' => new Zend_Db_Expr("IF((rpo_b2 like 'na' AND rpo_b2 like 'NA'), 'N/A', rpo_b2)"),
                                'rpo_b3' => new Zend_Db_Expr("IF((rpo_b3 like 'na' AND rpo_b3 like 'NA'), 'N/A', rpo_b3)"),
                                'rpo_b4' => new Zend_Db_Expr("IF((rpo_b4 like 'na' AND rpo_b4 like 'NA'), 'N/A', rpo_b4)"),
                                'instrument_serial_no' => new Zend_Db_Expr("IF((instrument_serial_no like 'na' AND instrument_serial_no like 'NA'), 'N/A', instrument_serial_no)"),
                                'gene_xpert_module_no' => new Zend_Db_Expr("IF((gene_xpert_module_no like 'na' AND gene_xpert_module_no like 'NA'), 'N/A', gene_xpert_module_no)"),
                                'tester_name',
                                'error_code' => new Zend_Db_Expr("IF((error_code like 'na' AND error_code like 'NA'), 'N/A', error_code)"),
                                'error_code',
                                'calculated_score',
                            ]
                        )
                            ->where('rrtb.shipment_map_id = ?', $aRow['map_id']);
                        $shipmentResult[$key]['response'] = $db->fetchAll($resQuery);
                    }
                    $participantRow = [];
                    $participantRow[] = $aRow['unique_identifier'];
                    $participantRow[] = $aRow['first_name'] . ' ' . $aRow['last_name'];
                    $participantRow[] = $aRow['institute_name'];
                    $participantRow[] = $aRow['department_name'];
                    $participantRow[] = $aRow['iso_name'];
                    $participantRow[] = $aRow['address'];
                    $participantRow[] = $aRow['province'];
                    $participantRow[] = $aRow['district'];
                    $participantRow[] = $aRow['city'];
                    $participantRow[] = $aRow['mobile'];
                    $participantRow[] = strtolower($aRow['email']);

                    $reportTime = Pt_Commons_JsonUtility::safeDecode($aRow['report_download_metadata']);
                    $participantRow[] = Pt_Commons_General::excelDateFormat($reportTime['latest_individual_report_on']);
                    $participantRow[] = Pt_Commons_General::excelDateFormat($reportTime['latest_summary_report_on']);

                    $currentRow++;
                    $shipmentCode = $aRow['shipment_code'];

                    $participantListSheetData[] = $participantRow;
                    //unset($participantRow);
                }
            }

            $participantSheet->fromArray($headings, null, 'A1');
            $this->common->centerAndBoldRowInSheet($participantSheet, 'A1');

            $participantSheet->fromArray($participantListSheetData, null, 'A2');

            //------------- Participant List Details End ------>

            //<-------- Second sheet start
            $reportHeadings = [
                'Country',
                'Participant Code',
                'Participant Name',
                'Region',
                'Shipment Receipt Date',
                'Testing Date',
                'Date Reported (' . Pt_Commons_DateUtility::appTimezoneLabel() . ')',
                'Assay Name',
                'Assay Lot',
                'Assay Expiration',
                'Response Status',
                'Is PT Panel Not Tested?',
                'Not Tested Reason',
            ];

            $reportHeadings = $this->addTbSampleNameInArray($shipmentId, $reportHeadings, true);

            array_push($reportHeadings, 'Comments');
            array_push($reportHeadings, 'Reason for Failure');
            array_push($reportHeadings, 'Total Score');
            array_push($reportHeadings, 'Final Result');
            /* Feed Back Response Section */
            /* $feedbackOption = $common->getConfig('participant_feedback');
            if (isset($feedbackOption) && !empty($feedbackOption) && $feedbackOption == 'yes') {
                $questions = $common->getFeedBackQuestions($shipmentId, $reportHeadings);
                if (isset($questions) && !empty($questions['question'])) {
                    $reportHeadings = $questions['heading'];
                }
            } */
            $resultReportedSheet = new Worksheet($excel, 'Results Reported');
            $excel->addSheet($resultReportedSheet, 1);
            $resultReportedSheet->setTitle('Results Reported', true);

            $currentRow = 1;

            $resultReportedSheet->fromArray($reportHeadings, null, 'A1');
            $this->common->centerAndBoldRowInSheet($resultReportedSheet, 'A1');

            //<-------- Sheet three heading -------
            $panelScoreSheet = new Worksheet($excel, 'Panel Score');
            $excel->addSheet($panelScoreSheet, 2);
            $panelScoreSheet->setTitle('Panel Score', true);
            $panelScoreHeadings = ['Participant Code', 'Participant Name'];
            $panelScoreHeadings = $this->addTbSampleNameInArray($shipmentId, $panelScoreHeadings);
            array_push($panelScoreHeadings, 'Test# Correct', '% Correct', 'Reason for Failure');
            $sheetThreeRow = 1;

            $panelScoreSheet->fromArray($panelScoreHeadings, null, 'A1');
            $this->common->centerAndBoldRowInSheet($panelScoreSheet, 'A1');
            //---------- Sheet Three heading ------->

            $totalScoreSheet = new Worksheet($excel, 'Total Score');
            $excel->addSheet($totalScoreSheet, 3);
            $totalScoreSheet->setTitle('Total Score', true);
            $totalScoreHeadings = [
                'Participant Code',
                'Participant Name',
                'No. of Panels Correct (N=' . $result['number_of_samples'] . ')',
                'Panel Score(100% Conv.)',
                'Panel Score(90% Conv.)',
                'Documentation Score(100% Conv.)',
                'Documentation Score(10% Conv.)',
                'Total Score',
                'Overall Performance',
            ];

            $totScoreRow = 1;
            //$totScoreHeadingsCount = count($totalScoreHeadings);

            $totalScoreSheet->fromArray($totalScoreHeadings, null, 'A1');
            $this->common->centerAndBoldRowInSheet($totalScoreSheet, 'A1');

            //---------- Document Score Sheet Heading (Sheet Four)------->
            $currentRow = 2;
            $sheetThreeRow = 2;
            $docScoreRow = 3;
            $totScoreRow = 2;

            if (isset($shipmentResult) && !empty($shipmentResult)) {

                foreach ($shipmentResult as $aRow) {
                    $txtColor = '000000';
                    if ($aRow['final_result'] != 1 || ($aRow['shipment_score'] + $aRow['documentation_score']) == 0) {
                        $txtColor = 'F66257';
                    }

                    $r = 1;
                    $k = 1;
                    $shipmentTestDate = '';
                    $panelScoreColumn = 1;
                    $totScoreCol = 1;

                    $attributes = Pt_Commons_JsonUtility::safeDecode($aRow['attributes']);

                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit((string) ($aRow['iso_name'] ?? ''))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($aRow['unique_identifier'])->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name'])->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($aRow['region'])->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    if (
                        isset($aRow['shipment_receipt_date']) &&
                        trim($aRow['shipment_receipt_date']) != ''
                    ) {
                        $aRow['shipment_receipt_date'] = Pt_Commons_General::excelDateFormat($aRow['shipment_receipt_date']);
                    }

                    if (
                        isset($aRow['shipment_test_date']) &&
                        trim($aRow['shipment_test_date']) != '' &&
                        trim($aRow['shipment_test_date']) != '0000-00-00'
                    ) {
                        $shipmentTestDate = Pt_Commons_General::excelDateFormat($aRow['shipment_test_date']);
                    }
                    $expiryDate = '';
                    if (isset($attributes['expiry_date']) && trim($attributes['expiry_date']) != '' && trim($attributes['expiry_date']) != '0000-00-00') {
                        $expiryDate = Pt_Commons_General::excelDateFormat($attributes['expiry_date']);
                    }
                    $reportedDate = Pt_Commons_DateUtility::responseDateForDisplay($aRow['shipment_test_report_date'] ?? null, 'd/m/Y') ?? '';
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($aRow['shipment_receipt_date'])->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($shipmentTestDate)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($reportedDate)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit((isset($aRow['assayName']) && !empty($aRow['assayName'])) ? $aRow['assayName'] : '')->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit((isset($attributes['assay_lot_number']) && !empty($attributes['assay_lot_number'])) ? $attributes['assay_lot_number'] : '')->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($expiryDate)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit(self::responseStatusForExport($aRow['response_status']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    //$aRow['is_pt_test_not_performed'] = (!empty($aRow['is_pt_test_not_performed'] && $aRow['is_pt_test_not_performed'] == 'yes') ? true : false);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit($aRow['is_pt_test_not_performed'] ?? 'Not Tested')->getStyle()->getFont()->getColor()->setARGB($txtColor);
                    $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                        ->setValueExplicit(Application_Model_DbTable_ResponseNotTestedReasons::reasonText($aRow['pt_not_tested_reason'] ?? null, $aRow['ntTestedReason'] ?? null, $aRow['pt_test_not_performed_comments'] ?? null))->getStyle()->getFont()->getColor()->setARGB($txtColor);

                    $panelScoreSheet->getCell(Coordinate::stringFromColumnIndex($panelScoreColumn++) . $sheetThreeRow)
                        ->setValueExplicit(($aRow['unique_identifier']));
                    $panelScoreSheet->getCell(Coordinate::stringFromColumnIndex($panelScoreColumn++) . $sheetThreeRow)
                        ->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name']);

                    if (isset($config['documentationScore']) && $config['documentationScore'] > 0) {
                        $documentScore = (($aRow['documentation_score'] / $config['documentationScore']) * 100);
                    } else {
                        $documentScore = 0;
                    }

                    //<------------ Total score sheet ------------

                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit(($aRow['unique_identifier']));
                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit($aRow['first_name'] . ' ' . $aRow['last_name']);

                    //------------ Total score sheet ------------>
                    if (count($aRow['response']) > 0) {
                        $countCorrectResult = 0;
                        for ($k = 0; $k < $aRow['number_of_samples']; $k++) {
                            // For participants who selected N/A for MTB NOT Detected, we will treat RIF as Not Detected
                            if (strtolower($aRow['response'][$k]['mtb_detected']) == 'not-detected' && $aRow['response'][$k]['rif_resistance'] == 'N/A') {
                                $aRow['response'][$k]['rif_resistance'] = 'N/A';
                            }
                            if (strtolower($aRow['response'][$k]['mtb_detected']) == 'error') {
                                $aRow['response'][$k]['rif_resistance'] = 'error';
                            }
                            if (strtolower($aRow['response'][$k]['mtb_detected']) == 'invalid') {
                                $aRow['response'][$k]['rif_resistance'] = 'invalid';
                            }
                            if (strtolower($aRow['response'][$k]['mtb_detected']) == 'no-result') {
                                $aRow['response'][$k]['rif_resistance'] = 'no-result';
                            }
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['mtb_detected']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['rif_resistance']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((int) ($aRow['response'][$k]['calculated_score'] ?? 0), DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            if (isset($aRow['short_name']) && !empty($aRow['short_name']) && $aRow['short_name'] == 'xpert-mtb-rif') {
                                $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['spc_xpert']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            } elseif (isset($aRow['short_name']) && !empty($aRow['short_name']) && $aRow['short_name'] == 'xpert-mtb-rif-ultra') {
                                $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['spc_xpert_ultra']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            }

                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['probe_d'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['probe_c'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['probe_e'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['probe_b'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['probe_a'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['is1081_is6110'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['rpo_b1'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['rpo_b2'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['rpo_b3'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit((float) $aRow['response'][$k]['rpo_b4'], DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['instrument_serial_no']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['gene_xpert_module_no']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['test_date']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['tester_name']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                            $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)->setValueExplicit(ucwords($aRow['response'][$k]['error_code']))->getStyle()->getFont()->getColor()->setARGB($txtColor);
                        }
                        for ($f = 0; $f < $aRow['number_of_samples']; $f++) {
                            $panelScoreSheet->getCell(Coordinate::stringFromColumnIndex($panelScoreColumn) . $sheetThreeRow)->setValueExplicit($aRow['response'][$f]['calculated_score'], DataType::TYPE_NUMERIC);
                            if (isset($aRow['response'][$f]['calculated_score']) && $aRow['response'][$f]['calculated_score'] == 20 && $aRow['response'][$f]['sample_id'] == $refResult[$f]['sample_id']) {
                                $countCorrectResult++;
                            }
                        }
                        $panelScoreSheet->getCell(Coordinate::stringFromColumnIndex($panelScoreColumn) . $sheetThreeRow)->setValueExplicit($countCorrectResult, DataType::TYPE_NUMERIC);

                        $totPer = round((($countCorrectResult / $aRow['number_of_samples']) * 100), 2);
                        $panelScoreSheet->getCell(Coordinate::stringFromColumnIndex($panelScoreColumn) . $sheetThreeRow)->setValueExplicit($totPer, DataType::TYPE_NUMERIC);

                        $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                            ->setValueExplicit($aRow['user_comment'])->getStyle()->getFont()->getColor()->setARGB($txtColor);

                        $warning = (isset($aRow['failure_reason']) && !empty($aRow['failure_reason'])) ? Pt_Commons_JsonUtility::safeDecode($aRow['failure_reason']) : '';
                        $warning = (isset($warning) && !empty($warning)) ? html_entity_decode(strip_tags((string) $warning[0]['warning']), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
                        $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                            ->setValueExplicit($warning)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                        $panelScoreSheet->getCell(Coordinate::stringFromColumnIndex($panelScoreColumn) . $sheetThreeRow)->setValueExplicit($warning);

                        $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                            ->setValueExplicit(($aRow['shipment_score'] + $aRow['documentation_score']), DataType::TYPE_NUMERIC)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                        $finalResult = 'Not Tested';
                        if ($aRow['final_result'] == 1) {
                            $finalResult = 'Pass';
                        } elseif ($aRow['final_result'] == 2) {
                            $finalResult = 'Fail';
                        }
                        $resultReportedSheet->getCell(Coordinate::stringFromColumnIndex($r++) . $currentRow)
                            ->setValueExplicit($finalResult)->getStyle()->getFont()->getColor()->setARGB($txtColor);
                        /* Feed Back Response Section */
                        /* if (isset($feedbackOption) && !empty($feedbackOption) && $feedbackOption == 'yes') {
                            $feedbackDb = new Application_Model_DbTable_FeedBackTable();
                            }
                             */
                        foreach ([$countCorrectResult, $totPer, ($totPer * 0.9)] as $row) {
                            $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)->setValueExplicit($row, DataType::TYPE_NUMERIC);
                        }
                    } else {
                        for ($f = 0; $f < 3; $f++) {
                            $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)->setValueExplicit(0, DataType::TYPE_NUMERIC);
                        }
                    }
                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit($documentScore, DataType::TYPE_NUMERIC);
                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit($aRow['documentation_score'], DataType::TYPE_NUMERIC);
                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit(($aRow['shipment_score'] + $aRow['documentation_score']), DataType::TYPE_NUMERIC);
                    if ($aRow['final_result'] == 1) {
                        $finalResultCell = 'Pass';
                    } elseif ($aRow['final_result'] == 3) {
                        $finalResultCell = 'Not Tested';
                    } else {
                        $finalResultCell = 'Fail';
                    }
                    $totalScoreSheet->getCell(Coordinate::stringFromColumnIndex($totScoreCol++) . $totScoreRow)
                        ->setValueExplicit($finalResultCell);

                    $currentRow++;
                    $sheetThreeRow++;
                    $docScoreRow++;
                    $totScoreRow++;
                }
            }

            $this->common->setAllColumnWidthsInSheet($participantSheet, 20);
            $this->common->setAllColumnWidthsInSheet($resultReportedSheet, 20);
            $this->common->setAllColumnWidthsInSheet($panelScoreSheet, 20);
            $this->common->setAllColumnWidthsInSheet($totalScoreSheet, 20);

            Application_Model_DbTable_AuditLog::record('Downloaded TB Excel report - ' . ($shipmentCode ?? '?'), 'shipment', [
                'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $shipmentCode ?? ''],
            ]);

            $excel->setActiveSheetIndex(0);

            Pt_Commons_SpreadsheetUtility::removeEmptyDefaultSheet($excel);
            $writer = IOFactory::createWriter($excel, 'Xlsx');
            $filename = $shipmentCode . '-' . date('d-M-Y-H-i-s') . '.xlsx';
            $writer->save(TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $filename);
            return $filename;
        } catch (Exception $exc) {
            Pt_Commons_LoggerUtility::logError('Failed to generate participant shipment report (Excel): ' . $exc->getMessage(), [
                'file'  => $exc->getFile(),
                'line'  => $exc->getLine(),
                'trace' => $exc->getTraceAsString(),
            ]);
            return '';
        }
    }

    private function calculateConsensus($shipmentId)
    {
        if (isset($this->consensusCache[$shipmentId])) {
            return $this->consensusCache[$shipmentId];
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $mtbConsensusResults = [];
        $rifConsensusResults = [];
        $consolidatedConsensusResults = [];

        // Precompute total responses per (sample_id, assay_id) for eligible participants to avoid repeated JSON extraction.
        $totals = $db->fetchAll(
            $db->select()
                ->from(['res' => 'response_result_tb'], [
                    'sample_id',
                    'assay_id',
                    'total_responses' => new Zend_Db_Expr('COUNT(*)'),
                ])
                ->join(['spm' => 'shipment_participant_map'], 'spm.map_id = res.shipment_map_id', [])
                ->where('spm.shipment_id = ?', $shipmentId)
                ->where("spm.is_excluded = 'no'")
                ->where("spm.response_status = 'responded'")
                ->group(['res.sample_id', 'res.assay_id'])
        );

        $totalResponsesBySampleAssay = [];
        foreach ($totals as $row) {
            $totalResponsesBySampleAssay[$row['sample_id']][$row['assay_id']] = (int) $row['total_responses'];
        }

        // Query for MTB Detection Consensus
        $consensusResultsQueryMtb = $db->select()
            ->from(['spm' => 'shipment_participant_map'], [])
            ->join(['ref' => 'reference_result_tb'], 'ref.shipment_id = spm.shipment_id', ['sample_id'])
            ->joinLeft(['res' => 'response_result_tb'], 'res.shipment_map_id = spm.map_id AND res.sample_id = ref.sample_id', [
                'sample_id',
                'assay_id',
                'mtb_detection_consensus_raw' => new Zend_Db_Expr("CASE
                WHEN res.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN 'detected'
                ELSE res.mtb_detected
            END"),
                'mtb_detection_consensus' => new Zend_Db_Expr("CASE
                WHEN res.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN 'Detected'
                WHEN res.mtb_detected = 'not-detected' THEN 'Not Detected'
                ELSE CONCAT(UPPER(LEFT(res.mtb_detected, 1)), LOWER(SUBSTRING(res.mtb_detected, 2)))
            END"),
                'mtb_occurrences' => new Zend_Db_Expr('COUNT(*)'),
            ])
            ->where('spm.shipment_id = ?', $shipmentId)
            ->where("spm.is_excluded = 'no'")
            ->where("spm.response_status = 'responded'")
            ->group(['res.sample_id', 'res.assay_id', 'mtb_detection_consensus_raw'])
            ->order(['res.sample_id', 'res.assay_id', 'mtb_occurrences DESC']);

        $mtbResults = $db->fetchAll($consensusResultsQueryMtb);

        foreach ($mtbResults as $mtb) {
            $mtbTotalResponses = $totalResponsesBySampleAssay[$mtb['sample_id']][$mtb['assay_id']] ?? 0;
            if (!isset($mtbConsensusResults[$mtb['sample_id']][$mtb['assay_id']])) {
                $mtbConsensusResults[$mtb['sample_id']][$mtb['assay_id']] = [
                    'sample_id' => $mtb['sample_id'],
                    'assay_id' => $mtb['assay_id'],
                    'mtb_detection_consensus' => $mtb['mtb_detection_consensus'],
                    'mtb_detection_consensus_raw' => $mtb['mtb_detection_consensus_raw'],
                    'mtb_occurrences' => $mtb['mtb_occurrences'],
                    'mtb_total_responses' => $mtbTotalResponses,
                    'mtb_consensus_percentage' => ($mtbTotalResponses != 0) ? ($mtb['mtb_occurrences'] / $mtbTotalResponses) * 100 : 0,
                ];
            }
        }

        // Query for RIF Resistance Consensus
        $consensusResultsQueryRif = $db->select()
            ->from(['spm' => 'shipment_participant_map'], [])
            ->join(['ref' => 'reference_result_tb'], 'ref.shipment_id = spm.shipment_id', ['sample_id'])
            ->joinLeft(['res' => 'response_result_tb'], 'res.shipment_map_id = spm.map_id AND res.sample_id = ref.sample_id', [
                'sample_id',
                'assay_id',
                'rif_resistance_consensus_raw' => 'res.rif_resistance',
                'rif_resistance_consensus' => new Zend_Db_Expr("CASE
                WHEN res.rif_resistance = 'na' THEN 'N/A'
                WHEN res.rif_resistance = 'not-detected' THEN 'Not Detected'
                WHEN res.rif_resistance = 'detected' THEN 'Detected'
                ELSE CONCAT(UPPER(LEFT(res.rif_resistance, 1)), LOWER(SUBSTRING(res.rif_resistance, 2)))
            END"),
                'rif_occurrences' => new Zend_Db_Expr('COUNT(*)'),
            ])
            ->where('spm.shipment_id = ?', $shipmentId)
            ->where("spm.is_excluded = 'no'")
            ->where("spm.response_status = 'responded'")
            ->group(['res.sample_id', 'res.assay_id', 'res.rif_resistance'])
            ->order(['res.sample_id', 'res.assay_id', 'rif_occurrences DESC']);

        $rifResults = $db->fetchAll($consensusResultsQueryRif);

        // Processing RIF Resistance Consensus
        foreach ($rifResults as $rif) {
            $rifTotalResponses = $totalResponsesBySampleAssay[$rif['sample_id']][$rif['assay_id']] ?? 0;
            if (!isset($rifConsensusResults[$rif['sample_id']][$rif['assay_id']])) {
                $rifConsensusResults[$rif['sample_id']][$rif['assay_id']] = [
                    'sample_id' => $rif['sample_id'],
                    'assay_id' => $rif['assay_id'],
                    'rif_resistance_consensus' => $rif['rif_resistance_consensus'],
                    'rif_resistance_consensus_raw' => $rif['rif_resistance_consensus_raw'],
                    'rif_occurrences' => $rif['rif_occurrences'],
                    'rif_total_responses' => $rifTotalResponses,
                    'rif_consensus_percentage' => ($rifTotalResponses != 0) ? ($rif['rif_occurrences'] / $rifTotalResponses) * 100 : 0,
                ];
            }
        }

        // merge $mtbConsensusResults and $rifConsensusResults into $consolidatedConsensusResults

        foreach ($mtbConsensusResults as $sampleId => $assays) {
            foreach ($assays as $assayId => $mtbData) {
                $consolidatedConsensusResults[$sampleId][$assayId] = $mtbData;
            }
        }

        foreach ($rifConsensusResults as $sampleId => $assays) {
            foreach ($assays as $assayId => $rifData) {
                // If MTB data exists for the sample_id and assay_id, merge RIF data into it
                if (isset($consolidatedConsensusResults[$sampleId][$assayId])) {
                    $consolidatedConsensusResults[$sampleId][$assayId] = array_merge($consolidatedConsensusResults[$sampleId][$assayId], $rifData);
                } else {
                    // If no MTB data exists, just add the RIF data
                    $consolidatedConsensusResults[$sampleId][$assayId] = $rifData;
                }
            }
        }

        $this->consensusCache[$shipmentId] = $consolidatedConsensusResults;
        return $this->consensusCache[$shipmentId];
    }

    public function getConsensusResults($shipmentId)
    {
        $calculatedConsensus = $this->calculateConsensus($shipmentId);

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        foreach ($calculatedConsensus as $sampleId => $sampleConsensus) {

            $select = $db->select()
                ->from('reference_result_tb', ['mtb_detected', 'rif_resistance'])
                ->where('sample_id = ?', $sampleId)
                ->where('shipment_id = ?', $shipmentId);
            $referenceResults = $db->fetchRow($select);

            // 1 => MTB/RIF
            // 2 => MTB/RIF Ultra

            if (!$referenceResults) {
                continue;
            }

            // 1 => MTB/RIF
            // 2 => MTB/RIF Ultra

            $mtbMatch = (isset($sampleConsensus[1]) && isset($sampleConsensus[1]['mtb_detection_consensus_raw']) && $referenceResults['mtb_detected'] == $sampleConsensus[1]['mtb_detection_consensus_raw']) ? 'yes' : 'no';
            $mtbUltraMatch = (isset($sampleConsensus[2]) && isset($sampleConsensus[2]['mtb_detection_consensus_raw']) && $referenceResults['mtb_detected'] == $sampleConsensus[2]['mtb_detection_consensus_raw']) ? 'yes' : 'no';
            $rifMatch = (isset($sampleConsensus[1]) && isset($sampleConsensus[1]['rif_resistance_consensus_raw']) && $referenceResults['rif_resistance'] == $sampleConsensus[1]['rif_resistance_consensus_raw']) ? 'yes' : 'no';
            $rifUltraMatch = (isset($sampleConsensus[2]) && isset($sampleConsensus[2]['rif_resistance_consensus_raw']) && $referenceResults['rif_resistance'] == $sampleConsensus[2]['rif_resistance_consensus_raw']) ? 'yes' : 'no';

            if (isset($sampleConsensus[1])) {
                $calculatedConsensus[$sampleId][1]['mtb_match'] = $mtbMatch;
                $calculatedConsensus[$sampleId][1]['rif_match'] = $rifMatch;
            }
            if (isset($sampleConsensus[2])) {
                $calculatedConsensus[$sampleId][2]['mtb_match'] = $mtbUltraMatch;
                $calculatedConsensus[$sampleId][2]['rif_match'] = $rifUltraMatch;
            }

            $db->update(
                'reference_result_tb',
                [
                    'mtb_detection_consensus' => $mtbMatch,
                    'mtb_ultra_detection_consensus' => $mtbUltraMatch,
                    'rif_resistance_consensus' => $rifMatch,
                    'rif_ultra_resistance_consensus' => $rifUltraMatch,
                ],
                [
                    'sample_id = ?' => $sampleId,
                ]
            );
        }

        return $calculatedConsensus;
    }

    /**
     * Fetch response data for multiple participant maps in one query to avoid repeated joins.
     *
     * @param array<int> $mapIds
     * @return array<int, array> keyed by map_id
     */
    public function getDataForIndividualPDFBatch(array $mapIds): array
    {
        $mapIds = array_values(array_filter(array_map('intval', $mapIds)));
        if (empty($mapIds)) {
            return [];
        }

        $rows = $this->db->select()->from(
            ['ref' => 'reference_result_tb'],
            [
                'sample_id',
                'sample_label',
                'reference_mtb_detected' => new Zend_Db_Expr("CASE WHEN ref.mtb_detected = 'na' THEN 'N/A' else ref.mtb_detected END"),
                'reference_rif_resistance' => new Zend_Db_Expr("CASE WHEN ref.rif_resistance = 'na' THEN 'N/A' else ref.rif_resistance END"),
                'ref.control',
                'ref.mandatory',
                'ref.sample_score',
            ]
        )
            ->joinLeft(
                ['spm' => 'shipment_participant_map'],
                'spm.shipment_id=ref.shipment_id',
                [
                    'spm.shipment_id',
                    'spm.participant_id',
                    'spm.map_id',
                    'spm.shipment_test_report_date',
                    'spm.shipment_receipt_date',
                    'spm.supervisor_approval',
                    'spm.participant_supervisor',
                    'spm.attributes',
                    'spm.shipment_test_date',
                    'spm.failure_reason',
                    'spm.shipment_score',
                    'spm.documentation_score',
                    'spm.is_excluded',
                    'spm.final_result',
                    'spm.user_comment',
                    'spm.custom_field_1',
                    'spm.custom_field_2',
                ]
            )
            ->joinLeft(
                ['res' => 'response_result_tb'],
                'res.shipment_map_id=spm.map_id and res.sample_id=ref.sample_id',
                [
                    'mtb_detected' => new Zend_Db_Expr("CASE WHEN res.mtb_detected = 'na' THEN 'N/A' ELSE res.mtb_detected END"),
                    'rif_resistance' => new Zend_Db_Expr("CASE WHEN res.rif_resistance = 'na' THEN 'N/A' ELSE res.rif_resistance END"),
                    'res.probe_d',
                    'res.probe_c',
                    'res.probe_e',
                    'res.probe_b',
                    'res.spc_xpert',
                    'res.spc_xpert_ultra',
                    'res.probe_a',
                    'res.is1081_is6110',
                    'res.rpo_b1',
                    'res.rpo_b2',
                    'res.rpo_b3',
                    'res.rpo_b4',
                    'res.instrument_serial_no',
                    'res.gene_xpert_module_no',
                    'res.test_date',
                    'res.tester_name',
                    'res.error_code',
                    'responseDate' => 'res.created_on',
                    'res.response_attributes',
                    'res.calculated_score',
                ]
            )
            ->joinLeft(['p' => 'participant'], 'p.participant_id=spm.participant_id', ['labName' => new Zend_Db_Expr('p.lab_name'), 'institute_name', 'department_name', 'phone', 'mobile', 'email', 'region', 'state', 'city', 'district', 'unique_identifier', 'first_name', 'last_name'])
            ->joinLeft(['rtb' => 'r_tb_assay'], 'spm.attributes->>"$.assay_name" = rtb.id', ['assayShortName' => 'rtb.short_name', 'assayName' => 'rtb.name', 'drug_resistance_test' => 'rtb.drug_resistance_test'])
            ->joinLeft(['resR' => 'r_results'], 'resR.result_id = spm.final_result', ['result_name'])
            ->where('spm.map_id IN (?)', $mapIds)
            ->where('ref.control = 0')
            ->where(new Zend_Db_Expr("IFNULL(spm.is_excluded, 'no') = 'no'"))
            ->order(['spm.map_id', 'ref.sample_id']);

        $resultRows = $this->db->fetchAll($rows);

        // Group rows by map_id
        $grouped = [];
        foreach ($resultRows as $row) {
            $mapId = (int) $row['map_id'];
            if (!isset($grouped[$mapId])) {
                $grouped[$mapId] = [];
            }
            $grouped[$mapId][] = $row;
        }

        // Post-process each group: sort and use already-joined assay data
        foreach ($grouped as $mapId => $rows) {
            $rows = Pt_Commons_MiscUtility::sortBySampleLabelNatural($rows);
            $processed = [];
            foreach ($rows as $key => $row) {
                // assayName and assayShortName are already joined from r_tb_assay
                // Map to expected field names used by PDF template
                if (!empty($row['assayName'])) {
                    $row['assay_name'] = $row['assayName'];
                }
                $processed[$key] = $row;
            }
            $grouped[$mapId] = $processed;
        }

        return $grouped;
    }

    public function getDataForSummaryPDF($shipmentId)
    {
        $summaryPDFData = [];
        $sql = $this->db->select()
            ->from(
                ['ref' => 'reference_result_tb'],
                [
                    'sample_label',
                    'tb_isolate',
                    'mtb_detected' => new Zend_Db_Expr("CASE WHEN ref.mtb_detected = 'na' THEN 'N/A' else ref.mtb_detected END"),
                    'rif_resistance' => new Zend_Db_Expr("CASE WHEN ref.rif_resistance = 'na' THEN 'N/A' else ref.rif_resistance END"),
                ]
            )
            ->where('ref.shipment_id = ?', $shipmentId)
            ->group('ref.sample_label');
        $sqlRes = $this->db->fetchAll($sql);

        $summaryPDFData['referenceResult'] = $sqlRes;

        $sQuery = "SELECT COUNT(*) AS 'enrolled',
				SUM(CASE WHEN ((`spm`.response_status is not null AND `spm`.response_status like 'responded') AND (IFNULL(spm.is_pt_test_not_performed, 'no') != 'yes')) THEN 1 ELSE 0 END)
					AS 'participated',
				SUM(CASE WHEN (`spm`.shipment_score is not null AND `spm`.shipment_score = 100) THEN 1 ELSE 0 END)
					AS 'sitesScoring100',
				SUM(CASE WHEN (`spm`.response_status is not null AND
                                `spm`.response_status like 'responded' AND
                                (IFNULL(spm.is_pt_test_not_performed, 'no') != 'yes') AND
                                `spm`.attributes is not null AND
                                `spm`.attributes->>'$.assay_name' = 1) THEN 1 ELSE 0 END)
					AS 'mtb_rif',
				SUM(CASE WHEN (`spm`.response_status is not null AND
                                `spm`.response_status like 'responded' AND
                                (IFNULL(spm.is_pt_test_not_performed, 'no') != 'yes') AND
                                `spm`.attributes is not null AND
                                `spm`.attributes->>'$.assay_name' = 2) THEN 1 ELSE 0 END)
					AS 'mtb_rif_ultra',
                `s`.shipment_comment, `spm`.shipment_test_date
				FROM shipment_participant_map as `spm`
                INNER JOIN `shipment` as `s` ON `spm`.shipment_id = `s`.shipment_id
                WHERE `spm`.shipment_id = $shipmentId";
        $sQueryRes = $this->db->fetchRow($sQuery);
        $summaryPDFData['summaryResult'] = $sQueryRes;

        $tQuery = "SELECT `ref`.sample_label, `s`.shipment_id,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id) THEN 1 ELSE 0 END) AS `numberOfSites`,
        `rta`.id as `tb_assay_id`,
        `rta`.name as `tb_assay`,
        `rta`.name as `assayName`,
        `rta`.short_name as `assayShortName`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace')) THEN 1 ELSE 0 END)
                AS `mtbDetected`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected like 'not-detected') THEN 1 ELSE 0 END)
                AS `mtbNotDetected`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected IN ('invalid', 'error', 'no-result')) THEN 1 ELSE 0 END)
                AS `mtbInvalid`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected like 'negative') THEN 1 ELSE 0 END)
                AS `mtbNegative`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected like 'scanty') THEN 1 ELSE 0 END)
                AS `mtbScanty`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected like '1+') THEN 1 ELSE 0 END)
                AS `mtbPlus1`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected like '2+') THEN 1 ELSE 0 END)
                AS `mtbPlus2`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.mtb_detected is not null AND `res`.mtb_detected like '3+') THEN 1 ELSE 0 END)
                AS `mtbPlus3`,



        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.rif_resistance is not null AND `res`.rif_resistance like 'detected') THEN 1 ELSE 0 END)
                AS `rifDetected`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.rif_resistance is not null AND (`res`.rif_resistance like 'not-detected' OR (`res`.mtb_detected like 'not-detected' AND `res`.rif_resistance like 'na'))) THEN 1 ELSE 0 END)
                AS `rifNotDetected`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND `res`.rif_resistance is not null AND `res`.rif_resistance like 'indeterminate') THEN 1 ELSE 0 END)
                AS `rifIndeterminate`,
        SUM(CASE WHEN (`spm`.attributes->>'$.assay_name' = `rta`.id AND
                        `res`.rif_resistance is not null AND
                        (`res`.mtb_detected IN ('invalid', 'error', 'no-result')  OR
                                (`res`.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') AND
                                `res`.rif_resistance like 'na'))) THEN 1 ELSE 0 END)
                AS `rifUninterpretable`
        FROM `response_result_tb` as `res`

        INNER JOIN `shipment_participant_map` as `spm` ON (`spm`.map_id = `res`.shipment_map_id)
        INNER JOIN `shipment` as `s` ON `spm`.shipment_id = `s`.shipment_id
        INNER JOIN `reference_result_tb` as `ref` ON (`ref`.sample_id = `res`.sample_id and `ref`.shipment_id = `spm`.shipment_id)
        INNER JOIN `r_tb_assay` as `rta` ON `rta`.id = `spm`.attributes->>'$.assay_name'
        WHERE `s`.shipment_id = $shipmentId
        AND (`spm`.response_status is not null AND `spm`.response_status like 'responded' AND `spm`.attributes is not null)
        AND (IFNULL(`spm`.is_pt_test_not_performed, 'no') != 'yes')
        GROUP BY `ref`.sample_label, tb_assay_id
        ORDER BY tb_assay_id, `ref`.sample_label";

        $summaryPDFData['aggregateCounts'] = $this->db->fetchAll($tQuery);

        $mtbRifSummaryQuery = $this->db->select()
            ->from(['spm' => 'shipment_participant_map'], [])
            ->join(
                ['ref' => 'reference_result_tb'],
                'ref.shipment_id = spm.shipment_id',
                [
                    'sample_label' => 'ref.sample_label',
                    'ref_expected_ct' => new Zend_Db_Expr("CASE WHEN ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN ref.probe_a ELSE 0 END"),
                    'ref_stability_ct' => new Zend_Db_Expr("CASE WHEN ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN ref.mtbrif_probe_a_mean_stability_ct ELSE 0 END"),
                ]
            )
            ->joinLeft(
                ['res' => 'response_result_tb'],
                'res.shipment_map_id = spm.map_id AND res.sample_id = ref.sample_id',
                [
                    'average_ct' => new Zend_Db_Expr('AVG(CASE WHEN res.calculated_score IN (10, 20) THEN NULLIF(res.probe_a, 0) ELSE NULL END)'),
                ]
            )->joinLeft(['rta' => 'r_tb_assay'], 'rta.id=`spm`.attributes->>"$.assay_name"', ['assayName' => 'name', 'assayShortName' => 'short_name'])
            ->where('spm.shipment_id = ?', $shipmentId)
            ->where("spm.response_status = 'responded'")
            ->where("IFNULL(spm.is_pt_test_not_performed, 'no') != 'yes'")
            ->where('rta.id = 1')
            ->group('ref.sample_id')
            ->order('ref.sample_id');
        $summaryPDFData['mtbRifReportSummary'] = $this->db->fetchAll($mtbRifSummaryQuery);

        $mtbRifUltraSummaryQuery = $this->db->select()->from(['spm' => 'shipment_participant_map'], [])
            ->join(
                ['ref' => 'reference_result_tb'],
                'ref.shipment_id = spm.shipment_id',
                [
                    'sample_label' => 'ref.sample_label',
                    // The validation value is the lowest rpoB probe mean. The PT provider
                    // often supplies only that one value, so empty or zero probes are
                    // skipped: MySQL's LEAST() returns NULL as soon as one argument is NULL.
                    'ref_expected_ct' => new Zend_Db_Expr("CASE WHEN ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN NULLIF(LEAST(COALESCE(NULLIF(ref.rpo_b1, 0), 1e9), COALESCE(NULLIF(ref.rpo_b2, 0), 1e9), COALESCE(NULLIF(ref.rpo_b3, 0), 1e9), COALESCE(NULLIF(ref.rpo_b4, 0), 1e9)), 1e9) ELSE 0 END"),
                    'ref_stability_ct' => new Zend_Db_Expr("CASE WHEN ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN ref.mtbultra_lowest_rpo_b_probe_mean_stability_ct ELSE 0 END"),
                ]
            )
            ->joinLeft(
                ['res' => 'response_result_tb'],
                'res.shipment_map_id = spm.map_id AND res.sample_id = ref.sample_id',
                [
                    'average_ct' => new Zend_Db_Expr('
                AVG(
                    CASE
                        WHEN res.calculated_score IN (10, 20) AND
                            LEAST(
                                NULLIF(res.rpo_b1, 0),
                                NULLIF(res.rpo_b2, 0),
                                NULLIF(res.rpo_b3, 0),
                                NULLIF(res.rpo_b4, 0)
                            ) > 0
                        THEN LEAST(
                                NULLIF(res.rpo_b1, 0),
                                NULLIF(res.rpo_b2, 0),
                                NULLIF(res.rpo_b3, 0),
                                NULLIF(res.rpo_b4, 0)
                            )
                        ELSE NULL
                    END
                )
            '),
                ]
            )->joinLeft(['rta' => 'r_tb_assay'], 'rta.id=`spm`.attributes->>"$.assay_name"', ['assayName' => 'name', 'assayShortName' => 'short_name'])
            ->where('spm.shipment_id = ?', $shipmentId)
            ->where("spm.response_status = 'responded'")
            ->where("IFNULL(spm.is_pt_test_not_performed, 'no') != 'yes'")
            ->where('rta.id = 2')
            ->group('ref.sample_id')
            ->order('ref.sample_id');
        $summaryPDFData['mtbRifUltraReportSummary'] = $this->db->fetchAll($mtbRifUltraSummaryQuery);

        return $summaryPDFData;
    }

    public function addTbSampleNameInArray($shipmentId, $headings, $heading = false)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()->from('reference_result_tb', ['sample_label'])
            ->where('shipment_id = ?', $shipmentId)
            ->order('sample_id');
        $result = $db->fetchAll($query);
        foreach ($result as $res) {
            if ($heading) {
                $loop = [
                    '(' . $res['sample_label'] . ') - MTBC',
                    '(' . $res['sample_label'] . ') - Rif Resistance',
                    '(' . $res['sample_label'] . ') - Score',
                    '(' . $res['sample_label'] . ') - SPC',
                    '(' . $res['sample_label'] . ') - Probe D',
                    '(' . $res['sample_label'] . ') - Probe C',
                    '(' . $res['sample_label'] . ') - Probe E',
                    '(' . $res['sample_label'] . ') - Probe B',
                    '(' . $res['sample_label'] . ') - Probe A',
                    '(' . $res['sample_label'] . ') - IS1081-IS6110',
                    '(' . $res['sample_label'] . ') - rpoB1',
                    '(' . $res['sample_label'] . ') - rpoB2',
                    '(' . $res['sample_label'] . ') - rpoB3',
                    '(' . $res['sample_label'] . ') - rpoB4',
                    '(' . $res['sample_label'] . ') - Instrument Serial No',
                    '(' . $res['sample_label'] . ') - Xpert Module No',
                    '(' . $res['sample_label'] . ') - Test Date',
                    '(' . $res['sample_label'] . ') - Tester Name',
                    '(' . $res['sample_label'] . ') - Error Code',
                ];
                $headings = array_merge($headings, $loop);
            } else {

                array_push($headings, $res['sample_label']);
            }
        }
        return $headings;
    }

    public function addHeadersFooters(string $html): string
    {
        $issuingAuthority = $GLOBALS['issuingAuthority'] ?? '';
        $formVersion = $GLOBALS['formVersion'] ?? '';
        $effectiveDate = $GLOBALS['effectiveDate'] ?? '';
        $organizationName = $GLOBALS['organizationName'] ?? '';
        $formTitle = $GLOBALS['formTitle'] ?? '';

        // Give the default (unnamed) @page just its margins. PhpSpreadsheet tiles
        // the sheet into `<div style='page: page0'>` blocks; when page0 is a *named*
        // page that differs from mpdf's default first page, mpdf switches pages at
        // the first content block and leaves the default page blank — that was the
        // spurious blank leading page. So we drop the named page entirely.
        //
        // The header/footer are activated below with mpdf's <sethtmlpageheader>/
        // <sethtmlpagefooter> tags rather than CSS `odd-header-name`/`odd-footer-name`
        // on @page. That CSS association only bound reliably to a *named* page; on the
        // unnamed default page mpdf ignored it and rendered both blocks inline at the
        // top of the page (title left-aligned, footer stacked under it) instead of in
        // the margins. The activation tags bind them to the margins regardless.
        $pagerepl = <<<EOF
    @page {
        margin-top: 25mm;
        margin-bottom: 20mm;
        margin-left: 15mm;
        margin-right: 15mm;
    }
    EOF;

        $html = preg_replace('/@page page0 {[^}]*}/', $pagerepl, $html);

        // Drop the per-tile named-page references so mpdf never switches pages
        // (which is what emitted the blank pages). Genuine breaks between tiles are
        // still driven by the .scrpgbrk class PhpSpreadsheet adds.
        $html = str_replace('page: page0', '', $html);

        // The header/footer definitions MUST reach mpdf inside a single WriteHTML
        // call. PhpSpreadsheet's Mpdf writer feeds everything up to the split point
        // in one WriteHTML call and then streams the remaining body line-by-line;
        // a multi-line <htmlpageheader>…</htmlpageheader> split across those per-line
        // calls is never recognised as a page tag and gets rendered inline at the
        // top of the page (the bug this fixes). The writer splits at the
        // "simulated body start" marker when present (falling back to <body>), so we
        // append that marker AFTER our tags — the whole block then lands in the
        // first chunk and mpdf binds the header/footer to the page margins.
        $bodystring = '<body>';
        $bodyrepl = <<<EOF
    <body>
        <htmlpageheader name="myHeader1">
            <div style="text-align: center; font-weight: bold; font-size: 12pt; border-bottom: 2px solid black; padding-bottom: 5px;">
                $organizationName<br/>$formTitle
            </div>
        </htmlpageheader>

        <htmlpagefooter name="myFooter2">
            <table width="100%" style="font-size: 10pt; padding-top: 5px;">
                <tr>
                    <td width="33%" style="vertical-align: bottom; text-align: left;">$formVersion</td>
                    <td width="34%" style="text-align: center; vertical-align: bottom;">
                        Issuing Authority: $issuingAuthority<br/>
                        Page {PAGENO} of {nbpg}
                    </td>
                    <td width="33%" style="text-align: right; vertical-align: bottom;">
                        Effective Date: $effectiveDate
                    </td>
                </tr>
            </table>
        </htmlpagefooter>

        <sethtmlpageheader name="myHeader1" value="on" show-this-page="1" />
        <sethtmlpagefooter name="myFooter2" value="on" />
        <!-- simulated body start -->
    EOF;

        return str_replace($bodystring, $bodyrepl, $html);
    }

    public function getFormConfiguration($shipmentId)
    {
        $config = [];

        $shipmentQuery = $this->db->select()
            ->from('shipment', ['shipment_attributes', 'issuing_authority'])
            ->where('shipment_id = ?', $shipmentId);
        $shipmentData = $this->db->fetchRow($shipmentQuery);

        if (!empty($shipmentData['shipment_attributes'])) {
            $shipmentAttrs = Pt_Commons_JsonUtility::safeDecode($shipmentData['shipment_attributes']);
            $config = array_merge($config, $shipmentAttrs);
        }

        $config['issuing_authority'] = $shipmentData['issuing_authority'] ?? '';

        $globalConfigDb = new Application_Model_DbTable_GlobalConfig();
        $config['organization_name'] = $config['organization_name'] ?? $globalConfigDb->getValue('institute_name');
        $config['form_title'] = $config['form_title'] ?? $globalConfigDb->getValue('tb_form_title');
        $config['effectiveDate'] = $config['effectiveDate'] ?? $globalConfigDb->getValue('tb_form_effective_date');
        $config['form_version'] = $config['form_version'] ?? $globalConfigDb->getValue('tb_form_version');

        return $config;
    }

    /** The folder under TEMP_UPLOAD_PATH that generateFormPDF() writes a shipment's forms to */
    public static function formFolder(string $shipmentCode): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9-_]/', '', $shipmentCode);
    }

    public function generateFormPDF($shipmentId, $participantId = null, $showCredentials = false, $bulkGeneration = false, $resetPasswordInDb = true)
    {

        ini_set('memory_limit', -1);
        // ini_set('display_errors', 0);
        // ini_set('display_startup_errors', 0);
        //$applicationConfig = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
        $config = Pt_Commons_SchemeConfig::get('tb');
        $dataManagerService = new Application_Service_DataManagers();
        $query = $this->db->select()
            ->from(['s' => 'shipment'])
            ->join(['ref' => 'reference_result_tb'], 's.shipment_id=ref.shipment_id')
            ->where('s.shipment_id = ?', $shipmentId);
        if (!empty($participantId)) {
            $query = $query
                ->join(['spm' => 'shipment_participant_map'], 's.shipment_id=spm.shipment_id')
                ->join(['p' => 'participant'], 'p.participant_id=spm.participant_id')
                ->joinLeft(['c' => 'countries'], 'c.id=p.country', ['id', 'iso_name'])
                ->joinLeft(['pmm' => 'participant_manager_map'], 'p.participant_id=pmm.participant_id', [''])
                ->joinLeft(['d' => 'data_manager'], 'pmm.dm_id=d.dm_id', ['primary_email', 'password'])
                ->where('p.participant_id = ?', $participantId)
                ->group('ref.sample_id');
        }
        $result = $this->db->fetchAll($query);

        $fileName = 'TB-FORM-' . $result[0]['shipment_code'];
        $configDb = new Application_Model_DbTable_GlobalConfig();
        $prefix = $configDb->getValue('participant_login_prefix');

        // now we will use this result to create an Excel file and then generate the PDF
        $reader = IOFactory::load(WEB_ROOT . '/files/tb/tb-excel-form.xlsx');
        $sheet = $reader->getSheet(0);
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToPage(true)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setScale(100);

        $sheet->getPageMargins()
            ->setTop(0.5)
            ->setRight(0.3)
            ->setLeft(0.3)
            ->setBottom(0.5);

        $sheet->setCellValue('A2', $result[0]['shipment_code']);
        $sheet->setCellValue('R2', Pt_Commons_DateUtility::humanReadableDateFormat($result[0]['response_deadline']));

        if (isset($result[0]['iso_name']) && !empty($result[0]['iso_name'])) {
            $sheet->setCellValue('H2', $result[0]['iso_name']);
        }

        if (!empty($participantId)) {
            $sheet->setCellValue('C6', ' ' . $result[0]['first_name'] . ' ' . $result[0]['last_name']);
            $sheet->setCellValue('C8', ' ' . $result[0]['unique_identifier']);
            $fileName .= '-' . $result[0]['unique_identifier'];
            if ($showCredentials === true) {
                $sheet->setCellValue('C10', $prefix . $result[0]['unique_identifier']);
                $tempPassword = Pt_Commons_MiscUtility::generateTempPassword($prefix . $result[0]['unique_identifier']);
                $sheet->setCellValue('C12', $tempPassword);
                // In files-only mode we skip writing the (deterministic) password
                // back to the DB. The credential printed on the form is the same
                // HMAC value already stored, so it stays valid; skipping the write
                // also avoids a redundant password-reset audit log row per run.
                // Exception: an account still on its temp password whose hash no
                // longer matches (the generator changed since the last full run)
                // gets the new value written, so the reprint isn't a dead login.
                // Accounts that already chose their own password are never touched.
                $needsWrite = $resetPasswordInDb === true;
                if (!$needsWrite) {
                    $stored = $this->db->fetchRow(
                        $this->db->select()
                            ->from('data_manager', ['password', 'force_password_reset'])
                            ->where('primary_email = ?', $prefix . $result[0]['unique_identifier'])
                    );
                    $needsWrite = !empty($stored)
                        && (int) $stored['force_password_reset'] === 1
                        && !password_verify($tempPassword, (string) $stored['password']);
                }
                if ($needsWrite) {
                    $dataManagerService->resetPasswordFromAdmin([
                        'primaryMail' => $prefix . $result[0]['unique_identifier'],
                        'password' => $tempPassword,
                    ], true);
                }
            }
        }

        // $eptDomain = rtrim($applicationConfig->domain, "/");
        // $richText = new RichText();
        // $richText->createText("This form is for your site's proficiency test records only. All results must be submitted in ePT at ");
        // $bold = $richText->createTextRun($eptDomain);
        // $bold->getFont()->setBold(true);
        // $richText->createText(" using your username and password above.");
        // $sheet->setCellValue('A22', $richText);

        $adminEmail = Application_Service_Common::getConfig('admin_email');
        $richText1 = new RichText();
        $richText1->createText("If you are experiencing challenges testing the panel or submitting results please contact your country's PT Coordinator. Please direct ePT systems questions and support requests related to participant log-in and credentialing to our web management team at ");
        $bold1 = $richText1->createTextRun($adminEmail);
        $bold1->getFont()->setBold(true);
        $richText1->createText(' for review.');
        $sheet->setCellValue('A33', $richText1);
        // $sheet->getStyle('C14:P14')->getAlignment()->setTextRotation(90);

        $sampleLabelRow = 16;
        foreach ($result as $sampleRow) {
            $sheet->setCellValue("A$sampleLabelRow", $sampleRow['sample_label']);
            $sampleLabelRow++;
        }

        $GLOBALS['issuingAuthority'] = $result[0]['issuing_authority'] ?? '';

        // Footer form version + effective date are edited under Scheme Config → TB →
        // "Report Metadata" (Report Version / Report Effective Date, whose helper text
        // reads "Shows in the report PDF footer"). Those save to scheme_config as
        // tb.reportVersion / tb.effectiveDate — so that is the authoritative source.
        // Previously the footer read shipment_attributes.form_version/effective_date
        // instead, so admin edits never reached it. Keep shipment_attributes only as a
        // fallback for legacy shipments that carried their own values.
        $schemeMeta = $config;
        if ($schemeMeta instanceof Zend_Config) {
            $schemeMeta = $schemeMeta->toArray();
        }
        if (!is_array($schemeMeta)) {
            $schemeMeta = [];
        }
        $GLOBALS['formVersion'] = (string) ($schemeMeta['reportVersion'] ?? '');
        $GLOBALS['effectiveDate'] = (string) ($schemeMeta['effectiveDate'] ?? '');

        // Organization name is the top line of the running header (e.g.
        // "GHC/DGHT-International Laboratory Branch, Atlanta, GA"). It comes from the
        // global "Institute Name" setting (global_config.institute_name) — the same
        // source getFormConfiguration uses. The previous $config->instituteName read
        // was dead: SchemeConfig::get('tb') returns the tb subtree as an array, so
        // the object-property access always resolved to null and dropped this line.
        $GLOBALS['organizationName'] = (string) (new Application_Model_DbTable_GlobalConfig())->getValue('institute_name');
        $GLOBALS['formTitle'] = '';

        if (isset($result[0]['shipment_attributes']) && !empty($result[0]['shipment_attributes'])) {
            $shipmentAttribute = Pt_Commons_JsonUtility::safeDecode($result[0]['shipment_attributes']);
            // Legacy fallback only — Report Metadata (scheme_config) wins when set.
            if ($GLOBALS['formVersion'] === '') {
                $GLOBALS['formVersion'] = $shipmentAttribute['form_version'] ?? '';
            }
            if ($GLOBALS['effectiveDate'] === '') {
                // Older/other forms stored this as snake_case effective_date or
                // camelCase effectiveDate — accept either.
                $GLOBALS['effectiveDate'] = $shipmentAttribute['effective_date'] ?? $shipmentAttribute['effectiveDate'] ?? '';
            }
            $GLOBALS['formTitle'] = $shipmentAttribute['form_title'] ?? '';
        }

        $fileName .= '.pdf';

        // Page 1 should end WITH the "records only" box (row 22, right after the
        // Comments row); the ATTESTATION block (row 23) starts page 2. A row break
        // set on A22 splits BELOW row 22, so row 22 stays on page 1 and row 23 opens
        // page 2. (setBreak keys the split to the row it sits under, not the one it
        // precedes.)
        $sheet->setBreak('A22', Worksheet::BREAK_ROW);

        // Trim trailing empty template rows — their default heights add dead
        // space that can push the attestation block onto a third page.
        $maxRow = 33;
        if ($sheet->getHighestRow() > $maxRow) {
            $sheet->removeRow($maxRow + 1, $sheet->getHighestRow() - $maxRow);
        }

        // PhpSpreadsheet's Mpdf writer starts the page with AddPageByArray() using
        // THESE sheet margins (not the @page CSS), and the running header/footer sit
        // inside them at mpdf's margin_header/margin_footer offset (9mm by default).
        // With a 2-line header + 2-line footer that forced ~20mm top/bottom margins,
        // which stole enough body height to bump the records box onto page 2. The
        // writer subclass below pins margin_header/margin_footer to 2mm so the
        // header/footer hug the paper edge; the top/bottom margins then only need to
        // clear the block height, leaving the grid + records box room on page 1.
        // Units are inches.
        $sheet->getPageMargins()->setTop(0.6)->setBottom(0.55)->setLeft(0.35)->setRight(0.35);

        $writer = new class ($reader) extends Mpdf {
            protected function createExternalWriterInstance(array $config): \Mpdf\Mpdf
            {
                $config['margin_header'] = 2;
                $config['margin_footer'] = 2;
                return new \Mpdf\Mpdf($config);
            }
        };
        $writer->setEditHtmlCallback([$this, 'addHeadersFooters']);
        // Give mpdf a per-process scratch directory. Its default temp path is a
        // single shared dir (sys-temp/phpsppdf/mpdf); when many workers generate
        // forms in parallel they race on it and mpdf intermittently throws
        // "temp files directory is not writable", which aborts the form (leaving a
        // 0-byte PDF) and, in bulk runs, kills the whole worker. Isolating by PID
        // removes the contention.
        $mpdfTempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ept-mpdf-' . getmypid();
        if (!is_dir($mpdfTempDir)) {
            mkdir($mpdfTempDir, 0777, true);
        }
        $writer->setTempDir($mpdfTempDir);
        $schemeCode = self::formFolder((string) $result[0]['shipment_code']);
        $tempUploadFolder = realpath(TEMP_UPLOAD_PATH);
        if (!file_exists($tempUploadFolder . DIRECTORY_SEPARATOR . $schemeCode)) {
            mkdir($tempUploadFolder . DIRECTORY_SEPARATOR . $schemeCode);
        }
        $stagedFile = $tempUploadFolder . DIRECTORY_SEPARATOR . $schemeCode . DIRECTORY_SEPARATOR . $fileName;
        $writer->save($stagedFile);

        // The staging folder above is transient — housekeeping prunes
        // public/temporary at 7 days, which used to leave the participant's
        // "Download Form" button pointing at a file that no longer existed.
        // Keep a durable copy in the participant's own downloads folder.
        if (!empty($participantId) && !empty($result[0]['unique_identifier'])) {
            $durableFile = Application_Service_Shipments::tbFormParticipantPath(
                $result[0]['shipment_code'],
                $result[0]['unique_identifier']
            );
            if (!is_dir(dirname($durableFile))) {
                @mkdir(dirname($durableFile), 0777, true);
            }
            @copy($stagedFile, $durableFile);
        }

        return $fileName;
    }

    public function fetchXtptIndicatorsReport($params)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        try {
            /* To get shipment details */
            $shipmentQuery = $db->select()
                ->from('shipment', ['shipment_code'])
                ->where('shipment_id=?', $params['shipmentId']);
            $shipmentResult = $db->fetchRow($shipmentQuery);
            $excel = new Spreadsheet();

            /* Panel Statistics */
            // Admin pages see every lab; a data manager sees only their own labs.
            $scopedDmId = Application_Service_Common::getScopedDmId();
            $panelStatisticsQuery = 'SELECT COUNT(spm.map_id) AS participating_sites,
                SUM(CASE WHEN ' . Application_Service_Evaluation::sqlResponseSubmitted('spm') . " THEN 1 ELSE 0 END) AS response_received,
                SUM(CASE WHEN spm.is_excluded = 'yes' THEN 1 ELSE 0 END) AS excluded,
                SUM(CASE WHEN IFNULL(spm.is_pt_test_not_performed, 'no') = 'no' THEN 1 ELSE 0 END) AS able_to_submit,
                SUM(CASE WHEN spm.shipment_score >= 80 THEN 1 ELSE 0 END) AS scored_higher_than_80,
                SUM(CASE WHEN spm.shipment_score = 100 THEN 1 ELSE 0 END) AS scored_100
                FROM shipment_participant_map AS spm";
            $panelStatisticsQuery .= ' JOIN participant AS p ON p.participant_id = spm.participant_id';
            if ($scopedDmId !== null) {
                $panelStatisticsQuery .= ' JOIN participant_manager_map AS pmm ON pmm.participant_id = p.participant_id';
            }
            $panelStatisticsQuery .= ' WHERE spm.shipment_id = ' . (int) $params['shipmentId'];
            if ($scopedDmId !== null) {
                $panelStatisticsQuery .= " AND pmm.dm_id IN({$scopedDmId}) ";
            }
            $panelStatisticsQuery .= ';';
            $panelStatistics = $db->fetchRow($panelStatisticsQuery);
            $sheetIndex = 0;
            $panelStatisticsSheet = new Worksheet($excel, 'Panel Statistics');
            $excel->addSheet($panelStatisticsSheet, $sheetIndex);
            $panelStatisticsSheet->setTitle('Panel Statistics', true);
            $sheetIndex++;
            $panelStatisticsSheet->mergeCells('A1:D1');
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex(1) . '1')->setValueExplicit(html_entity_decode('Panel Statistics for ' . $shipmentResult['shipment_code'], ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex(1) . 1)->getFont()->setBold(true);
            $rowIndex = 3;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Number of Participating Sites', ENT_QUOTES, 'UTF-8'));
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $panelStatistics['participating_sites'], ENT_QUOTES, 'UTF-8'));

            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Number of Responses Received', ENT_QUOTES, 'UTF-8'));
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $panelStatistics['response_received'], ENT_QUOTES, 'UTF-8'));

            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Number of Responses Excluded', ENT_QUOTES, 'UTF-8'));
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $panelStatistics['excluded'], ENT_QUOTES, 'UTF-8'));

            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Number of Participants Able to Submit', ENT_QUOTES, 'UTF-8'));
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $panelStatistics['able_to_submit'], ENT_QUOTES, 'UTF-8'));

            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Number of Participants Scoring 80% or Higher', ENT_QUOTES, 'UTF-8'));
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $panelStatistics['scored_higher_than_80'], ENT_QUOTES, 'UTF-8'));

            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Number of Participants Scoring 100%', ENT_QUOTES, 'UTF-8'));
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $panelStatistics['scored_100'], ENT_QUOTES, 'UTF-8'));

            $rowIndex = ($rowIndex + 2);
            $columnIndex = 1;

            /* Non participant country */
            // Admin pages see every lab; a data manager sees only their own labs.
            $scopedDmId = Application_Service_Common::getScopedDmId();
            $nonParticipatingCountriesQuery = "SELECT countries.iso_name AS country_name,
                CASE WHEN IFNULL(spm.is_pt_test_not_performed, 'no') = 'yes' THEN IFNULL(rntr.ntr_reason, 'Unknown') ELSE NULL END AS not_tested_reason,
                SUM(CASE WHEN IFNULL(spm.is_pt_test_not_performed, 'no') = 'yes' THEN 1 ELSE 0 END) AS is_pt_test_not_performed,
                COUNT(spm.map_id) AS number_of_participants
                FROM shipment_participant_map AS spm
                JOIN participant AS p ON p.participant_id = spm.participant_id
                JOIN countries ON countries.id = p.country ";
            if ($scopedDmId !== null) {
                $nonParticipatingCountriesQuery .= ' JOIN participant_manager_map AS pmm ON p.participant_id = pmm.participant_id ';
            }
            $nonParticipatingCountriesQuery .= ' LEFT JOIN r_response_not_tested_reasons AS rntr ON rntr.ntr_id = spm.pt_not_tested_reason
                WHERE spm.shipment_id = ?';
            if ($scopedDmId !== null) {
                $nonParticipatingCountriesQuery .= " AND pmm.dm_id IN({$scopedDmId}) ";
            }
            $nonParticipatingCountriesQuery .= ' GROUP BY countries.iso_name, rntr.ntr_reason ORDER BY countries.iso_name, rntr.ntr_reason ASC;';
            $nonParticipantingCountries = $db->query($nonParticipatingCountriesQuery, [$params['shipmentId']])->fetchAll();
            $nonParticipatingCountriesExist = false;
            $nonParticipationReasons = [];
            foreach ($nonParticipantingCountries as $nonParticipantingCountry) {
                if (isset($nonParticipantingCountry['not_tested_reason']) && !in_array($nonParticipantingCountry['not_tested_reason'], $nonParticipationReasons)) {
                    $nonParticipatingCountriesExist = true;
                    array_push($nonParticipationReasons, $nonParticipantingCountry['not_tested_reason']);
                }
            }
            sort($nonParticipationReasons);
            if ($nonParticipatingCountriesExist) {
                $nonParticipatingCountriesMap = [];
                foreach ($nonParticipantingCountries as $nonParticipantingCountry) {
                    if (!array_key_exists($nonParticipantingCountry['country_name'], $nonParticipatingCountriesMap)) {
                        $nonParticipatingCountriesMap[$nonParticipantingCountry['country_name']] = [
                            'not_participated' => 0,
                            'total_participants' => 0,
                        ];
                        foreach ($nonParticipationReasons as $nonParticipationReason) {
                            $nonParticipatingCountriesMap[$nonParticipantingCountry['country_name']][$nonParticipationReason] = 0;
                        }
                    }
                    $nonParticipatingCountriesMap[$nonParticipantingCountry['country_name']]['total_participants'] += intval($nonParticipantingCountry['number_of_participants']);
                    if (isset($nonParticipantingCountry['not_tested_reason'])) {
                        $nonParticipatingCountriesMap[$nonParticipantingCountry['country_name']][$nonParticipantingCountry['not_tested_reason']] = intval($nonParticipantingCountry['is_pt_test_not_performed']);
                        $nonParticipatingCountriesMap[$nonParticipantingCountry['country_name']]['not_participated'] += intval($nonParticipantingCountry['is_pt_test_not_performed']);
                    }
                }
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('List of countries with non-participating sites', ENT_QUOTES, 'UTF-8'));
                $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
                $columnIndex++;
                foreach ($nonParticipationReasons as $nonParticipationReason) {
                    $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $nonParticipationReason, ENT_QUOTES, 'UTF-8'));
                    $columnIndex++;
                }
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Total', ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Rate non-participation', ENT_QUOTES, 'UTF-8'));

                $rowIndex++;
                foreach ($nonParticipatingCountriesMap as $nonParticipatingCountryName => $nonParticipatingCountryData) {
                    if ($nonParticipatingCountryData['not_participated'] > 0) {
                        $columnIndex = 1;
                        $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $nonParticipatingCountryName, ENT_QUOTES, 'UTF-8'));
                        $columnIndex++;
                        foreach ($nonParticipationReasons as $nonParticipationReason) {
                            if (isset($nonParticipatingCountryData[$nonParticipationReason])) {
                                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $nonParticipatingCountryData[$nonParticipationReason], ENT_QUOTES, 'UTF-8'));
                            }
                            $columnIndex++;
                        }
                        $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $nonParticipatingCountryData['not_participated'], ENT_QUOTES, 'UTF-8'));
                        $columnIndex++;
                        $notParticipatedRatio = 0;
                        if ($nonParticipatingCountryData['total_participants'] > 0) {
                            $notParticipatedRatio = $nonParticipatingCountryData['not_participated'] / $nonParticipatingCountryData['total_participants'];
                        }
                        $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $notParticipatedRatio, ENT_QUOTES, 'UTF-8'));
                    }
                }
                $rowIndex++;
                $columnIndex = 1;
            }
            /* Error code */
            // Admin pages see every lab; a data manager sees only their own labs.
            $scopedDmId = Application_Service_Common::getScopedDmId();
            $errorCodesQuery = 'SELECT res.error_code, COUNT(*) AS number_of_occurrences
                FROM shipment_participant_map AS spm
                JOIN response_result_tb AS res ON res.shipment_map_id = spm.map_id
                JOIN participant AS p ON p.participant_id = spm.participant_id ';
            if ($scopedDmId !== null) {
                $errorCodesQuery .= ' JOIN participant_manager_map AS pmm ON p.participant_id = pmm.participant_id ';
            }
            $errorCodesQuery .= " WHERE spm.shipment_id = ?
                AND res.error_code <> ''";
            if ($scopedDmId !== null) {
                $errorCodesQuery .= " AND pmm.dm_id IN({$scopedDmId}) ";
            }
            $errorCodesQuery .= ' GROUP BY res.error_code ORDER BY error_code ASC;';
            $errorCodes = $db->query($errorCodesQuery, [$params['shipmentId']])->fetchAll();
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Error Codes Encountered', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Number of Occurrences', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $rowIndex++;
            $columnIndex = 1;
            foreach ($errorCodes as $errorCode) {
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $errorCode['error_code'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $errorCode['number_of_occurrences'], ENT_QUOTES, 'UTF-8'));
                $rowIndex++;
                $columnIndex = 1;
            }

            // Admin pages see every lab; a data manager sees only their own labs.
            $scopedDmId = Application_Service_Common::getScopedDmId();
            $discordantResultsInnerQuery = "FROM (
                SELECT p.unique_identifier,
                    p.lab_name,
                    ref.sample_id,
                    ref.sample_label,
                    res.mtb_detected AS res_mtb,
                    CASE WHEN a.short_name = 'xpert-mtb-rif-ultra' THEN ref.mtb_detected ELSE ref.mtb_detected END AS ref_mtb,
                    res.rif_resistance AS res_rif,
                    CASE WHEN a.short_name = 'xpert-mtb-rif-ultra' THEN ref.rif_resistance ELSE ref.rif_resistance END AS ref_rif,
                    CASE WHEN res.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN 1 ELSE 0 END AS res_mtb_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace')) OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace')) THEN 1 ELSE 0 END AS ref_mtb_detected,
                    CASE WHEN res.mtb_detected = 'not-detected' THEN 1 ELSE 0 END AS res_mtb_not_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.mtb_detected = 'not-detected') OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.mtb_detected = 'not-detected') THEN 1 ELSE 0 END AS ref_mtb_not_detected,
                    CASE WHEN res.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') AND res.rif_resistance = 'detected' THEN 1 ELSE 0 END AS res_rif_resistance_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.rif_resistance = 'detected') OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.rif_resistance = 'detected') THEN 1 ELSE 0 END AS ref_rif_resistance_detected,
                    CASE WHEN res.mtb_detected IN ('not-detected', 'detected', 'high', 'medium', 'low', 'very-low') AND IFNULL(res.rif_resistance, '') IN ('not-detected', 'na', '') THEN 1 ELSE 0 END AS res_rif_resistance_not_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.rif_resistance <> 'detected') OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.rif_resistance <> 'detected') THEN 1 ELSE 0 END AS ref_rif_resistance_not_detected
                    FROM shipment_participant_map AS spm
                    JOIN participant AS p ON p.participant_id = spm.participant_id
                    JOIN response_result_tb AS res ON res.shipment_map_id = spm.map_id
                    JOIN reference_result_tb AS ref ON ref.shipment_id = spm.shipment_id
                                                    AND ref.sample_id = res.sample_id
                    LEFT JOIN r_tb_assay AS a ON a.id = JSON_UNQUOTE(JSON_EXTRACT(spm.attributes, \"$.assay_name\")) ";
            if ($scopedDmId !== null) {
                $discordantResultsInnerQuery .= ' JOIN participant_manager_map AS pmm ON p.participant_id = pmm.participant_id ';
            }
            $discordantResultsInnerQuery .= ' WHERE spm.shipment_id = ?
                    AND ' . Application_Service_Evaluation::sqlResponseSubmitted('spm') . "
                    AND IFNULL(spm.is_pt_test_not_performed, 'no') <> 'yes'";

            if ($scopedDmId !== null) {
                $discordantResultsInnerQuery .= ' AND pmm.dm_id IN(' . $scopedDmId . ') ';
            }
            $discordantResultsInnerQuery .= ' ) AS rifDetect';
            $discordantResultsQuery = "SELECT rifDetect.sample_label,
                SUM(CASE WHEN rifDetect.res_mtb_detected = 1 AND rifDetect.ref_mtb_not_detected = 1 THEN 1 ELSE 0 END) AS false_positives,
                SUM(CASE WHEN rifDetect.res_mtb_not_detected = 1 AND rifDetect.ref_mtb_detected = 1 THEN 1 ELSE 0 END) AS false_negatives,
                SUM(CASE WHEN rifDetect.res_rif_resistance_detected = 1 AND rifDetect.ref_rif_resistance_not_detected = 1 THEN 1 ELSE 0 END) AS false_resistances
                $discordantResultsInnerQuery
                GROUP BY rifDetect.sample_id
                ORDER BY rifDetect.sample_id ASC;";
            $discordantResults = $db->query($discordantResultsQuery, [$params['shipmentId']])->fetchAll();
            $rowIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Discordant Results', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            foreach ($discordantResults as $discordantResultAggregate) {
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantResultAggregate['sample_label'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
            }
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Total', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('False positives', ENT_QUOTES, 'UTF-8'));
            $falsePositivesTotal = 0;
            foreach ($discordantResults as $discordantResultAggregate) {
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantResultAggregate['false_positives'], ENT_QUOTES, 'UTF-8'));
                $falsePositivesTotal += intval($discordantResultAggregate['false_positives']);
            }
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $falsePositivesTotal, ENT_QUOTES, 'UTF-8'));
            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('False negatives', ENT_QUOTES, 'UTF-8'));
            $falseNegativesTotal = 0;
            foreach ($discordantResults as $discordantResultAggregate) {
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantResultAggregate['false_negatives'], ENT_QUOTES, 'UTF-8'));
                $falseNegativesTotal += intval($discordantResultAggregate['false_negatives']);
            }
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $falseNegativesTotal, ENT_QUOTES, 'UTF-8'));
            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('False resistance', ENT_QUOTES, 'UTF-8'));
            $falseResistanceTotal = 0;
            foreach ($discordantResults as $discordantResultAggregate) {
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantResultAggregate['false_resistances'], ENT_QUOTES, 'UTF-8'));
                $falseResistanceTotal += intval($discordantResultAggregate['false_resistances']);
            }
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $falseResistanceTotal, ENT_QUOTES, 'UTF-8'));

            // Admin pages see every lab; a data manager sees only their own labs.
            $scopedDmId = Application_Service_Common::getScopedDmId();
            $discordantCountriesQuery = "SELECT rifDetect.country_name,
                SUM(CASE WHEN (rifDetect.res_mtb_detected = 1 AND rifDetect.ref_mtb_not_detected = 1) OR (rifDetect.res_mtb_not_detected = 1 AND rifDetect.ref_mtb_detected = 1) OR (rifDetect.res_rif_resistance_detected = 1 AND rifDetect.ref_rif_resistance_not_detected = 1) THEN 1 ELSE 0 END) AS discordant,
                COUNT(rifDetect.country_id) AS total_results
                FROM (
                SELECT countries.id AS country_id,
                    countries.iso_name AS country_name,
                    CASE WHEN res.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') THEN 1 ELSE 0 END AS res_mtb_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace')) OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace')) THEN 1 ELSE 0 END AS ref_mtb_detected,
                    CASE WHEN res.mtb_detected = 'not-detected' THEN 1 ELSE 0 END AS res_mtb_not_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.mtb_detected = 'not-detected') OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.mtb_detected = 'not-detected') THEN 1 ELSE 0 END AS ref_mtb_not_detected,
                    CASE WHEN res.mtb_detected IN ('detected', 'high', 'medium', 'low', 'very-low', 'trace') AND res.rif_resistance = 'detected' THEN 1 ELSE 0 END AS res_rif_resistance_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.rif_resistance = 'detected') OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.rif_resistance = 'detected') THEN 1 ELSE 0 END AS ref_rif_resistance_detected,
                    CASE WHEN res.mtb_detected IN ('not-detected', 'detected', 'high', 'medium', 'low', 'very-low') AND IFNULL(res.rif_resistance, '') IN ('not-detected', 'na', '') THEN 1 ELSE 0 END AS res_rif_resistance_not_detected,
                    CASE WHEN (a.short_name = 'xpert-mtb-rif-ultra' AND ref.rif_resistance <> 'detected') OR (IFNULL(a.short_name, 'xpert-mtb-rif') = 'xpert-mtb-rif' AND ref.rif_resistance <> 'detected') THEN 1 ELSE 0 END AS ref_rif_resistance_not_detected
                FROM shipment_participant_map AS spm
                JOIN participant AS p ON p.participant_id = spm.participant_id
                JOIN countries ON countries.id = p.country
                JOIN response_result_tb AS res ON res.shipment_map_id = spm.map_id
                JOIN reference_result_tb AS ref ON ref.shipment_id = spm.shipment_id AND ref.sample_id = res.sample_id
                LEFT JOIN r_tb_assay AS a ON a.id = JSON_UNQUOTE(JSON_EXTRACT(spm.attributes, \"$.assay_name\")) ";
            if ($scopedDmId !== null) {
                $discordantCountriesQuery .= ' JOIN participant_manager_map AS pmm ON p.participant_id = pmm.participant_id ';
            }
            $discordantCountriesQuery .= ' WHERE spm.shipment_id = ?
                AND ' . Application_Service_Evaluation::sqlResponseSubmitted('spm') . "
                AND IFNULL(spm.is_pt_test_not_performed, 'no') <> 'yes'";
            if ($scopedDmId !== null) {
                $discordantCountriesQuery .= ' AND pmm.dm_id IN(' . $scopedDmId . ') ';
            }
            $discordantCountriesQuery .= ' ) AS rifDetect GROUP BY rifDetect.country_id ORDER BY rifDetect.country_name ASC;';
            $discordantCountries = $db->query($discordantCountriesQuery, [$params['shipmentId']])->fetchAll();
            $rowIndex++;
            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('List the countries reporting discordant results + count of discordant results', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $panelStatisticsSheet->mergeCells("A$rowIndex:C$rowIndex");
            $rowIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Country', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('# Discordant', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('% Discordant', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            foreach ($discordantCountries as $discordantCountry) {
                $rowIndex++;
                $columnIndex = 1;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantCountry['country_name'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode(intval($discordantCountry['discordant']), ENT_QUOTES, 'UTF-8'), DataType::TYPE_NUMERIC);
                $columnIndex++;
                $countryDiscordantRatio = 0;
                if (intval($discordantCountry['total_results']) > 0) {
                    $countryDiscordantRatio = intval($discordantCountry['discordant']) / intval($discordantCountry['total_results']);
                }
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $countryDiscordantRatio, ENT_QUOTES, 'UTF-8'), DataType::TYPE_NUMERIC);
            }

            $discordantResultsParticipantsQuery = "SELECT LPAD(rifDetect.unique_identifier, 10, '0') AS sorting_unique_identifier,
            rifDetect.unique_identifier,
            rifDetect.lab_name,
            rifDetect.sample_label,
            rifDetect.sample_id,
            CASE
                WHEN rifDetect.res_mtb = 'error' THEN 'Error'
                WHEN rifDetect.res_mtb = 'not-detected' THEN 'Not Detected'
                WHEN rifDetect.res_mtb = 'no-result' THEN 'No Result'
                WHEN rifDetect.res_mtb = 'very-low' THEN 'Very Low'
                WHEN rifDetect.res_mtb = 'trace' THEN 'Trace'
                WHEN rifDetect.res_mtb = 'na' THEN 'N/A'
                WHEN IFNULL(rifDetect.res_mtb, '') = '' THEN NULL
                ELSE CONCAT(UPPER(SUBSTRING(rifDetect.res_mtb, 1, 1)), SUBSTRING(rifDetect.res_mtb, 2, 254))
            END AS res_mtb_detected,
            CASE
                WHEN rifDetect.ref_mtb = 'error' THEN 'Error'
                WHEN rifDetect.ref_mtb = 'not-detected' THEN 'Not Detected'
                WHEN rifDetect.ref_mtb = 'no-result' THEN 'No Result'
                WHEN rifDetect.ref_mtb = 'very-low' THEN 'Very Low'
                WHEN rifDetect.ref_mtb = 'trace' THEN 'Trace'
                WHEN rifDetect.ref_mtb = 'na' THEN 'N/A'
                WHEN IFNULL(rifDetect.ref_mtb, '') = '' THEN NULL
                ELSE CONCAT(UPPER(SUBSTRING(rifDetect.ref_mtb, 1, 1)), SUBSTRING(rifDetect.ref_mtb, 2, 254))
            END AS ref_mtb_detected,
            CASE
                WHEN rifDetect.res_rif = 'error' THEN 'Error'
                WHEN rifDetect.res_rif = 'not-detected' THEN 'Not Detected'
                WHEN rifDetect.res_rif = 'no-result' THEN 'No Result'
                WHEN rifDetect.res_rif = 'invalid' THEN 'Invalid'
                WHEN rifDetect.res_rif IN ('detected', 'trace', 'very-low', 'low', 'medium', 'high') AND IFNULL(rifDetect.res_rif, 'na') = 'na' THEN 'Not Detected'
                WHEN rifDetect.res_rif = 'not-detected' THEN 'Not Detected'
                WHEN rifDetect.res_rif = 'no-result' THEN 'No Result'
                WHEN rifDetect.res_rif = 'very-low' THEN 'Very Low'
                WHEN rifDetect.res_rif = 'na' THEN 'N/A'
                WHEN rifDetect.res_rif = 'not-detected' AND IFNULL(rifDetect.res_rif, '') = '' THEN 'N/A'
                WHEN rifDetect.res_rif IN ('no-result', 'not-detected', 'invalid') AND IFNULL(rifDetect.res_rif, '') = '' THEN 'N/A'
                ELSE CONCAT(UPPER(SUBSTRING(rifDetect.res_rif, 1, 1)), SUBSTRING(rifDetect.res_rif, 2, 254))
            END AS res_rif_resistance,
            CASE
                WHEN rifDetect.ref_rif = 'error' THEN 'Error'
                WHEN rifDetect.ref_rif = 'not-detected' THEN 'Not Detected'
                WHEN rifDetect.ref_rif = 'no-result' THEN 'No Result'
                WHEN rifDetect.ref_rif = 'invalid' THEN 'Invalid'
                WHEN rifDetect.ref_rif IN ('detected', 'trace', 'very-low', 'low', 'medium', 'high') AND IFNULL(rifDetect.ref_rif, 'na') = 'na' THEN 'Not Detected'
                WHEN rifDetect.ref_rif = 'not-detected' THEN 'Not Detected'
                WHEN rifDetect.ref_rif = 'no-result' THEN 'No Result'
                WHEN rifDetect.ref_rif = 'very-low' THEN 'Very Low'
                WHEN rifDetect.ref_rif = 'na' THEN 'N/A'
                WHEN rifDetect.ref_rif = 'not-detected' AND IFNULL(rifDetect.ref_rif, '') = '' THEN 'N/A'
                WHEN rifDetect.ref_mtb IN ('no-result', 'not-detected', 'invalid') AND IFNULL(rifDetect.ref_rif, '') = '' THEN 'N/A'
                ELSE CONCAT(UPPER(SUBSTRING(rifDetect.ref_rif, 1, 1)), SUBSTRING(rifDetect.ref_rif, 2, 254))
            END AS ref_rif_resistance,
            CASE
                WHEN rifDetect.res_mtb_detected = 1 AND rifDetect.ref_mtb_not_detected = 1 THEN 'False Positive'
                WHEN rifDetect.res_mtb_not_detected = 1 AND rifDetect.ref_mtb_detected = 1 THEN 'False Negative'
                WHEN rifDetect.res_rif_resistance_detected = 1 AND rifDetect.ref_rif_resistance_not_detected = 1 THEN 'False Resistance Detected'
            END AS non_concordance_reason
            $discordantResultsInnerQuery
            WHERE (rifDetect.res_mtb_detected = 1 AND rifDetect.ref_mtb_not_detected = 1)
            OR (rifDetect.res_mtb_not_detected = 1 AND rifDetect.ref_mtb_detected = 1)
            OR (rifDetect.res_rif_resistance_detected = 1 AND rifDetect.ref_rif_resistance_not_detected = 1)
            ORDER BY sorting_unique_identifier ASC, sample_id ASC;";
            $discordantParticipants = $db->query($discordantResultsParticipantsQuery, [$params['shipmentId']])->fetchAll();
            $rowIndex++;
            $rowIndex++;
            $columnIndex = 1;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('List the participants reporting discordant results', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $panelStatisticsSheet->mergeCells("A$rowIndex:H$rowIndex");
            $rowIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('PT ID', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Participant', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Sample', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('MTB Detected', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Expected MTB Detected', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Rif Resistance', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Expected Rif Resistance', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            $columnIndex++;
            $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode('Reason for Discordance', ENT_QUOTES, 'UTF-8'));
            $panelStatisticsSheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->getFont()->setBold(true);
            foreach ($discordantParticipants as $discordantParticipant) {
                $rowIndex++;
                $columnIndex = 1;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['unique_identifier'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['lab_name'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['sample_label'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['res_mtb_detected'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['ref_mtb_detected'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['res_rif_resistance'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['ref_rif_resistance'], ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
                $panelStatisticsSheet->getCell(Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex)->setValueExplicit(html_entity_decode((string) $discordantParticipant['non_concordance_reason'], ENT_QUOTES, 'UTF-8'));
            }
            foreach (range('A', 'Z') as $columnID) {
                $panelStatisticsSheet->getColumnDimension($columnID)->setAutoSize(true);
            }
            $this->fetchTbAllSitesResultsSheet($db, $params['shipmentId'], $excel, $sheetIndex);
            $tempUploadFolder = realpath(TEMP_UPLOAD_PATH);
            if (!file_exists($tempUploadFolder . DIRECTORY_SEPARATOR . 'generated-tb-reports')) {
                mkdir($tempUploadFolder . DIRECTORY_SEPARATOR . 'generated-tb-reports', 0777, true);
            }
            $fileSafeShipmentCode = str_replace(' ', '-', str_replace(array_merge(
                array_map('chr', range(0, 31)),
                ['<', '>', ':', '"', '/', '\\', '|', '?', '*']
            ), '', $shipmentResult['shipment_code']));

            Pt_Commons_SpreadsheetUtility::removeEmptyDefaultSheet($excel);
            $writer = IOFactory::createWriter($excel, 'Xlsx');
            $filename = $fileSafeShipmentCode . '-xtpt-indicators-' . date('d-M-Y-H-i-s') . '.xlsx';
            $writer->save($tempUploadFolder . DIRECTORY_SEPARATOR . 'generated-tb-reports' . DIRECTORY_SEPARATOR . $filename);
            return [
                'report-name' => $filename,
            ];
        } catch (Exception $exc) {
            Pt_Commons_LoggerUtility::logError('Failed to generate participant performance report (Excel): ' . $exc->getMessage(), [
                'file'  => $exc->getFile(),
                'line'  => $exc->getLine(),
                'trace' => $exc->getTraceAsString(),
            ]);

            return '';
        }
    }

    public function fetchTbAllSitesResultsSheet($db, $shipmentId, $excel, $sheetIndex)
    {
        $queryString = file_get_contents(sprintf('%s/Reports/getTbAllSitesResultsSheet.sql', __DIR__));

        $userCondition = '';
        $queryString = str_replace('{USER_CONDITION}', $userCondition, $queryString);
        $queryString = str_replace('{UNAPPROVED_LATE}', Application_Service_Evaluation::sqlUnapprovedLateSubmission('shipment_participant_map'), $queryString);
        $query = $db->query($queryString, [$shipmentId]);

        $results = $query->fetchAll();

        $sheet = new Worksheet($excel, "All Sites' Results");
        $excel->addSheet($sheet, $sheetIndex);
        // PhpSpreadsheet numbers columns from 1.
        $columnIndex = 1;
        if (!empty($results[0])) {
            foreach ($results[0] as $columnName => $value) {
                // The report date carries a time: name the timezone it is in, as the results export does.
                if ($columnName === 'Date PT Results Reported') {
                    $columnName .= ' (' . Pt_Commons_DateUtility::appTimezoneLabel() . ')';
                }
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($columnIndex) . 1, html_entity_decode($columnName, ENT_QUOTES, 'UTF-8'));
                $sheet->getStyle(Coordinate::stringFromColumnIndex($columnIndex) . 1)->getFont()->setBold(true);
                $columnIndex++;
            }
        }

        $sheet->getDefaultRowDimension()->setRowHeight(15);
        $rowNumber = 1; // $row 0 is already the column headings

        foreach ($results as $result) {
            $rowNumber++;
            $columnIndex = 1;
            foreach ($result as $columnName => $value) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($columnIndex) . $rowNumber, html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'));
                $columnIndex++;
            }
        }

        foreach ($sheet->getColumnIterator() as $column) {
            $sheet->getColumnDimension($column->getColumnIndex())->setAutoSize(true);
        }
        return $sheet;
    }
}
