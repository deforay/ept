<?php

use Application_Service_Common as Common;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Pt_Commons_JsonUtility as JsonUtility;

final class Application_Model_Dts
{
    private $db = null;

    /** @var Zend_Translate */
    protected $translator;

    public function __construct()
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->translator = Zend_Registry::get('translate');
    }

    private function getFinalResults()
    {
        $fRes = $this->db->fetchAll('SELECT * FROM r_results');
        $response = [];
        foreach ($fRes as $r) {
            $response[$r['result_id']] = $r['result_name'];
        }
        return $response;
    }

    public function evaluate($shipmentResult, $shipmentId, $reEvaluate = false)
    {

        ini_set('memory_limit', '-1');
        $maxScore = 0;
        $scoreHolder = [];
        $config = Pt_Commons_SchemeConfig::get('dts');
        $schemeService = new Application_Service_Schemes();
        $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($shipmentResult[0]['shipment_attributes']);
        $dtsSchemeType = (isset($shipmentAttributes['dtsSchemeType']) && $shipmentAttributes['dtsSchemeType'] != '') ? $shipmentAttributes['dtsSchemeType'] : null;
        $syphilisEnabled = (isset($shipmentAttributes['enableSyphilis']) && $shipmentAttributes['enableSyphilis'] == 'yes') ? true : false;
        $rtriEnabled = (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes') ? true : false;

        if ($rtriEnabled) {
            $possibleResultsArray = $schemeService->getPossibleResults('recency');
            $possibleRecencyResults = [];
            foreach ($possibleResultsArray as $row) {
                $row['result_code'] = $row['id'];
                $possibleRecencyResults[] = $row;
            }
        }

        $correctiveActions = $this->getDtsCorrectiveActions();
        if ($syphilisEnabled) {
            $testMode = 'dts+syphilis';
        } elseif ($rtriEnabled) {
            $testMode = 'dts+rtri';
        } else {
            $testMode = 'dts';
        }
        $recommendedTestkits = $this->getRecommededDtsTestkits($testMode);
        $resultsForShipmentDataset = $this->getDtsSamples($shipmentId);
        $resultsForShipment = [];
        foreach ($resultsForShipmentDataset as $r) {
            $resultsForShipment[$r['participant_id']][] = $r;
        }

        $finalResultArray = $this->getFinalResults();

        // Vietnam: diluted-sample peer-consensus needs every participant in scope, so compute
        // the "Not Evaluated" exclusions up front (here) and feed them into the per-participant
        // pass via $context. Empty for all other schemes.
        $vietnamConsensusExclusions = [];
        if ($dtsSchemeType === 'vietnam') {
            $vietnamConsensusExclusions = $this->vietnamConsensusExclusions(
                $resultsForShipmentDataset,
                $recommendedTestkits,
                $this->getDtsResultCodeMap()
            );
        }

        $shipmentWhere = $this->db->quoteInto('shipment_id = ?', $shipmentId);
        // A kept manual override keeps its findings, follow-up flag and exclusion, so the
        // reset leaves those rows alone.
        $this->db->update(
            'shipment_participant_map',
            ['failure_reason' => null, 'is_followup' => 'no', 'is_excluded' => 'no'],
            [$shipmentWhere, "manual_override <> 'yes'"]
        );
        $this->db->update(
            'shipment_participant_map',
            ['is_excluded' => 'yes'],
            [
                $shipmentWhere,
                "IFNULL(is_pt_test_not_performed, 'no') = 'yes'",
            ]
        );

        foreach ($shipmentResult as $index => $shipment) {
            Pt_Commons_MiscUtility::updateHeartbeat('shipment', 'shipment_id', $shipmentId);

            $participantResults = $resultsForShipment[$shipment['participant_id']] ?? [];
            $evaluationOutcome = $this->evaluateSingleShipment(
                $shipment,
                $participantResults,
                [
                    'config' => $config,
                    'correctiveActions' => $correctiveActions,
                    'recommendedTestkits' => $recommendedTestkits,
                    'finalResultArray' => $finalResultArray,
                    'shipmentAttributes' => $shipmentAttributes,
                    'dtsSchemeType' => $dtsSchemeType,
                    'syphilisEnabled' => $syphilisEnabled,
                    'rtriEnabled' => $rtriEnabled,
                    'possibleRecencyResults' => $possibleRecencyResults ?? [],
                    'vietnamConsensusExclusions' => $vietnamConsensusExclusions,
                ]
            );

            if (!empty($evaluationOutcome['shouldSkip'])) {
                continue;
            }

            if (isset($evaluationOutcome['shipmentResultEntry'])) {
                $shipmentResult[$index] = $evaluationOutcome['shipmentResultEntry'];
            }

            if (!empty($evaluationOutcome['scoreHolderEntry'])) {
                foreach ($evaluationOutcome['scoreHolderEntry'] as $mapId => $score) {
                    $scoreHolder[$mapId] = $score;
                }
            }

            if (isset($evaluationOutcome['maxScore'])) {
                $maxScore = $evaluationOutcome['maxScore'];
            }
        }

        if (!empty($scoreHolder)) {
            $averageScore = round(array_sum($scoreHolder) / count($scoreHolder), 2);
        } else {
            $averageScore = 0;
        }

        // if ($shipment['is_excluded'] == 'yes' && $shipment['is_pt_test_not_performed'] == 'yes') {
        // 	$this->db->update('shipment', array('max_score' => 0, 'average_score' => 0, 'status' => 'not-evaluated'), $this->db->quoteInto('shipment_id = ?', $shipmentId));
        // } else {
        $this->db->update('shipment', ['max_score' => $maxScore, 'average_score' => $averageScore, 'status' => 'evaluated'], $shipmentWhere);
        // }
        return $shipmentResult;
    }

    private function evaluateSingleShipment(array $shipment, array $results, array $context)
    {
        $shipmentResultEntry = [];
        $scoreHolderEntry = [];
        $config = $context['config'];
        $correctiveActions = $context['correctiveActions'];
        $recommendedTestkits = $context['recommendedTestkits'];
        $finalResultArray = $context['finalResultArray'];
        $shipmentAttributes = $context['shipmentAttributes'];
        $noOfTestsInPanel = (int)($shipmentAttributes['noOfTestsInPanel'] ?? 0);
        $dtsSchemeType = $context['dtsSchemeType'];
        $syphilisEnabled = $context['syphilisEnabled'];
        $rtriEnabled = $context['rtriEnabled'];
        $possibleRecencyResults = $context['possibleRecencyResults'];
        $vietnamConsensusExclusions = $context['vietnamConsensusExclusions'] ?? [];
        // A 2-test panel (dtsOptionalTest3) has no Test 3 to require.
        $requireTest3 = $dtsSchemeType === 'updated-3-tests'
            && ($config['dtsRequireTest3'] ?? 'no') === 'yes'
            && ($config['dtsOptionalTest3'] ?? 'no') !== 'yes';

        // dump($results[0]['map_id']);
        // dump($results[0]['response_status']);
        // dump(empty($results) || $results[0]['is_pt_test_not_performed'] == 'yes' || $results[0]['response_status'] == 'noresponse');
        // A draft is not a submitted response, so evaluation does not score it.
        $isDraft = !empty($results) && $results[0]['response_status'] == 'draft';
        if (empty($results) || $results[0]['is_pt_test_not_performed'] == 'yes' || $results[0]['response_status'] == 'noresponse' || $isDraft) {
            $shipment['is_excluded'] = 'yes';
            // A lab that did not test or did not respond has no result to pass. It is
            // excluded, as in every scheme, whatever its manual override, and keeps no
            // result, finding or corrective action from an earlier evaluation.
            $this->db->update(
                'shipment_participant_map',
                ['final_result' => 3, 'shipment_score' => 0, 'documentation_score' => 0, 'failure_reason' => null, 'is_excluded' => 'yes', 'is_followup' => 'yes'],
                $this->db->quoteInto('map_id = ?', $shipment['map_id'])
            );
            $this->clearCorrectiveActions($shipment['map_id']);
            return [
                'shouldSkip' => true,
                'shipmentResultEntry' => $shipment,
                'scoreHolderEntry' => [],
                'maxScore' => 0,
            ];
        }

        // setting the following as no by default. Might become 'yes' if some conditions match
        $shipment['is_excluded'] = 'no';
        $shipment['is_followup'] = 'no';
        $mapWhere = $this->db->quoteInto('map_id = ?', $shipment['map_id']);

        $totalScore = 0;
        $maxScore = 0;
        $mandatoryResult = '';
        $lotResult = '';
        $testKitExpiryResult = '';
        $lotResult = '';
        $scoreResult = '';
        $failureReason = [];
        $correctiveActionList = [];
        $algoResult = '';
        $anyAlgoFail = false; // sticky: true if any per-sample algo verdict was Fail
        $lastDateResult = '';
        $controlTesKitFail = '';

        $attributes = Pt_Commons_JsonUtility::safeDecode($shipment['attributes']);

        $attributes['algorithm'] ??= null;
        //$attributes['sample_rehydration_date'] = $attributes['sample_rehydration_date'] ?: null;

        $isScreening = ((isset($shipmentAttributes['screeningTest']) && $shipmentAttributes['screeningTest'] == 'yes') || (isset($attributes['dts_test_panel_type']) && $attributes['dts_test_panel_type'] === 'screening')) ? true : false;
        $isConfirmatory = (isset($attributes['dts_test_panel_type']) && $attributes['dts_test_panel_type'] === 'confirmatory') ? true : false;

        // A response an earlier evaluation stamped 'late' goes back to 'responded' when
        // it is on time now, e.g. after the deadline was extended (shared rule).
        Application_Service_Evaluation::restoreOnTimeResponse($this->db, $shipment);

        $lastDateResult = self::applyLateDecision($shipment, $failureReason, $correctiveActionList, $correctiveActions[1] ?? '');

        // CORRECT SERIAL RESPONSES 'NXX','PNN','PPX','PNP';
        // CORRECT PARALLEL RESPONSES 'PPX','PNP','PNN','NNX','NPN','NPP';

        // 3 tests algo added for Myanmar initally, might be used in other places eventually
        //$threeTestCorrectResponses = ['NXX','PPP'];

        if (empty($results[0]['shipment_test_date'])) {
            Pt_Commons_LoggerUtility::logWarning('Shipment Test Date is missing for shipment map id: ' . $shipment['map_id'] . '. Cannot evaluate DTS results.');
        }

        $testedOn = new DateTimeImmutable($results[0]['shipment_test_date'] ?? $shipment['shipment_test_report_date'] ?? 'now');

        // Getting the Test Date string to show in Corrective Actions and other sentences
        $testDate = $testedOn->format('d-M-Y');

        $testKitDb = new Application_Model_DbTable_Testkitnames();
        $testKitMeta = [
            1 => [
                'nameField' => 'test_kit_name_1',
                'lotField' => 'lot_no_1',
                'expField' => 'exp_date_1',
                'resultField' => 'test_result_1',
            ],
            2 => [
                'nameField' => 'test_kit_name_2',
                'lotField' => 'lot_no_2',
                'expField' => 'exp_date_2',
                'resultField' => 'test_result_2',
            ],
            3 => [
                'nameField' => 'test_kit_name_3',
                'lotField' => 'lot_no_3',
                'expField' => 'exp_date_3',
                'resultField' => 'test_result_3',
            ],
        ];

        $testKitNames = [];
        $testKitExpired = [];
        $testKitRecommendedUsed = [];

        foreach ($testKitMeta as $kitIndex => $fields) {
            $testKitNames[$kitIndex] = '';
            $testKitExpired[$kitIndex] = null;
            $testKitRecommendedUsed[$kitIndex] = null;

            // Resolve kit ID by scanning all result rows for the first non-empty value
            $resolvedKitId = $results[0][$fields['nameField']] ?? null;
            if (empty($resolvedKitId) || trim((string) $resolvedKitId) === '') {
                foreach ($results as $rRow) {
                    if (!empty($rRow[$fields['nameField']]) && trim((string) $rRow[$fields['nameField']]) !== '') {
                        $resolvedKitId = $rRow[$fields['nameField']];
                        break;
                    }
                }
            }

            // Lookup human-readable test kit name if we have an ID (string per schema)
            if (!empty($resolvedKitId)) {
                $kitName = $testKitDb->getTestKitNameById((string) $resolvedKitId);
                if (isset($kitName[0])) {
                    $testKitNames[$kitIndex] = $kitName[0];
                }
            }

            // Resolve expiry date by scanning all result rows for the first valid date
            $expDate = null;
            $expDateString = $results[0][$fields['expField']] ?? '';
            if (!Common::isDateValid($expDateString)) {
                foreach ($results as $rRow) {
                    if (!empty($rRow[$fields['expField']]) && Common::isDateValid($rRow[$fields['expField']])) {
                        $expDateString = $rRow[$fields['expField']];
                        break;
                    }
                }
            }
            if (Common::isDateValid($expDateString)) {
                $expDate = new DateTimeImmutable($expDateString);
            }

            if ($testKitNames[$kitIndex] !== '') {
                if ($expDate instanceof DateTimeInterface) {
                    if ($testedOn > $expDate) {
                        $difference = $testedOn->diff($expDate);
                        $daysExpired = (int) $difference->format('%a');
                        $failureReason[] = [
                            'warning' => "Test Kit {$kitIndex} (<strong>" . Pt_Commons_MiscUtility::escapeHtml($testKitNames[$kitIndex]) . '</strong>) expired ' . $daysExpired . ' day(s) before the test date ' . $testDate,
                            'correctiveAction' => $correctiveActions[5],
                        ];
                        $correctiveActionList[] = 5;
                        $testKitExpired[$kitIndex] = true;
                    } else {
                        $testKitExpired[$kitIndex] = false;
                    }
                } else {
                    $failureReason[] = [
                        'warning' => "Result not evaluated : Test kit {$kitIndex} expiry date is not reported with PT response.",
                        'correctiveAction' => $correctiveActions[6],
                    ];
                    $correctiveActionList[] = 6;
                    $shipment['is_excluded'] = 'yes';
                }

                if (isset($recommendedTestkits[$kitIndex]) && !empty($recommendedTestkits[$kitIndex])) {
                    $kitIdForCheck = $resolvedKitId;
                    if (!in_array($kitIdForCheck, $recommendedTestkits[$kitIndex])) {
                        $testKitRecommendedUsed[$kitIndex] = false;
                        // Vietnam: using a non-reference kit is normal (routes to peer-consensus),
                        // so it is not a participant-facing warning here.
                        if ($dtsSchemeType !== 'vietnam') {
                            $failureReason[] = [
                                'warning' => "Test {$kitIndex} used <strong>" . Pt_Commons_MiscUtility::escapeHtml($testKitNames[$kitIndex]) . '</strong>, which is not a country-approved test kit.',
                                'correctiveAction' => $correctiveActions[17],
                            ];
                        }
                    } else {
                        $testKitRecommendedUsed[$kitIndex] = true;
                    }
                }
            }
        }
        //checking if testkits were repeated
        // T.9 Test kit repeated for confirmatory or tiebreaker test (T1/T2/T3).
        $nonEmptyTestKits = array_filter($testKitNames, static function ($name) {
            return $name !== '';
        });
        if (empty($nonEmptyTestKits)) {
            $failureReason[] = [
                'warning' => 'No Test Kit reported. Result not evaluated',
                'correctiveAction' => $correctiveActions[7],
            ];
            $correctiveActionList[] = 7;
            $shipment['is_excluded'] = 'yes';
        } elseif (count($nonEmptyTestKits) === 3 && count(array_unique($nonEmptyTestKits)) === 1) {

            //Myanmar does not mind if all three test kits are same. Vietnam compares kit SETS
            //for peer-consensus, so a repeated kit is not a participant-facing warning.
            if ($dtsSchemeType != 'myanmar' && $dtsSchemeType !== 'vietnam') {
                //$testKitRepeatResult = 'Fail';
                $failureReason[] = [
                    'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml(reset($nonEmptyTestKits)) . '</strong> repeated for all three Test Kits',
                    'correctiveAction' => $correctiveActions[8],
                ];
                $correctiveActionList[] = 8;
            }
        } else {
            //Myanmar does not mind if test kits are repeated; Vietnam compares kit SETS for consensus.
            if ($dtsSchemeType != 'myanmar' && $dtsSchemeType !== 'vietnam') {
                foreach ([[1, 2], [2, 3], [1, 3]] as $pair) {
                    [$first, $second] = $pair;
                    if (
                        ($testKitNames[$first] ?? '') !== '' &&
                        ($testKitNames[$second] ?? '') !== '' &&
                        $testKitNames[$first] === $testKitNames[$second]
                    ) {
                        //$testKitRepeatResult = 'Fail';
                        $failureReason[] = [
                            'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml($testKitNames[$first]) . "</strong> repeated as Test Kit {$first} and Test Kit {$second}",
                            'correctiveAction' => $correctiveActions[9],
                        ];
                        $correctiveActionList[] = 9;
                    }
                }
            }
        }

        // checking if all LOT details were entered
        // T.3 Ensure test kit lot number is reported for all performed tests.
        foreach ($testKitMeta as $kitIndex => $fields) {
            if ($testKitNames[$kitIndex] !== '' && (!isset($results[0][$fields['lotField']]) || $results[0][$fields['lotField']] == '' || $results[0][$fields['lotField']] == null)) {
                if (isset($results[0][$fields['resultField']]) && $results[0][$fields['resultField']] != '' && $results[0][$fields['resultField']] != null) {
                    $lotResult = 'Fail';
                    $failureReason[] = [
                        'warning' => "Result not evaluated : Test Kit lot number {$kitIndex} is not reported.",
                        'correctiveAction' => $correctiveActions[10],
                    ];
                    $correctiveActionList[] = 10;
                    $shipment['is_excluded'] = 'yes';
                }
            }
        }

        foreach ($results as $result) {
            //if Sample is not mandatory, we will skip the evaluation
            if (0 == $result['mandatory']) {
                $this->db->update(
                    'response_result_dts',
                    ['calculated_score' => 'N.A.'],
                    [
                        $this->db->quoteInto('shipment_map_id = ?', $result['map_id']),
                        $this->db->quoteInto('sample_id = ?', $result['sample_id']),
                    ]
                );
                continue;
            }

            // Vietnam: diluted sample on a non-reference kit whose peer group failed the
            // consensus thresholds (computed up front in evaluate()). This only EXEMPTS a
            // participant that missed the weak positive — it is applied after algoVietnam has
            // ruled, so it can never demote a participant that detected the sample correctly.
            // NIHE rule rows 12-14 all describe a Non Reactive participant result; there is no
            // rule that withholds evaluation from a reactive one. See vietnamConsensusExclusions().
            $consensusExemptEligible = isset($vietnamConsensusExclusions[$result['map_id'] . ':' . $result['sample_id']]);
            $vietnamNotEvaluated = false;

            $reportedResultCode = $result['result_code'] ?? null;
            $reportedSyphilisResultCode = $result['syp_result_code'] ?? null;
            $reportedSyphilisResult = $result['syphilis_final'] ?? null;
            $expectedResultCode = $this->getResultCodeFromId($result['reference_result']);

            // Default per-iteration; only the non-control branch reassigns it from the algo dispatcher.
            $scorePercentageForAlgorithm = 0;

            // Default the result codes to '' here (before the control split) so control samples
            // — which skip the non-control branch below where these are normally derived — still
            // pass a string to the typed screening-consistency check. Without this, a reported
            // control sample on a screening panel passes null to isTestResultConsistentWithReported()
            // and throws a TypeError that aborts the whole shipment evaluation (status never reaches
            // 'evaluated', max_score stays NULL).
            $syphilisResult = $result1 = $result2 = $result3 = '';

            // Checking algorithm Pass/Fail only if it is NOT a control.
            if (0 == $result['control']) {
                $syphilisResult = $result1 = $result2 = $result3 = '';
                $repeatResult1 = $repeatResult2 = '';
                if ($syphilisEnabled === true) {
                    // getting syphilis result code : R, NR, I or -
                    $syphilisResult = $this->getResultCodeFromId($result['syphilis_result'] ?? '');
                }

                $repeatResult1 = $this->getResultCodeFromId($result['repeat_test_result_1'] ?? '');
                $repeatResult2 = $this->getResultCodeFromId($result['repeat_test_result_2'] ?? '');

                // getting results from test_result_1 and test_result_2 : R, NR, I or -
                $result1 = $this->getResultCodeFromId($result['test_result_1'] ?? '');
                $result2 = $this->getResultCodeFromId($result['test_result_2'] ?? '');

                if (!empty($attributes['algorithm']) && $attributes['algorithm'] != 'myanmarNationalDtsAlgo' && isset($config['dtsOptionalTest3']) && $config['dtsOptionalTest3'] == 'yes') {
                    $result3 = 'X';
                } else {
                    // getting $result2 from test_result_3 : R, NR, I or -
                    $result3 = $this->getResultCodeFromId($result['test_result_3'] ?? '');
                }

                //$algoString = "Wrongly reported in the pattern : <strong>" . $result1 . "</strong> <strong>" . $result2 . "</strong> <strong>" . $result3 . "</strong>";
                $scorePercentageForAlgorithm = 0; // Most countries do not give score for getting algorithm right

                $failureReason ??= [];
                $correctiveActionList ??= [];

                // derive RTRI context locally from $result
                $rtriEnabled ??= false; // keep existing flag if already set
                $didReportRTRI = (($result['dts_rtri_is_editable'] ?? '') === 'yes');
                $rtriReportedResult = $result['dts_rtri_reported_result'] ?? null;
                $rtriReferenceResult = $result['dts_rtri_reference_result'] ?? null;

                // line visibility used later
                $verificationLine = $result['dts_rtri_diagnosis_line'] ?? null;

                $correctiveActionList ??= [];

                $algo = $this->evaluateAlgorithm(
                    $attributes,
                    $dtsSchemeType,
                    $result,                // full sample row (for sample_label/RTRI fields)
                    $result1,
                    $result2,
                    $result3,
                    $reportedResultCode,
                    $expectedResultCode ?? null,
                    $noOfTestsInPanel,
                    $repeatResult1,
                    $repeatResult2,
                    $isScreening,
                    $isConfirmatory,
                    $rtriEnabled,
                    $syphilisEnabled,
                    $syphilisResult ?? null,
                    $reportedSyphilisResultCode ?? null,
                    $correctiveActions,
                    $possibleRecencyResults,
                    $requireTest3
                );

                $algoResult = $algo['algoResult'];

                // Vietnam peer-consensus exemption, applied only as a rescue: a participant
                // whose non-reference kit failed to detect the weak positive is withheld from
                // evaluation when its peer group never established a reactive consensus. A
                // participant that DID detect the sample keeps the verdict algoVietnam gave it.
                if (
                    $consensusExemptEligible
                    && $algoResult === 'Fail'
                    && $this->vietnamMissedWeakPositive($result1, $result2, $result3)
                ) {
                    $vietnamNotEvaluated = true;
                    $algoResult = 'Not Evaluated';
                    $algo['failureReason'] = [[
                        'warning' => Pt_Commons_MiscUtility::escapeHtml($result['sample_label'] ?? ''),
                        'correctiveAction' => 'Not evaluated: peer-group consensus not reached for the test kit used',
                    ]];
                    $algo['correctiveActionList'] = [];
                }

                // Track participant-level "any sample failed" so the overall verdict
                // reflects the worst sample, not just the last one. Used below for the
                // Vietnam scheme (qualitative: any Unacceptable → participant Fail).
                if ($algoResult === 'Fail') {
                    $anyAlgoFail = true;
                }
                // A sample with no final result gets "was not reported" below, and fails on
                // that. An algorithm warning for it would only repeat the same problem, so
                // the coded algorithm warnings are left out. Uncoded feedback, such as
                // Vietnam's, stays.
                if (trim((string) ($result['reported_result'] ?? '')) === '') {
                    $uncoded = array_values(array_filter($algo['failureReason'], static fn ($r) => !isset($r['code'])));
                    if (count($uncoded) !== count($algo['failureReason'])) {
                        $algo['failureReason'] = $uncoded;
                        $algo['correctiveActionList'] = [];
                    }
                }
                $scorePercentageForAlgorithm = $algo['scorePct'];            // 0 or 0.5 for Myanmar
                $sypAlgoResult = $algo['sypAlgoResult'];
                $rtriAlgoResult = $algo['rtriAlgoResult'];
                $failureReason = [...$failureReason, ...$algo['failureReason']];
                $correctiveActionList = [...$correctiveActionList, ...$algo['correctiveActionList']];
            } else {
                // CONTROLS
                // If there are two kits used for the participants then the control
                // needs to be tested with at least both kit.
                // If three then all three kits required and one then atleast one.

                foreach ($testKitMeta as $kitIndex => $fields) {
                    if ($testKitNames[$kitIndex] !== '') {
                        if (!isset($result[$fields['resultField']]) || $result[$fields['resultField']] == '') {
                            $controlTesKitFail = 'Fail';
                            $failureReason[] = [
                                'warning' => 'For the Control <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . "</strong>, Test Kit {$kitIndex} (<strong>" . Pt_Commons_MiscUtility::escapeHtml($testKitNames[$kitIndex]) . '</strong>) was not used',
                                'correctiveAction' => $correctiveActions[2],
                            ];
                            $correctiveActionList[] = 2;
                        }
                    }
                }

                // END OF CONTROLS
            }
            $algScore = $config['dtsAlgorithmScore'] ?? 0;
            // Ensure $scorePercentageForAlgorithm is always between 0 and 1 (as a fraction)
            if (isset($algScore) && !empty($algScore) && $algScore > 0) {
                $scorePercentageForAlgorithm = ($algScore > 1) ? ($algScore / 100) : $algScore;
            }
            // Matching reported and reference results
            $correctResponse = false;
            $scoreForSample = $result['sample_score'];
            $scoreForAlgorithm = 0;
            if ($scorePercentageForAlgorithm > 0 && $scorePercentageForAlgorithm < 1) {
                $scoreForAlgorithm = $scorePercentageForAlgorithm * $result['sample_score'];
                $scoreForSample = $result['sample_score'] - $scoreForAlgorithm;
            }

            // If final HIV result was not reported then the participant is failed
            if (!isset($result['reported_result']) || empty(trim($result['reported_result']))) {
                $mandatoryResult = 'Fail';
                $shipment['is_excluded'] = 'yes';
                $failureReason[] = [
                    'warning' => 'Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> was not reported. Result not evaluated.',
                    'correctiveAction' => $correctiveActions[4],
                ];
                $correctiveActionList[] = 4;
            } else {
                if ($controlTesKitFail != 'Fail') {

                    // Keeping this as always true so that even for the
                    // non-syphilis samples scores can be calculated
                    $correctSyphilisResponse = true;
                    if ($syphilisEnabled == true) {
                        if ($reportedSyphilisResult == $result['syphilis_reference_result']) {
                            $correctSyphilisResponse = ($sypAlgoResult != 'Fail') ? true : false;
                        } else {
                            $correctSyphilisResponse = false;
                            $failureReason[] = [
                                'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> - Reported Syphilis result does not match the expected result',
                                'correctiveAction' => 'Final interpretation not matching with the expected result. Please review the SOP and/or job aide to ensure test procedures are followed and interpretation of results are reported accurately.',
                            ];
                        }
                    }

                    // Keeping this as always true so that even for the
                    // non-RTRI samples scores can be calculated
                    $correctRTRIResponse = true;
                    if ($rtriEnabled && $didReportRTRI) {
                        if ($rtriReportedResult == $rtriReferenceResult) {
                            if ($rtriAlgoResult != 'Fail') {
                                $correctRTRIResponse = true;
                            } else {
                                $correctRTRIResponse = false;
                            }
                        } else {
                            $correctRTRIResponse = false;
                            $failureReason[] = [
                                'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> - Reported RTRI result does not match the expected result',
                                'correctiveAction' => 'Final interpretation not matching with the expected result. Please review the RTRI SOP and/or job aide to ensure test procedures are followed and  interpretation of results are reported accurately.',
                            ];
                        }
                    }

                    $assumedFinalHivResult = 0;
                    // Even if participants report HIV Diagnosis incorrectly, we will check if they reported
                    // correctly for RTRI Diagnosis. If they did, then we will pass them with a warning
                    if ($rtriEnabled && $didReportRTRI) {
                        if ($verificationLine == 'present') {
                            $assumedFinalHivResult = 4; // POSITIVE = 4 from r_possibleresult
                        }
                        if ($verificationLine == 'absent') {
                            $assumedFinalHivResult = 5; // NEGATIVE = 4 from r_possibleresult
                        }
                    }

                    // Screening: Check if test result is consistent with reported interpretation (global rule).
                    // Vietnam screening labs are tier-aware and intentionally report final = Inconclusive
                    // even with a Reactive test result — algoVietnam handles that. Skip the generic
                    // consistency rule for the Vietnam scheme so it doesn't double-flag.
                    $screeningConsistent = true;
                    if ($isScreening && $dtsSchemeType !== 'vietnam') {
                        $screeningConsistent = $this->isTestResultConsistentWithReported($result1, $reportedResultCode);
                        if (!$screeningConsistent) {
                            $failureReason[] = [
                                'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> - Test result inconsistent with reported interpretation (0 score)',
                                'correctiveAction' => $correctiveActions[3],
                            ];
                            $correctiveActionList[] = 3;
                        }
                    }

                    if ($dtsSchemeType === 'vietnam') {
                        // Vietnam (NIHE) is qualitative and tier-aware: algoVietnam already
                        // emitted the per-sample verdict + feedback text. A screening lab's
                        // correct response for a P sample is INC (not P), so the generic
                        // reference==reported comparison would mis-fire here — skip it.
                        if ($vietnamNotEvaluated) {
                            // Withheld from evaluation: contributes neither credit nor a failure.
                            $correctResponse = false;
                        } elseif ($algoResult !== 'Fail') {
                            $totalScore += $scoreForSample + $scoreForAlgorithm;
                            $correctResponse = true;
                        } else {
                            $correctResponse = false;
                        }
                    } elseif (!$screeningConsistent) {
                        // Screening: Test result inconsistent with reported → 0 score
                        $correctResponse = false;
                    } elseif ($result['reference_result'] == $result['reported_result']) {
                        if ($correctRTRIResponse && $correctSyphilisResponse && $algoResult != 'Fail') {
                            $totalScore += ($scoreForSample + $scoreForAlgorithm);
                            $correctResponse = true;
                        } elseif ($correctRTRIResponse && $correctSyphilisResponse && ($scorePercentageForAlgorithm > 0 && $algoResult == 'Fail')) {
                            $totalScore += $scoreForSample;
                            $correctResponse = false;
                        } else {
                            // $totalScore remains the same	if algoResult == fail and there is no allocated score for algo
                            $correctResponse = false;
                        }
                    } elseif ($result['reference_result'] == $assumedFinalHivResult) {
                        if ($correctRTRIResponse && $correctSyphilisResponse && $algoResult != 'Fail') {
                            $totalScore += $scoreForSample + $scoreForAlgorithm;
                            $correctResponse = true;
                            $failureReason[] = [
                                'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> - Reported HIV result does not match the expected result. Passed with warning.',
                                'correctiveAction' => $correctiveActions[3],
                            ];
                        } elseif ($correctRTRIResponse && $correctSyphilisResponse && ($scorePercentageForAlgorithm > 0 && $algoResult == 'Fail')) {
                            $totalScore += $scoreForSample;
                            $correctResponse = false;
                        } else {
                            // $totalScore remains the same	if algoResult == fail and there is no allocated score for algo
                            $correctResponse = false;
                        }
                    } elseif (
                        $dtsSchemeType === 'myanmar' &&
                        (($expectedResultCode === 'P' && $reportedResultCode === 'R')
                            || ($expectedResultCode === 'R' && $reportedResultCode === 'P'))
                    ) {
                        // Myanmar REACTIVE/POSITIVE mix-up on the final interpretation: confirmation
                        // panels expect POSITIVE and the lab reports REACTIVE; screening panels expect
                        // REACTIVE and the lab reports POSITIVE. The final interpretation is still
                        // wrong, so the sample stays a Fail, but NHL asked for half the sample score
                        // as partial credit.
                        //
                        // Flat 50% of sample_score, deliberately ignoring the algorithm share:
                        // on confirmation algoMyanmar can never pass here (it requires reported == P
                        // for a P sample), and on screening the algorithm check is skipped and always
                        // passes — so folding that share in either way would not yield the 50% asked
                        // for. Anything else wrong falls through and scores 0.
                        //
                        // R/P only, deliberately: NONREACTIVE-for-NEGATIVE is the same shape of
                        // mix-up, but NHL reviewed Panel 42 Confirmation and did NOT ask for credit
                        // on it (lab 584 scored 0 on those samples and was not on their list), so it
                        // stays a 0 until they say otherwise.
                        $totalScore += $result['sample_score'] / 2;
                        $correctResponse = false;
                        $failureReason[] = [
                            'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> - Reported ' . $reportedResultCode . ' for a sample expected as ' . $expectedResultCode . ' (half score awarded)',
                            'correctiveAction' => $correctiveActions[3],
                        ];
                        $correctiveActionList[] = 3;
                    } else {
                        if ($result['sample_score'] > 0) {

                            // In some countries, they allow partial score for algorithms
                            // So even if the participant got the final result wrong,
                            // they still get some points for the Algorithm.
                            //
                            // Myanmar Screening is the exception: there is no algorithm to get
                            // right (evaluateAlgorithm short-circuits screening to an automatic
                            // 'Pass'), so this share is unearned — it handed a flatly wrong final
                            // result half the sample score. NHL asked that a wrong screening result
                            // score 0, so the whole sample rides on the reported result alone.
                            $unearnedScreeningAlgoCredit = ($isScreening && $dtsSchemeType === 'myanmar');
                            if ($dtsSchemeType != 'drc' && $algoResult != 'Fail' && !$unearnedScreeningAlgoCredit) {
                                $totalScore += $scoreForAlgorithm;
                            }

                            $failureReason[] = [
                                'warning' => '<strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . '</strong> - Reported HIV result does not match the expected result',
                                'correctiveAction' => $correctiveActions[3],
                            ];
                            $correctiveActionList[] = 3;
                        }
                        $correctResponse = false;
                    }
                } else {
                    $correctResponse = false;
                }
            }

            // Calculating the max score -- will be used in calculations later
            // A sample withheld from evaluation is out of the denominator too.
            if (!$vietnamNotEvaluated) {
                $maxScore += $scoreForSample + $scoreForAlgorithm;
            }

            // Vietnam (NIHE) is qualitative — INC for a P sample on a screening lab is
            // the correct response, so the generic reference==reported test is wrong here.
            // Trust algoVietnam's verdict instead.
            if ($vietnamNotEvaluated) {
                $interpretationResult = 'Not Evaluated';
            } else {
                $interpretationResult = ($dtsSchemeType === 'vietnam')
                    ? (($algoResult !== 'Fail') ? 'Pass' : 'Fail')
                    : (($result['reference_result'] == $result['reported_result']) ? 'Pass' : 'Fail');
            }

            foreach ($testKitMeta as $kitIndex => $fields) {
                $kitResultValue = $result[$fields['resultField']] ?? null;
                if (isset($kitResultValue) && !empty($kitResultValue) && trim((string) $kitResultValue) != false && trim((string) $kitResultValue) != '24') {
                    //T.1 Ensure test kit name is reported for all performed tests.
                    if ($testKitNames[$kitIndex] === '') {
                        $failureReason[] = [
                            'warning' => "Result not evaluated : name of Test kit {$kitIndex} not reported.",
                            'correctiveAction' => $correctiveActions[7],
                        ];
                        $correctiveActionList[] = 7;
                        $shipment['is_excluded'] = 'yes';
                    }
                    //T.5 Ensure expiry date information is submitted for all performed tests.
                    //T.15 Testing performed with a test kit that is not recommended by MOH
                    // Vietnam: a non-reference (non-recommended) kit is normal — it routes the
                    // sample to peer-consensus, not an automatic fail — so this per-position
                    // penalty must not clobber the algoVietnam verdict.
                    if (
                        $dtsSchemeType !== 'vietnam' && (
                            (isset($testKitExpired[$kitIndex]) && $testKitExpired[$kitIndex]) ||
                            (isset($testKitRecommendedUsed[$kitIndex]) && $testKitRecommendedUsed[$kitIndex] === false)
                        )
                    ) {
                        $testKitExpiryResult = 'Fail';

                        // Myanmar special handling for expired/non-recommended Test Kit 2 or 3:
                        // If Test Kit 1 is valid (not expired), only penalize samples that
                        // actually used the problematic kit, instead of zeroing all scores
                        $applyMyanmarSampleOnlyPenalty = (
                            $dtsSchemeType === 'myanmar' &&
                            $kitIndex > 1 &&
                            !($testKitExpired[1] ?? false)
                        );

                        if ($applyMyanmarSampleOnlyPenalty) {
                            // Only subtract this sample's score contribution (if it was added)
                            if ($correctResponse) {
                                $totalScore -= ($scoreForSample + $scoreForAlgorithm);
                            }
                            // Add failure reason for this specific sample (use same corrective action as blanket fail)
                            $failureReason[] = [
                                'warning' => 'Sample <strong>' . Pt_Commons_MiscUtility::escapeHtml($result['sample_label']) . "</strong> failed: used expired/non-recommended Test Kit {$kitIndex} (<strong>" . Pt_Commons_MiscUtility::escapeHtml($testKitNames[$kitIndex]) . '</strong>).',
                                'correctiveAction' => $correctiveActions[5],
                            ];
                            $correctiveActionList[] = 5;
                        } else {
                            // Original behavior: zero everything
                            $totalScore = 0;
                        }

                        $correctResponse = false;
                        $algoResult = 'Fail';
                        $interpretationResult = 'Fail';
                    }
                }
            }

            $this->db->update(
                'response_result_dts',
                [
                    // Vietnam is qualitative: algoVietnam already encodes full correctness
                    // (tier, sample type, accepted Indeterminate/Inconclusive finals that do NOT
                    // equal the reference), so its verdict IS the score. Other schemes keep the
                    // generic "reference == reported" interpretation match.
                    'calculated_score' => $vietnamNotEvaluated
                        ? 'Not Evaluated'
                        : (($dtsSchemeType === 'vietnam')
                            ? ($algoResult === 'Fail' ? 'Fail' : 'Pass')
                            : (($correctResponse && $algoResult != 'Fail' && $mandatoryResult != 'Fail' && $result['reference_result'] == $result['reported_result']) ? 'Pass' : 'Fail')),
                    'algorithm_result' => $algoResult,
                    'interpretation_result' => $interpretationResult,
                ],
                [
                    $this->db->quoteInto('shipment_map_id = ?', $result['map_id']),
                    $this->db->quoteInto('sample_id = ?', $result['sample_id']),
                ]
            );
        }

        $configuredDocScore = (isset($config['documentationScore']) && (int) $config['documentationScore'] > 0) ? $config['documentationScore'] : 0;

        // Response Score
        if ($maxScore == 0 || $totalScore == 0) {
            $responseScore = 0;
        } else {
            $responseScore = round(($totalScore / $maxScore) * 100 * (100 - $configuredDocScore) / 100, 2);
        }

        if (empty($attributes['algorithm']) || strtolower($attributes['algorithm']) == 'not-reported') {
            $failureReason[] = [
                'warning' => 'Result not evaluated. Testing algorithm not reported.',
                'correctiveAction' => $correctiveActions[2],
            ];
            $correctiveActionList[] = 2;
            $shipment['is_excluded'] = 'yes';
        }
        //}

        //Let us now calculate documentation score
        $documentationScore = 0;
        if (isset($shipmentAttributes['sampleType']) && $shipmentAttributes['sampleType'] == 'dried') {
            // for Dried Samples, we will have 2 documentation checks for rehydration - Rehydration Date and Date Diff between Rehydration and Testing
            $totalDocumentationItems = 5;
        } else {
            // for Non Dried Samples, we will NOT have rehydration documentation scores
            // there are 2 conditions for rehydration so 5 - 2 = 3
            $totalDocumentationItems = 3;
        }

        // Myanmar does not have Supervisor scoring so it has one less documentation item
        if ($dtsSchemeType == 'myanmar' || $attributes['algorithm'] == 'myanmarNationalDtsAlgo') {
            $totalDocumentationItems -= 1;
        }

        if ($dtsSchemeType == 'malawi' || $attributes['algorithm'] == 'malawiNationalDtsAlgo') {
            // For Malawi we have 3 more documentation items to consider - Sample Condition, Stop Watch and Room Temp
            $totalDocumentationItems += 3;
        }
        $docScore = $config['documentationScore'] ?? 0;
        $documentationScorePerItem = ($docScore > 0) ? round($docScore / $totalDocumentationItems, 2) : 0;
        // D.1
        if (isset($results[0]['shipment_receipt_date']) && !empty($results[0]['shipment_receipt_date'])) {
            $documentationScore += $documentationScorePerItem;
        } elseif ($dtsSchemeType !== 'vietnam') {
            // Vietnam is qualitative; documentation warnings aren't part of the NIHE report.
            $failureReason[] = [
                'warning' => 'Shipment Receipt Date not provided',
                'correctiveAction' => $correctiveActions[16],
            ];
            $correctiveActionList[] = 16;
        }
        //D.3
        if (isset($shipmentAttributes['sampleType']) && $shipmentAttributes['sampleType'] == 'dried') {
            // Only for Dried Samples we will check Sample Rehydration
            if (self::isRehydrationDateValid($attributes['sample_rehydration_date'] ?? null, $results[0]['shipment_receipt_date'] ?? null)) {
                $documentationScore += $documentationScorePerItem;
            } elseif (Common::isDateValid($attributes['sample_rehydration_date'] ?? null)) {
                $failureReason[] = [
                    'warning' => 'Rehydration date is before the panel receipt date',
                    'correctiveAction' => $correctiveActions[22] ?? '',
                ];
                $correctiveActionList[] = 22;
            } else {
                $failureReason[] = [
                    'warning' => 'Missing reporting rehydration date for DTS Panel',
                    'correctiveAction' => $correctiveActions[12],
                ];
                $correctiveActionList[] = 12;
            }
        }

        //D.5
        if (isset($results[0]['shipment_test_date']) && trim($results[0]['shipment_test_date']) != '') {
            $documentationScore += $documentationScorePerItem;
        } else {
            $failureReason[] = [
                'warning' => 'Shipment test date not provided',
                'correctiveAction' => $correctiveActions[13],
            ];
            $correctiveActionList[] = 13;
        }
        //D.7
        if (isset($shipmentAttributes['sampleType']) && $shipmentAttributes['sampleType'] == 'dried') {

            // Only for Dried samples we will do this check
            if (!self::isTestedWithinRehydrationWindow(
                $attributes['sample_rehydration_date'] ?? null,
                $results[0]['shipment_test_date'] ?? null,
                $config['sampleRehydrateDays'] ?? 0
            )) {
                $failureReason[] = [
                    'warning' => 'Testing not done within specified time of rehydration as per SOP.',
                    'correctiveAction' => $correctiveActions[14],
                ];
                $correctiveActionList[] = 14;
            } else {
                $documentationScore += $documentationScorePerItem;
            }
        }

        //D.8
        // Myanmar and Vietnam don't include Supervisor Approval in documentation scoring
        // (Myanmar: explicit ask; Vietnam: qualitative report — no doc score at all).
        if ($dtsSchemeType != 'myanmar' && $dtsSchemeType != 'vietnam' && $attributes['algorithm'] != 'myanmarNationalDtsAlgo') {
            if (isset($results[0]['supervisor_approval']) && strtolower($results[0]['supervisor_approval']) == 'yes' && trim($results[0]['participant_supervisor']) != '') {
                $documentationScore += $documentationScorePerItem;
            } else {
                $failureReason[] = [
                    'warning' => 'Supervisor approval absent',
                    'correctiveAction' => $correctiveActions[11],
                ];
                $correctiveActionList[] = 11;
            }
        }

        if ($dtsSchemeType == 'malawi' || $attributes['algorithm'] == 'malawiNationalDtsAlgo') {
            if (!empty($attributes['condition_pt_samples'])) {
                $documentationScore += $documentationScorePerItem;
            } else {
                $failureReason[] = [
                    'warning' => 'Condition of PT Samples not reported',
                    'correctiveAction' => $correctiveActions[18],
                ];
                $correctiveActionList[] = 18;
            }
            if (!empty($attributes['room_temperature'])) {
                $documentationScore += $documentationScorePerItem;
            } else {
                $failureReason[] = [
                    'warning' => 'Room Temperature not reported',
                    'correctiveAction' => $correctiveActions[20] ?? '',
                ];
                $correctiveActionList[] = 20;
            }
            if (!empty($attributes['stop_watch'])) {
                $documentationScore += $documentationScorePerItem;
            } else {
                $failureReason[] = [
                    'warning' => 'Stop Watch Availability not reported',
                    'correctiveAction' => $correctiveActions[21] ?? '',
                ];
                $correctiveActionList[] = 21;
            }
        }

        $documentationScore = round($documentationScore);
        $grandTotal = $responseScore + $documentationScore;
        $passPercentage = $config['passPercentage'] ?? 100;
        if ($dtsSchemeType === 'vietnam') {
            // Vietnam is qualitative (Acceptable/Unacceptable per sample) — no numeric score
            // threshold, so it never fails a participant on a percentage.
            $scoreResult = 'Pass';
        } elseif ($grandTotal < $passPercentage) {
            $scoreResult = 'Fail';
            $failureReason[] = [
                'warning' => 'Participant did not meet the score criteria (Participant Score is <strong>' . round($grandTotal) . '</strong> and Required Score is <strong>' . round($passPercentage) . '</strong>)',
                'correctiveAction' => $correctiveActions[15],
            ];
            $correctiveActionList[] = 15;
        } else {
            $scoreResult = 'Pass';
        }

        // if we are excluding this result, then let us not give pass/fail
        if ($shipment['is_excluded'] == 'yes' || $shipment['is_pt_test_not_performed'] == 'yes') {
            $shipment['is_excluded'] = 'yes';
            $shipment['is_followup'] = 'yes';
            $shipmentResultEntry['shipment_score'] = $responseScore = 0;
            $shipmentResultEntry['documentation_score'] = 0;
            $shipmentResultEntry['display_result'] = '';
            // Vietnam: the per-sample 'Not Evaluated' verdict + specific data note already
            // explain exclusion; skip the generic participant-level marker to keep the report clean.
            if ($dtsSchemeType !== 'vietnam') {
                $failureReason[] = [
                    'warning' => 'Excluded from Evaluation',
                    'correctiveAction' => '',
                ];
            }
            $finalResult = 3;
            $shipmentResultEntry['failure_reason'] = JsonUtility::encodeUtf8Json($failureReason);
        } else {
            $shipment['is_excluded'] = 'no';

            // For Vietnam (qualitative, per-sample Acceptable/Unacceptable), any one
            // Unacceptable sample makes the participant Fail overall. For other schemes,
            // preserve the legacy behavior of looking at the last-iteration $algoResult.
            $participantAlgoFail = ($dtsSchemeType === 'vietnam') ? $anyAlgoFail : ($algoResult == 'Fail');

            // if any of the results have failed, then the final result is fail
            if ($participantAlgoFail || $scoreResult == 'Fail' || $lastDateResult == 'Fail' || $mandatoryResult == 'Fail' || $lotResult == 'Fail' || $testKitExpiryResult == 'Fail') {
                $finalResult = 2;
                $shipmentResultEntry['is_followup'] = 'yes';
                $shipment['is_followup'] = 'yes';
            } else {
                $shipment['is_excluded'] = 'no';
                $shipment['is_followup'] = 'no';
                $finalResult = 1;
            }
            $shipmentResultEntry['shipment_score'] = $responseScore;
            $shipmentResultEntry['documentation_score'] = $documentationScore;
            $scoreHolderEntry[$shipment['map_id']] = $responseScore + $documentationScore;

            $shipmentResultEntry['display_result'] = $finalResultArray[$finalResult];
            $shipmentResultEntry['failure_reason'] = JsonUtility::encodeUtf8Json($failureReason);
            //$shipmentResultEntry['corrective_actions'] = implode(",",$correctiveActionList);
        }

        $shipmentResultEntry['max_score'] = $maxScore;
        $shipmentResultEntry['final_result'] = $finalResult;
        // A kept manual override keeps the admin's result over the exclusions evaluation
        // found in the response: a missing kit expiry date, kit name or lot number, an
        // unreported sample, or no algorithm. A late response stays excluded, as in every
        // scheme. Not-tested responses never get here.
        $keepOverride = self::keepsOverride($shipment);
        if ($keepOverride) {
            // It keeps the admin's scores, final result and exclusion. It leaves the
            // stored failure_reason and corrective actions as they are, so the findings
            // the admin kept ticked stay, with their reason codes.
            $sql = $this->db->select()->from('shipment_participant_map')->where('map_id = ?', $shipment['map_id']);
            $shipmentOverall = $this->db->fetchRow($sql);
            if (!empty($shipmentOverall)) {
                if (!isset($shipmentOverall['final_result']) || $shipmentOverall['final_result'] == '') {
                    $shipmentOverall['final_result'] = 2;
                }
                $shipment['is_excluded'] = $shipmentOverall['is_excluded'];
                $shipment['is_followup'] = $shipmentOverall['is_followup'];
                $shipmentResultEntry['shipment_score'] = $shipmentOverall['shipment_score'];
                $shipmentResultEntry['documentation_score'] = $shipmentOverall['documentation_score'];
                $shipmentResultEntry['final_result'] = $shipmentOverall['final_result'];
                $shipmentResultEntry['display_result'] = $finalResultArray[$shipmentOverall['final_result']] ?? '';
                $shipmentResultEntry['failure_reason'] = $shipmentOverall['failure_reason'];
                // The shipment average counts the lab with the scores the admin saved.
                // A saved Excluded or Not Evaluated result leaves it out.
                unset($scoreHolderEntry[$shipment['map_id']]);
                if (in_array((int) $shipmentOverall['final_result'], [1, 2], true) && $shipmentOverall['is_excluded'] !== 'yes') {
                    $scoreHolderEntry[$shipment['map_id']] = (float) $shipmentOverall['shipment_score'] + (float) $shipmentOverall['documentation_score'];
                }
                $this->db->update(
                    'shipment_participant_map',
                    [
                        'shipment_score' => $shipmentOverall['shipment_score'],
                        'documentation_score' => $shipmentOverall['documentation_score'],
                        'final_result' => $shipmentOverall['final_result'],
                    ],
                    $mapWhere
                );
            }
        } elseif ($shipment['is_excluded'] == 'yes' || $shipment['is_pt_test_not_performed'] == 'yes') {
            // let us update the total score in DB
            $excludedUpdateData = [
                'shipment_score' => 0,
                'documentation_score' => 0,
                'final_result' => 3,
                'is_followup' => 'yes',
                'is_excluded' => 'yes',
                'failure_reason' => JsonUtility::encodeUtf8Json($failureReason),
                'is_response_late' => $shipment['is_response_late'],
            ];
            if ($shipment['is_response_late'] == 'yes') {
                Application_Service_Evaluation::saveLateStatus($this->db, $shipment);
            }
            $this->db->update(
                'shipment_participant_map',
                $excludedUpdateData,
                $mapWhere
            );
        } else {
            // let us update the total score in DB
            $normalUpdateData = [
                'shipment_score' => $responseScore,
                'documentation_score' => $documentationScore,
                'final_result' => $finalResult,
                'is_followup' => $shipment['is_followup'],
                'is_excluded' => $shipment['is_excluded'],
                'failure_reason' => JsonUtility::encodeUtf8Json($failureReason),
                'is_response_late' => $shipment['is_response_late'],
            ];
            if ($shipment['is_response_late'] == 'yes') {
                Application_Service_Evaluation::saveLateStatus($this->db, $shipment);
            }
            $this->db->update(
                'shipment_participant_map',
                $normalUpdateData,
                $mapWhere
            );
        }

        $this->saveCorrectiveActions($shipment, $correctiveActionList);

        $shipmentResultEntry = array_merge($shipment, $shipmentResultEntry);

        return [
            'shouldSkip' => false,
            'shipmentResultEntry' => $shipmentResultEntry,
            'scoreHolderEntry' => $scoreHolderEntry,
            'maxScore' => $maxScore,
        ];
    }

    /**
     * How DTS treats a response's timing: whether it came after the deadline, and
     * whether it is accepted anyway, by the open response window or by an admin's
     * approval of the late submission. A late submission that an admin has not
     * approved counts as after the deadline, even once the deadline is extended, and
     * nothing accepts it.
     *
     * @return array{0: bool, 1: bool} [after the deadline, accepted by the response window]
     */
    private static function lateDecision(array $shipment): array
    {
        $unapproved = Application_Service_Evaluation::isUnapprovedLateSubmission($shipment);
        $afterDeadline = $unapproved
            || Pt_Commons_DateUtility::submittedAfterDeadline($shipment['shipment_test_report_date'] ?? null, $shipment['response_deadline'] ?? null);
        // An open window, or an admin's approval of the late submission, accepts it.
        $windowAccepts = !$unapproved
            && (($shipment['response_switch'] ?? '') === 'on' || Application_Service_Evaluation::isApprovedLateSubmission($shipment));

        return [$afterDeadline, $windowAccepts];
    }

    /**
     * Applies lateDecision() to a response: a response after the deadline gets the
     * late warning and corrective action and is excluded, unless the open response
     * window accepts it. Returns the deadline result, 'Fail' or ''.
     */
    private static function applyLateDecision(array &$shipment, array &$failureReason, array &$correctiveActionList, string $lateCorrectiveAction): string
    {
        [$afterDeadline, $windowAccepts] = self::lateDecision($shipment);
        $lastDateResult = '';
        // Response was submitted after the last response date.
        if ($afterDeadline) {
            $lastDateResult = 'Fail';
            $failureReason[] = [
                'warning' => 'Response was submitted after the last response date.',
                'correctiveAction' => $lateCorrectiveAction,
            ];
            $correctiveActionList[] = 1;
            $shipment['is_excluded'] = 'yes';
            $shipment['is_response_late'] = 'yes';
        } else {
            $shipment['is_response_late'] = 'no';
        }
        if ($windowAccepts) {
            $lastDateResult = '';
            $shipment['is_response_late'] = 'no';
            $shipment['is_excluded'] = 'no';
        }

        return $lastDateResult;
    }

    /** Deletes every corrective action of a response. */
    private function clearCorrectiveActions(int|string $mapId): void
    {
        $this->db->delete('dts_shipment_corrective_action_map', $this->db->quoteInto('shipment_map_id = ?', $mapId));
    }

    /**
     * Whether evaluation keeps a response's manual override. A late or not-tested
     * response is evaluated as one, whatever the override.
     */
    private static function keepsOverride(array $shipment): bool
    {
        return ($shipment['manual_override'] ?? '') === 'yes'
            && ($shipment['is_response_late'] ?? '') !== 'yes'
            && ($shipment['is_pt_test_not_performed'] ?? '') !== 'yes';
    }

    /**
     * Replaces a response's corrective actions with the ones this evaluation found.
     * An excluded, late or not-tested response gets none. A kept manual override
     * keeps the corrective actions saved with it: a passing override removed them,
     * and re-evaluating must not bring them back.
     */
    private function saveCorrectiveActions(array $shipment, array $correctiveActionList): void
    {
        if (self::keepsOverride($shipment)) {
            return;
        }
        $this->clearCorrectiveActions($shipment['map_id']);
        if ($shipment['is_excluded'] == 'yes' || $shipment['is_pt_test_not_performed'] == 'yes') {
            return;
        }
        foreach (array_unique($correctiveActionList) as $ca) {
            $this->db->insert('dts_shipment_corrective_action_map', ['shipment_map_id' => $shipment['map_id'], 'corrective_action_id' => $ca]);
        }
    }

    /**
     * Whether a rehydration date was reported and is possible: a panel can only be
     * rehydrated after it was received. A missing receipt date loses its own
     * documentation point, so it does not also cost this one.
     */
    public static function isRehydrationDateValid(?string $rehydrationDate, ?string $receiptDate): bool
    {
        if (!Common::isDateValid($rehydrationDate)) {
            return false;
        }
        if (!Common::isDateValid($receiptDate)) {
            return true;
        }
        return new DateTimeImmutable($rehydrationDate) >= new DateTimeImmutable($receiptDate);
    }

    /**
     * Whether a dried panel was tested within the rehydration window: sampleRehydrateDays
     * to sampleRehydrateDays + 1 calendar days after rehydration (1 = "testing after 1 day
     * only", so the day after or the day after that). The evaluator scores this
     * documentation item and the participant reports print it, so both call this rather
     * than each working the window out on its own.
     */
    public static function isTestedWithinRehydrationWindow(?string $rehydrationDate, ?string $testDate, $rehydrateDays): bool
    {
        if (!Common::isDateValid($rehydrationDate) || !Common::isDateValid($testDate)) {
            return false;
        }
        $interval = (new DateTimeImmutable($rehydrationDate))->diff(new DateTimeImmutable($testDate));
        if ($interval->invert) {
            // tested before the panel was rehydrated
            return false;
        }
        $minDays = (int) $rehydrateDays;
        return $interval->days >= $minDays && $interval->days <= $minDays + 1;
    }

    public function getDtsSamples($sId, $pId = null)
    {
        $sql = $this->db->select()->from(['ref' => 'reference_result_dts'])
            ->join(['s' => 'shipment'], 's.shipment_id=ref.shipment_id')
            ->join(['sp' => 'shipment_participant_map'], 's.shipment_id=sp.shipment_id')
            ->joinLeft(['res' => 'response_result_dts'], 'res.shipment_map_id = sp.map_id and res.sample_id = ref.sample_id', [
                'test_kit_name_1',
                'lot_no_1',
                'qc_done_1',
                'repeat_qc_done_1',
                'qc_date_1',
                'repeat_qc_date_1',
                'qc_done_2',
                'repeat_qc_done_2',
                'qc_date_2',
                'repeat_qc_date_2',
                'qc_done_3',
                'repeat_qc_done_3',
                'qc_date_3',
                'repeat_qc_date_3',
                'exp_date_1',
                'test_result_1',
                'syphilis_result',
                'test_kit_name_2',
                'lot_no_2',
                'exp_date_2',
                'test_result_2',
                'test_kit_name_3',
                'lot_no_3',
                'exp_date_3',
                'test_result_3',
                'repeat_test_kit_name_1',
                'repeat_test_kit_name_2',
                'repeat_test_kit_name_3',
                'repeat_lot_no_1',
                'repeat_lot_no_2',
                'repeat_lot_no_3',
                'repeat_exp_date_1',
                'repeat_exp_date_2',
                'repeat_exp_date_3',
                'repeat_test_result_1',
                'repeat_test_result_2',
                'repeat_test_result_3',
                'reported_result',
                'lab_comment',
                'syphilis_final',
                'dts_rtri_control_line',
                'dts_rtri_diagnosis_line',
                'dts_rtri_longterm_line',
                'dts_rtri_reported_result',
                'dts_rtri_is_editable',
                'kit_additional_info',
            ])
            ->joinLeft(['rp' => 'r_possibleresult'], 'rp.id = res.reported_result', ['result_code'])
            ->joinLeft(['srp' => 'r_possibleresult'], 'srp.id = res.syphilis_final', ['syp_result_code' => 'result_code'])
            ->joinLeft(['rtri_rp' => 'r_possibleresult'], 'rtri_rp.id = res.dts_rtri_reported_result', ['rtri_result_code' => 'result_code'])
            ->where('sp.shipment_id = ? ', $sId);
        if (!empty($pId)) {
            $sql = $sql->where('sp.participant_id = ? ', $pId);
        }

        return $this->db->fetchAll($sql);
    }

    /**
     * The verdicts the last evaluation gave each sample of one participant's response,
     * keyed by sample_id. Empty until the response is evaluated. For the admin view
     * only: a participant must not see per-sample verdicts while the round is open.
     *
     * @return array<int|string, array{score: ?string, algorithm: ?string}>
     */
    public function getSampleVerdicts($sId, $pId): array
    {
        $rows = $this->db->fetchAll(
            $this->db->select()
                ->from(['res' => 'response_result_dts'], ['sample_id', 'calculated_score', 'algorithm_result'])
                ->join(['sp' => 'shipment_participant_map'], 'sp.map_id = res.shipment_map_id', [])
                ->where('sp.shipment_id = ?', $sId)
                ->where('sp.participant_id = ?', $pId)
                ->where('res.calculated_score IS NOT NULL')
        );
        $verdicts = [];
        foreach ($rows as $row) {
            $verdicts[$row['sample_id']] = [
                'score' => $row['calculated_score'],
                'algorithm' => $row['algorithm_result'],
            ];
        }
        return $verdicts;
    }

    /**
     * Whether the participant changed the response after the shipment was last
     * evaluated, so the stored verdicts may no longer match the answers. Same rule as
     * the "responses changed since evaluation" check in Application_Service_Evaluation.
     */
    public function responseChangedSinceEvaluation($sId, $pId): bool
    {
        return (bool) $this->db->fetchOne(
            $this->db->select()
                ->from(['sp' => 'shipment_participant_map'], [new Zend_Db_Expr('1')])
                ->join(['s' => 'shipment'], 's.shipment_id = sp.shipment_id', [])
                ->where('sp.shipment_id = ?', $sId)
                ->where('sp.participant_id = ?', $pId)
                ->where('s.evaluated_at IS NOT NULL')
                ->where('(sp.updated_on_user > s.evaluated_at OR sp.created_on_user > s.evaluated_at)')
        );
    }

    public function getRecommededDtsTestkits($testMode = 'dts', $testNumber = null, $nonDts = false)
    {
        $sql = $this->db->select()->from(['dts_recommended_testkits']);

        if ($testNumber != null && (int) $testNumber > 0 && (int) $testNumber <= 3) {
            $sql = $sql->where('test_no = ?', (int) $testNumber);
        }

        if ($testMode != null) {
            $sql = $sql->where('dts_test_mode = ?', $testMode);
        }

        $stmt = $this->db->fetchAll($sql);
        $retval = [];
        foreach ($stmt as $t) {
            if ($nonDts) {
                $retval[] = $t['testkit'];
            } else {
                $retval[$t['test_no']][] = $t['testkit'];
            }
        }
        return $retval;
    }

    /** Map r_possibleresult.id => result_code for every 'dts' result (TEST + FINAL). */
    private function getDtsResultCodeMap(): array
    {
        $rows = $this->db->fetchAll(
            $this->db->select()->from('r_possibleresult', ['id', 'result_code'])->where('scheme_id = ?', 'dts')
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['id']] = (string) $row['result_code'];
        }
        return $map;
    }

    /**
     * Vietnam (NIHE) diluted-sample peer-consensus exclusions.
     *
     * For a diluted, positive-reference sample reported on a NON-reference test kit, NIHE
     * evaluates the participant against the peer group of labs using that same kit — but only
     * if the group is large enough (>= MIN_PEER_LABS) and shows consensus reactivity
     * (>= MIN_REACTIVE_PCT of the group reactive). Otherwise the sample is "Not Evaluated"
     * (NIHE EQA_HIV_Rule rows 13 and 14: consensus non-reactive, or fewer than 10 peer labs).
     * Samples that PASS consensus need no special handling: they flow through the normal
     * diluted path (reference = P), which algoVietnam already scores correctly.
     *
     * Membership here only makes a sample ELIGIBLE for the exemption. The caller applies it
     * after algoVietnam has ruled, and only to a participant that missed the weak positive —
     * every NIHE rule row in this area (11-14) describes a Non Reactive participant result, so
     * a participant that detected the sample must keep its Acceptable verdict.
     *
     * Reactive is test-level: a lab counts as reactive if ANY of its tests is R or WR.
     * Peer group = primary kit (test_kit_name_1). Reference kit = primary kit present in the
     * approved dts_recommended_testkits set. Tunable constants below.
     *
     * @param array $dataset             All sample rows for the shipment (every participant).
     * @param array $recommendedTestkits getRecommededDtsTestkits() output [test_no => [ids]].
     * @param array $codeMap             r_possibleresult.id => result_code (see getDtsResultCodeMap).
     * @return array<string,true>        Set keyed "mapId:sampleId" of samples to mark Not Evaluated.
     */
    private function vietnamConsensusExclusions(array $dataset, array $recommendedTestkits, array $codeMap): array
    {
        $MIN_PEER_LABS    = 10;
        $MIN_REACTIVE_PCT = 80.0;

        $referenceKits = [];
        foreach ($recommendedTestkits as $kits) {
            foreach ((array) $kits as $k) {
                $referenceKits[(string) $k] = true;
            }
        }

        // Group non-reference-kit diluted+positive rows by (sample, primary kit).
        $groups = [];
        foreach ($dataset as $r) {
            $diluted = in_array(strtolower(trim((string) ($r['is_sample_diluted'] ?? ''))), ['yes', '1', 'true'], true);
            if (!$diluted) {
                continue;
            }
            if (strtoupper((string) ($codeMap[(string) ($r['reference_result'] ?? '')] ?? '')) !== 'P') {
                continue; // consensus only applies to diluted positive (weak-positive) samples
            }
            $primaryKit = (string) ($r['test_kit_name_1'] ?? '');
            if ($primaryKit === '' || isset($referenceKits[$primaryKit])) {
                continue; // no kit reported, or used the reference kit -> normal evaluation
            }

            $codes = [
                $codeMap[(string) ($r['test_result_1'] ?? '')] ?? '-',
                $codeMap[(string) ($r['test_result_2'] ?? '')] ?? '-',
                $codeMap[(string) ($r['test_result_3'] ?? '')] ?? '-',
            ];
            $isReactive = (bool) array_intersect(['R', 'WR'], $codes);

            $key = $r['sample_id'] . '|' . $primaryKit;
            $groups[$key]['rows'][]    = $r['map_id'] . ':' . $r['sample_id'];
            $groups[$key]['reactive']  = ($groups[$key]['reactive'] ?? 0) + ($isReactive ? 1 : 0);
        }

        $exclude = [];
        foreach ($groups as $g) {
            $labs = count($g['rows']);
            $pct  = $labs > 0 ? ($g['reactive'] / $labs) * 100 : 0.0;
            if ($labs < $MIN_PEER_LABS || $pct < $MIN_REACTIVE_PCT) {
                foreach ($g['rows'] as $rowKey) {
                    $exclude[$rowKey] = true;
                }
            }
        }
        return $exclude;
    }

    public function getAllDtsTestKitList($countryAdapted = false, $stage = null)
    {

        $isSchemeStage = isset($stage) && !empty($stage)
            && !in_array($stage, ['testkit_1', 'testkit_2', 'testkit_3', 'custom-tests']);

        // For a scheme picker, scope the join to that scheme so each kit appears
        // once and stm.scheme_type is set only when the kit is mapped to it.
        $joinCond = 't.TestKitName_ID = stm.testkit_id';
        if ($isSchemeStage) {
            $joinCond .= ' AND stm.scheme_type = ' . $this->db->quote($stage);
        }

        $sql = $this->db->select()
            ->from(
                ['t' => 'r_testkitnames'],
                [
                    'TESTKITNAMEID' => 'TestKitName_ID',
                    'TESTKITNAME' => 'TestKit_Name',
                    'attributes',
                    'APPROVED' => 'Approval',
                ]
            )
            ->joinLeft(['stm' => 'scheme_testkit_map'], $joinCond, ['scheme_type', 'testkit_1', 'testkit_2', 'testkit_3'])
            ->order('TESTKITNAME ASC');
        if ($stage == 'custom-tests' || $isSchemeStage) {
            // custom-tests: list all kits; scheme picker: list all kits, selection
            // comes from stm.scheme_type populated by the scoped join above.
        } else {
            $sql = $sql->where('scheme_type = ?', 'dts');
        }
        if ($countryAdapted) {
            $sql = $sql->where('pt_provider_validated = 1');
        }
        $stmt = $this->db->fetchAll($sql);

        return $stmt;
    }

    /**
     * Every kit once, for the custom test pickers. getAllDtsTestKitList(false, 'custom-tests')
     * returns a kit once per scheme it belongs to, which the admin standard-kit page needs.
     */
    public function getCustomTestKitPickerList(): array
    {
        $seen = [];
        return array_values(array_filter($this->getAllDtsTestKitList(false, 'custom-tests'), function ($row) use (&$seen) {
            $id = (string) $row['TESTKITNAMEID'];
            if (isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
            return true;
        }));
    }

    /**
     * Decoded kit attributes for the given kit IDs, whatever scheme lists them.
     * The participant report uses this for a saved kit that the DTS catalog lacks.
     *
     * @param array<string> $kitIds
     * @return array<string, mixed>
     */
    public function getKitAttributesByIds(array $kitIds): array
    {
        $kitIds = array_values(array_unique(array_filter(array_map('strval', $kitIds))));
        if ($kitIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->fetchAll(
            $this->db->select()
                ->from('r_testkitnames', ['TestKitName_ID', 'attributes'])
                ->where('TestKitName_ID IN (?)', $kitIds)
        );
        foreach ($rows as $row) {
            if (!empty($row['attributes'])) {
                $out[(string) $row['TestKitName_ID']] = Pt_Commons_JsonUtility::safeDecode($row['attributes']);
            }
        }
        return $out;
    }

    /**
     * Shipment-specific test-kit -> position overrides from shipment_testkit_map.
     * Returns only positions that actually have rows for this shipment, e.g.
     * ['testkit_1' => ['tkAbc', 'tkDef'], 'testkit_3' => ['tkXyz']]. A position that
     * is absent here has NO shipment-specific mapping, so the caller falls back to the
     * global scheme_testkit_map flags for that position.
     */
    public function getShipmentTestkitPositions($shipmentId): array
    {
        $rows = $this->db->fetchAll(
            $this->db->select()
                ->from('shipment_testkit_map', ['testkit_id', 'testkit_1', 'testkit_2', 'testkit_3'])
                ->where('shipment_id = ?', (int) $shipmentId)
        );
        $out = [];
        foreach ($rows as $r) {
            foreach (['testkit_1', 'testkit_2', 'testkit_3'] as $pos) {
                if ((int) $r[$pos] === 1) {
                    $out[$pos][] = (string) $r['testkit_id'];
                }
            }
        }
        return $out;
    }

    /**
     * The test-kit list that applies to ONE shipment, as the response form should offer it.
     *
     * Starts from the global catalog (scheme_testkit_map flags) and applies the optional
     * shipment-specific override from shipment_testkit_map: for any position that has
     * shipment rows, a kit's flag is 1 only if it is in that shipment's list; a position
     * with no shipment rows keeps its global flag. Same shape as getAllDtsTestKitList(),
     * so the existing `$kit['testkit_N'] == '1'` dropdown filters work unchanged.
     *
     * $keepSelectable (see savedTestKitsByPosition) forces kits the participant has ALREADY
     * saved to stay in the list even when they fall outside the shipment's selection —
     * narrowing the options must never silently drop a kit off an existing response.
     *
     * When the participant_testkits_approved_only setting is on, only approved kits
     * (r_testkitnames.Approval = 1) are offered, and an unapproved kit stays only at the
     * positions where this response already saved it.
     *
     * @param array<string, array<string>> $keepSelectable ['testkit_1' => ['tkAbc'], ...]
     */
    public function getEffectiveTestKitList($shipmentId, bool $countryAdapted = false, array $keepSelectable = []): array
    {
        $kits = $this->getAllDtsTestKitList($countryAdapted);

        // A kit this response saved can be missing from the catalog above: one from
        // another scheme (typed under "Other"), or one not PT-provider validated on the
        // API path. Fetch those rows on their own, with no positions set; the loop
        // below turns on only the positions where this response saved them. This
        // keeps the kit selectable for this lab without adding it to anyone else's list.
        $listed = array_flip(array_map(fn ($k) => (string) $k['TESTKITNAMEID'], $kits));
        $missing = [];
        foreach ($keepSelectable as $ids) {
            foreach ($ids as $id) {
                $id = (string) $id;
                if ($id !== '' && !isset($listed[$id])) {
                    $missing[$id] = true;
                }
            }
        }
        if ($missing !== []) {
            $extra = $this->db->fetchAll(
                $this->db->select()
                    ->from(['t' => 'r_testkitnames'], [
                        'TESTKITNAMEID' => 'TestKitName_ID',
                        'TESTKITNAME' => 'TestKit_Name',
                        'attributes',
                        'APPROVED' => 'Approval',
                    ])
                    ->where('t.TestKitName_ID IN (?)', array_keys($missing))
            );
            foreach ($extra as $row) {
                $kits[] = $row + ['scheme_type' => 'dts', 'testkit_1' => '0', 'testkit_2' => '0', 'testkit_3' => '0', 'savedOnly' => true];
            }
        }

        $shipmentKitPos = $this->getShipmentTestkitPositions($shipmentId);
        $approvedOnly = Application_Service_Common::participantTestkitsApprovedOnly();
        foreach ($kits as &$kit) {
            $kitId = (string) $kit['TESTKITNAMEID'];
            foreach (['testkit_1', 'testkit_2', 'testkit_3'] as $pos) {
                $saved = in_array($kitId, $keepSelectable[$pos] ?? [], true);
                if (!empty($kit['savedOnly'])) {
                    // Fetched only because this response saved it: offer it nowhere else.
                    $kit[$pos] = $saved ? '1' : '0';
                } elseif (isset($shipmentKitPos[$pos])) {
                    $kit[$pos] = (in_array($kitId, $shipmentKitPos[$pos], true) || $saved) ? '1' : '0';
                } elseif ($saved) {
                    // A kit typed under "Other" can be an existing kit from another
                    // position's list. It stays where this response saved it.
                    $kit[$pos] = '1';
                }
                // Participants pick only approved kits. An unapproved kit stays offered
                // only where this response already saved it.
                if ($approvedOnly && (int) ($kit['APPROVED'] ?? 0) !== 1 && !$saved) {
                    $kit[$pos] = '0';
                }
            }
        }
        unset($kit);
        return $kits;
    }

    /**
     * Kit IDs already stored on a participant's response rows, grouped by dropdown position.
     * Repeat-test kits share their position's dropdown, so they are folded in. Feed this to
     * getEffectiveTestKitList() so a narrowed shipment list never drops a saved selection.
     *
     * @param array<int, array<string, mixed>> $samples getDtsSamples() rows
     * @return array<string, array<string>>
     */
    public function savedTestKitsByPosition(array $samples): array
    {
        $out = [];
        foreach ($samples as $sample) {
            foreach ([1, 2, 3] as $position) {
                foreach (["test_kit_name_$position", "repeat_test_kit_name_$position"] as $field) {
                    $kitId = trim((string) ($sample[$field] ?? ''));
                    if ($kitId !== '' && !in_array($kitId, $out["testkit_$position"] ?? [], true)) {
                        $out["testkit_$position"][] = $kitId;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Approves every kit waiting in the pending queue. Clearing the queue alone left the
     * kits under "Show UnApproved", so the Approval flag is set at the same time. Any
     * other status is refused: moving pending kits back to pending changed nothing.
     */
    public function updateTestKitStatus($params)
    {
        if (($params['status'] ?? '') !== 'approve') {
            return 0;
        }
        return $this->db->update(
            'r_testkitnames',
            ['testkit_status' => 'approve', 'Approval' => '1'],
            "testkit_status = 'pending'"
        );
    }

    /** @return array<int, string> corrective action English text by ID */
    public function getDtsCorrectiveActions(): array
    {
        return Pt_Evaluation_Dts_CorrectiveAction::englishById();
    }

    public function generateDtsRapidHivExcelReport($shipmentId)
    {

        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '30000');

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $globalConfigDb = new Application_Model_DbTable_GlobalConfig();

        $customField1 = $globalConfigDb->getValue('custom_field_1') ?? null;
        $customField2 = $globalConfigDb->getValue('custom_field_2') ?? null;
        $haveCustom = $globalConfigDb->getValue('custom_field_needed') ?? null;

        $config = Pt_Commons_SchemeConfig::get('dts');
        $finalResultArray = $this->getFinalResults();

        $excel = new Spreadsheet();

        $borderStyle = [
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
            ],
            'borders' => [
                'outline' => [
                    'style' => Border::BORDER_THIN,
                ],
            ],
        ];

        $kitQuery = $db->select()
            ->from(['s' => 'shipment'], ['s.shipment_id', 's.shipment_code', 's.scheme_type', 's.number_of_samples', 's.number_of_controls'])
            ->joinLeft(['spm' => 'shipment_participant_map'], 's.shipment_id = spm.shipment_id', [''])
            ->joinLeft(['rrd' => 'response_result_dts'], 'spm.map_id = rrd.shipment_map_id', ['test_kit_name_1', 'test_kit_name_2', 'test_kit_name_3', 'kit_additional_info'])
            ->joinLeft(['rtd1' => 'r_testkitnames'], 'rrd.test_kit_name_1 = rtd1.TestKitName_ID', ['kit1Attributes' => 'rtd1.attributes'])
            ->joinLeft(['rtd2' => 'r_testkitnames'], 'rrd.test_kit_name_2 = rtd2.TestKitName_ID', ['kit2Attributes' => 'rtd2.attributes'])
            ->joinLeft(['rtd3' => 'r_testkitnames'], 'rrd.test_kit_name_3 = rtd3.TestKitName_ID', ['kit3Attributes' => 'rtd3.attributes'])
            ->where("(JSON_EXTRACT(rtd1.attributes, '$.additional_info') = 'yes' OR JSON_EXTRACT(rtd2.attributes, '$.additional_info') = 'yes' OR JSON_EXTRACT(rtd3.attributes, '$.additional_info') = 'yes' OR rrd.kit_additional_info != '')")
            ->where('s.shipment_id = ?', $shipmentId);
        $kitResult = $db->fetchRow($kitQuery);
        $kit1Result = (array) json_decode($kitResult['kit1Attributes']);
        $kit2Result = (array) json_decode($kitResult['kit2Attributes']);
        $kit3Result = (array) json_decode($kitResult['kit3Attributes']);
        $query = $db->select()
            ->from('shipment', ['shipment_id', 'shipment_code', 'scheme_type', 'number_of_samples', 'number_of_controls'])
            ->where('shipment_id = ?', $shipmentId);
        $result = $db->fetchRow($query);

        $refResult = $this->getShipmentReferenceResults($shipmentId);

        $shipmentResult = $this->getShipmentResult($shipmentId);
        $shipmentCode = $shipmentResult[0]['shipment_code'] ?? 'DTS';
        $colNo = 0;

        $participantListSheetData = [];
        $docScoreSheetData = [];
        $totalScoreSheetData = [];
        $panelScoreSheetData = [];
        $resultReportedSheetData = [];

        $shipmentAttributes = [];
        if (isset($shipmentResult) && !empty($shipmentResult)) {

            $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($shipmentResult[0]['shipment_attributes']);

            foreach ($shipmentResult as $aRow) {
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
                $participantRow[] = $aRow['email'];

                $participantListSheetData[] = $participantRow;
                unset($participantRow);
            }
        }
        $reportHeadings = [
            $this->translator->_('Participant Code'),
            $this->translator->_('Participant Name'),
            $this->translator->_('Institute Name'),
            $this->translator->_('Province'),
            $this->translator->_('District'),
            $this->translator->_('Shipment Receipt Date'),
            $this->translator->_('Test Type'),
            $this->translator->_('Sample Rehydration Date'),
            $this->translator->_('Testing Date'),
            $this->translator->_('Reported On'),
            $this->translator->_('Test #1 Kit Name'),
            $this->translator->_('Kit Lot #1'),
            $this->translator->_('Expiry Date #1'),
            $this->translator->_('QC Done #1'),
            $this->translator->_('QC Expiry Date #1'),
        ];
        if ((isset($config['displaySampleConditionFields']) && $config['displaySampleConditionFields'] == 'yes')) {
            $reportHeadings = [
                $this->translator->_('Participant Code'),
                $this->translator->_('Participant Name'),
                $this->translator->_('Institute Name'),
                $this->translator->_('Province'),
                $this->translator->_('District'),
                $this->translator->_('Shipment Receipt Date'),
                $this->translator->_('Test Type'),
                $this->translator->_('Testing Date'),
                $this->translator->_('Reported On'),
                $this->translator->_('Condition Of PT Samples'),
                $this->translator->_('Room Temperature'),
                $this->translator->_('Stop Watch'),
                $this->translator->_('Test #1 Kit Name'),
                $this->translator->_('Kit Lot #1'),
                $this->translator->_('Expiry Date #1'),
                $this->translator->_('QC Done #1'),
                $this->translator->_('QC Expiry Date #1'),
            ];
        }

        $sampleLabels = $this->getSampleLabels($shipmentId);
        $reportHeadings = $this->appendSampleLabels($reportHeadings, $sampleLabels);
        if (isset($kit1Result['additional_info_label']) && !empty($kit1Result['additional_info_label'])) {
            // To search the kit name postion
            $index = array_search('QC Expiry Date#1', $reportHeadings);
            // Insert the value after this index
            foreach (range(($index + 1), (count($reportHeadings) - 1)) as $row) {
                $reportHeadings[] = $kit1Result['additional_info_label'] . ' for (' . $reportHeadings[$row] . ')';
            }
        }
        array_push(
            $reportHeadings,
            $this->translator->_('Test #2 Kit Name'),
            $this->translator->_('Kit Lot #2'),
            $this->translator->_('Expiry Date #2'),
            $this->translator->_('QC Done #2'),
            $this->translator->_('QC Expiry Date #2')
        );
        $reportHeadings = $this->appendSampleLabels($reportHeadings, $sampleLabels);
        if (isset($kit2Result['additional_info_label']) && !empty($kit2Result['additional_info_label'])) {
            // To search the kit name postion
            $index = array_search('QC Expiry Date#2', $reportHeadings);
            // Insert the value after this index
            foreach (range(($index + 1), (count($reportHeadings) - 1)) as $row) {
                $reportHeadings[] = $kit2Result['additional_info_label'] . ' for (' . $reportHeadings[$row] . ')';
            }
        }

        $dtsSchemeType = (isset($config['dtsSchemeType']) && $config['dtsSchemeType'] != '') ? $config['dtsSchemeType'] : 'standard';
        $participantAttributes = [];
        if (!empty($shipmentResult[0]['attributes'])) {
            $participantAttributes = is_array($shipmentResult[0]['attributes'])
                ? $shipmentResult[0]['attributes']
                : (Pt_Commons_JsonUtility::safeDecode($shipmentResult[0]['attributes']));
        }

        $panelSettings = $this->getDtsPanelSettings(
            $config,
            $shipmentAttributes,
            $participantAttributes,
            $dtsSchemeType
        );
        $testThreeHidden = $panelSettings['testThreeHidden'];

        if ($testThreeHidden !== true) {
            array_push(
                $reportHeadings,
                $this->translator->_('Test#3 Kit Name'),
                $this->translator->_('Kit Lot #3'),
                $this->translator->_('Expiry Date #3'),
                $this->translator->_('QC Done #3'),
                $this->translator->_('QC Expiry Date #3')
            );
            $reportHeadings = $this->appendSampleLabels($reportHeadings, $sampleLabels);
            if (isset($kit3Result['additional_info_label']) && !empty($kit3Result['additional_info_label'])) {
                // To search the kit name postion
                $index = array_search('QC Expiry Date#3', $reportHeadings);
                // Insert the value after this index
                foreach (range($index + 1, count($reportHeadings) - 1) as $row) {
                    $reportHeadings[] = $kit3Result['additional_info_label'] . ' for (' . $reportHeadings[$row] . ')';
                }
            }
        }
        /* Repeat test section */
        if (isset($config['allowRepeatTests']) && $config['allowRepeatTests'] == 'yes') {
            $reportHeadings = $this->appendSampleLabels($reportHeadings, $sampleLabels);
            $reportHeadings = $this->appendSampleLabels($reportHeadings, $sampleLabels);
            // $addWithFinalResultCol = 0;
            if ($testThreeHidden !== true) {
                $reportHeadings = $this->appendSampleLabels($reportHeadings, $sampleLabels);
                // $addWithFinalResultCol = -1;
            }
        }
        // For final result
        $finalResultsStartIndex = count($reportHeadings);
        $reportHeadings = $this->appendSampleLabels($reportHeadings, $sampleLabels);
        // For RTRI and test results final result
        $rtriPanelStartIndex = null;
        $rtriPanelEndIndex = null;
        $rtriFinalStartIndex = null;
        $rtriFinalEndIndex = null;
        if (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes') {
            $rtriPanelStartIndex = count($reportHeadings);
            // foreach ($sampleLabels as $label) {
            // 	$reportHeadings[] = $label;
            // }
            for ($i = 0; $i < 3; $i++) {
                foreach ($sampleLabels as $label) {
                    $reportHeadings[] = $label;
                }
            }
            $rtriFinalStartIndex = count($reportHeadings);
            foreach ($sampleLabels as $label) {
                $reportHeadings[] = $label;
            }
            $rtriPanelEndIndex = $rtriFinalStartIndex - 1;
            $rtriFinalEndIndex = count($reportHeadings) - 1;
        }
        if (!empty($haveCustom) && $haveCustom == 'yes') {
            if (isset($customField1) && $customField1 != '') {
                array_push($reportHeadings, $customField1);
            }
            if (isset($customField2) && $customField2 != '') {
                array_push($reportHeadings, $customField2);
            }
        }
        array_push(
            $reportHeadings,
            $this->translator->_('Comments'),
            $this->translator->_('Not Tested Reason')
        );

        $colNo = 0;
        $repeatCellNo = 0;
        $rtriCellNo = 0;
        $currentRow = 2;
        //$n = (count($reportHeadings) - count($questions['question']) + 1);
        $n = count($reportHeadings);
        /* if (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes') {
            $rCount = 14 + ($result['number_of_samples'] * 2);
            if (!isset($dtsOptionalTest3) || $dtsOptionalTest3 == 'no') {
                $rCount = 17 + ($result['number_of_samples'] * 3);
            }
            $finalResColoumn = $rCount;
        } else {
            $finalResColoumn = $n - ($result['number_of_samples'] + $result['number_of_controls'] + $addWithFinalResultCol);
        } */
        $finalResColoumn = $finalResultsStartIndex;

        $c = 1;
        $z = 1;
        $repeatCell = 1;
        $rtriCell = 1;
        $endMergeCell = ($finalResColoumn + ($result['number_of_samples'] + $result['number_of_controls']));

        $resultsReportedSheet = new Worksheet($excel, 'Results Reported');
        $excel->addSheet($resultsReportedSheet, 1);
        $resultsReportedSheet->setTitle('Results Reported', true);
        $resultsReportedSheet->getDefaultColumnDimension()->setWidth(24);
        $resultsReportedSheet->getDefaultRowDimension()->setRowHeight(18);

        /* Final result merge section */
        $firstCellName = Coordinate::stringFromColumnIndex($finalResColoumn + 1);
        $secondCellName = Coordinate::stringFromColumnIndex($endMergeCell);
        $resultsReportedSheet->mergeCells($firstCellName . '1:' . $secondCellName . '1');
        $resultsReportedSheet->getStyle($firstCellName . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
        $resultsReportedSheet->getStyle($firstCellName . '1')->applyFromArray($borderStyle, true);
        $resultsReportedSheet->getStyle($secondCellName . '1')->applyFromArray($borderStyle, true);

        /* RTRI Panel section */
        if (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes') {
            $totalSamples = $result['number_of_samples'] + $result['number_of_controls'];
            $rtriHeadingColumn = $rtriPanelStartIndex + 1;
            $endRtriMergeCell = $rtriPanelEndIndex + 1;
            $rtriFinalStartColumn = $rtriFinalStartIndex + 1;
            $rtriFinalEndColumn = $rtriFinalEndIndex + 1;
            $rtriFirstCellName = Coordinate::stringFromColumnIndex($rtriHeadingColumn);
            $rtriSecondCellName = Coordinate::stringFromColumnIndex($endRtriMergeCell);
            $resultsReportedSheet->mergeCells($rtriFirstCellName . '1:' . $rtriSecondCellName . '1');
            $resultsReportedSheet->getStyle($rtriFirstCellName . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFAB00');
            $resultsReportedSheet->getStyle($rtriFirstCellName . '1')->applyFromArray($borderStyle, true);
            $resultsReportedSheet->getStyle($rtriSecondCellName . '1')->applyFromArray($borderStyle, true);
            /* RTRI Final result merge section */
            $rtriFirstCellName = Coordinate::stringFromColumnIndex($rtriFinalStartColumn);
            $rtriSecondCellName = Coordinate::stringFromColumnIndex($rtriFinalEndColumn);
            $resultsReportedSheet->mergeCells($rtriFirstCellName . '1:' . $rtriSecondCellName . '1');
            $resultsReportedSheet->getStyle($rtriFirstCellName . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
            $resultsReportedSheet->getStyle($rtriFirstCellName . '1')->applyFromArray($borderStyle, true);
            $resultsReportedSheet->getStyle($rtriSecondCellName . '1')->applyFromArray($borderStyle, true);
        }
        /* Repeat test section */
        if (isset($config['allowRepeatTests']) && $config['allowRepeatTests'] == 'yes') {
            $repeatHeadingColumn = $n - (($result['number_of_samples'] * 3) + $result['number_of_controls'] + 1);
            if ($testThreeHidden !== true) {
                $repeatHeadingColumn = $n - ($result['number_of_samples'] * 4 + $result['number_of_controls'] + 1);
            }
            $endRepeatMergeCell = ($repeatHeadingColumn + ($result['number_of_samples'] * 2) + $result['number_of_controls']);
            if ($testThreeHidden !== true) {
                $endRepeatMergeCell = ($repeatHeadingColumn + ($result['number_of_samples'] * 3) + $result['number_of_controls']);
            }
            $repeatFirstCellName = Coordinate::stringFromColumnIndex($repeatHeadingColumn + 1);
            $repeatSecondCellName = Coordinate::stringFromColumnIndex($endRepeatMergeCell);
            $resultsReportedSheet->mergeCells($repeatFirstCellName . '1:' . $repeatSecondCellName . '1');
            $resultsReportedSheet->getStyle($repeatFirstCellName . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
            $resultsReportedSheet->getStyle($repeatFirstCellName . '1')->applyFromArray($borderStyle, true);
            $resultsReportedSheet->getStyle($repeatSecondCellName . '1')->applyFromArray($borderStyle, true);
        }
        foreach ($reportHeadings as $value) {
            $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($colNo + 1) . $currentRow, $value);
            $resultsReportedSheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . $currentRow)->getFont()->setBold(true);
            $resultsReportedSheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . $currentRow)->applyFromArray($borderStyle, true);

            $resultsReportedSheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . '3')->applyFromArray($borderStyle, true);

            $resultsReportedSheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . '3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFA0A0A0');
            $resultsReportedSheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . '3')->getFont()->getColor()->setARGB('FFFFFF00');
            /* Repeat test section */
            if (isset($config['allowRepeatTests']) && $config['allowRepeatTests'] == 'yes') {
                if ($repeatCellNo >= $repeatHeadingColumn) {
                    if ($repeatCell <= ($result['number_of_samples'] + $result['number_of_controls'])) {
                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($repeatCellNo + 1) . 1, 'Repeat Tests');
                    }
                    $repeatCell++;
                }
                $repeatCellNo++;
            }
            /* RTRI panel section */
            if (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes') {
                if (($rtriCellNo >= $rtriHeadingColumn)) {
                    if ($rtriCell <= ($result['number_of_samples'] + $result['number_of_controls'])) {
                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($rtriCellNo) . '1', 'RTRI Panel');
                    }
                    $rtriCell++;
                }
                $rtriCellNo++;
            }
            if ($colNo >= $finalResColoumn) {
                if ($c <= ($result['number_of_samples'] + $result['number_of_controls'])) {
                    $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($colNo + 1) . '1', 'Final Results');
                    $resultsReportedSheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . $currentRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
                    $l = $c - 1;
                    $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($colNo + 1) . '3', $refResult[$l]['referenceResult']);
                }
                $c++;
            }
            /* RTRI Final Result Section */
            if (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes') {
                if ($colNo >= $rtriFinalStartColumn) {
                    if ($z <= ($result['number_of_samples'] + $result['number_of_controls'])) {
                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($colNo) . '1', 'RTRI Final Results');
                        $resultsReportedSheet->getStyle(Coordinate::stringFromColumnIndex($colNo) . $currentRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFF00');
                        $l = $z - 1;
                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($colNo) . '3', $refResult[$l]['rtriReferenceResult'] ?? '');
                    }
                    $z++;
                }
            }
            $colNo++;
        }

        //$shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($aRow['shipment_attributes']);
        $attributes = is_array($shipmentResult[0]['attributes'])
            ? $shipmentResult[0]['attributes']
            : (Pt_Commons_JsonUtility::safeDecode($shipmentResult[0]['attributes']));
        if (empty($shipmentAttributes['sampleType']) || $shipmentAttributes['sampleType'] === 'dried') {
            // for Dried Samples, we will have 2 documentation checks for rehydration - Rehydration Date and Date Diff between Rehydration and Testing
            $totalDocumentationItems = 5;
        } else {
            // for Non Dried Samples, we will NOT have rehydration documentation scores
            // there are 2 conditions for rehydration so 5 - 2 = 3
            $totalDocumentationItems = 3;
            // Myanmar does not have Supervisor scoring so it has one less documentation item
            if ($attributes['algorithm'] == 'myanmarNationalDtsAlgo') {
                $totalDocumentationItems -= 1;
            }
        }
        $docScore = $config['documentationScore'] ?? 0;
        $documentationScorePerItem = ($docScore > 0) ? round($docScore / $totalDocumentationItems, 2) : 0;

        $ktr = 9;
        $kitId = 7; //Test Kit column count
        if (!empty($refResult)) {
            foreach ($refResult as $keyv => $row) {
                $keyv = $keyv + 1;
                $ktr = $ktr + $keyv;
                if (!empty($row['kitReference'])) {

                    if ($keyv == 1) {
                        //In Excel Third row added the Test kit name1,kit lot,exp date
                        if (trim($row['kitReference'][0]['expiry_date']) != '') {
                            $row['kitReference'][0]['expiry_date'] = Pt_Commons_General::excelDateFormat($row['kitReference'][0]['expiry_date']);
                        }

                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][0]['testKitName']);
                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][0]['lot_no']);
                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][0]['expiry_date']);

                        $kitId = $kitId + $aRow['number_of_samples'] + $aRow['number_of_controls'];
                        if (isset($row['kitReference'][1]['referenceKitResult'])) {
                            //In Excel Third row added the Test kit name2,kit lot,exp date
                            if (trim($row['kitReference'][1]['expiry_date']) != '') {
                                $row['kitReference'][1]['expiry_date'] = Pt_Commons_General::excelDateFormat($row['kitReference'][1]['expiry_date']);
                            }
                            $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][1]['testKitName']);
                            $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][1]['lot_no']);
                            $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][1]['expiry_date']);
                        }

                        if ($testThreeHidden !== true) {
                            $kitId = $kitId + $aRow['number_of_samples'] + $aRow['number_of_controls'];
                            if (isset($row['kitReference'][2]['referenceKitResult'])) {
                                //In Excel Third row added the Test kit name3,kit lot,exp date
                                if (trim($row['kitReference'][2]['expiry_date']) != '') {
                                    $row['kitReference'][2]['expiry_date'] = Pt_Commons_General::excelDateFormat($row['kitReference'][2]['expiry_date']);
                                }
                                $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][2]['testKitName']);
                                $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][2]['lot_no']);
                                $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($kitId++) . '3', $row['kitReference'][2]['expiry_date']);
                            }
                        }
                    }

                    $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($ktr + 1) . '3', $row['kitReference'][0]['referenceKitResult']);
                    $ktr = ($aRow['number_of_samples'] + $aRow['number_of_controls'] - $keyv) + $ktr + 3;

                    if (isset($row['kitReference'][1]['referenceKitResult'])) {
                        $ktr = $ktr + $keyv;
                        $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($ktr + 1) . '3', $row['kitReference'][1]['referenceKitResult']);
                        $ktr = ($aRow['number_of_samples'] + $aRow['number_of_controls'] - $keyv) + $ktr + 3;
                    }
                    if ($testThreeHidden !== true) {
                        if (isset($row['kitReference'][2]['referenceKitResult'])) {
                            $ktr = $ktr + $keyv;
                            $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($ktr + 1) . '3', $row['kitReference'][2]['referenceKitResult']);
                        }
                    }
                }
                $ktr = 9;
            }
        }

        if (!empty($shipmentResult)) {

            foreach ($shipmentResult as $aRow) {
                $rtriEnabled = (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes');
                if ($rtriEnabled) {
                    $totalSamples = $result['number_of_samples'] + $result['number_of_controls'];
                    $r = $rtriHeadingColumn + $totalSamples;
                } else {
                    $r = 1;
                }
                $k = 0;
                $rehydrationDate = '';
                $countCorrectResult = 0;

                $resultReportRow = [];
                $resultReportRow[] = $aRow['unique_identifier'];
                $resultReportRow[] = $aRow['first_name'] . ' ' . $aRow['last_name'];
                $resultReportRow[] = $aRow['institute_name'];
                $resultReportRow[] = $aRow['province'];
                $resultReportRow[] = $aRow['district'];

                $shipmentReceiptDateRaw = $aRow['shipment_receipt_date'] ?? null;
                $shipmentReceiptDate = $aRow['shipment_receipt_date'] = Pt_Commons_General::excelDateFormat($aRow['shipment_receipt_date']);

                $resultReportRow[] = $shipmentReceiptDate;

                $attributes = !empty($aRow['attributes']) ? Pt_Commons_JsonUtility::safeDecode($aRow['attributes']) : [];

                if (isset($attributes['dts_test_panel_type']) && !empty($attributes['dts_test_panel_type'])) {
                    $resultReportRow[] = ucwords($attributes['dts_test_panel_type']);
                } else {
                    $resultReportRow[] = 'HIV SEROLOGY';
                }

                if (isset($attributes['sample_rehydration_date']) && !empty($attributes['sample_rehydration_date'])) {
                    $rehydrationDate = Pt_Commons_General::excelDateFormat($attributes['sample_rehydration_date']);
                }

                if (!isset($config['displaySampleConditionFields']) || $config['displaySampleConditionFields'] != 'yes') {
                    $resultReportRow[] = $rehydrationDate;
                }

                $resultReportRow[] = Pt_Commons_General::excelDateFormat($aRow['shipment_test_date']);
                $resultReportRow[] = Pt_Commons_DateUtility::responseDateForDisplay($aRow['shipment_test_report_date'] ?? null, 'd/m/Y') ?? '';

                if (isset($config['displaySampleConditionFields']) && $config['displaySampleConditionFields'] == 'yes') {

                    $conditionOfPTSamples = (isset($attributes['condition_pt_samples']) && $attributes['condition_pt_samples'] != '') ? ucwords(str_replace('-', ' ', $attributes['condition_pt_samples'])) : '';
                    //$refridgerator = (isset($attributes['refridgerator']) && $attributes['refridgerator'] != "") ? ucwords(str_replace('-', ' ', $attributes['refridgerator'])) : "";
                    $roomTemperature = (isset($attributes['room_temperature']) && $attributes['room_temperature'] != '') ? $attributes['room_temperature'] : '';
                    $stopWatch = (isset($attributes['stop_watch']) && $attributes['stop_watch'] != '') ? ucwords(str_replace('-', ' ', $attributes['stop_watch'])) : '';

                    $resultReportRow[] = $conditionOfPTSamples;
                    //$resultReportRow[] = $refridgerator;
                    $resultReportRow[] = $roomTemperature;
                    $resultReportRow[] = $stopWatch;
                }

                $panelScoreRow = [];
                $panelScoreRow[] = $aRow['unique_identifier'];
                $panelScoreRow[] = $aRow['first_name'] . ' ' . $aRow['last_name'];
                $panelScoreRow[] = $aRow['institute_name'];
                $panelScoreRow[] = $aRow['province'];

                $docScoreRow = [];
                $docScoreRow[] = $aRow['unique_identifier'];
                $docScoreRow[] = $aRow['first_name'] . ' ' . $aRow['last_name'];
                $docScoreRow[] = $aRow['institute_name'];
                $docScoreRow[] = $aRow['province'];

                if (!empty($shipmentReceiptDate)) {
                    $docScoreRow[] = $documentationScorePerItem;
                } else {
                    $docScoreRow[] = 0;
                }

                // For Myanmar National Algorithm, they do not want to check for Supervisor Approval
                if (isset($attributes['algorithm']) && $attributes['algorithm'] == 'myanmarNationalDtsAlgo') {
                    $docScoreRow[] = '-';
                } else {
                    if (isset($aRow['supervisor_approval']) && strtolower($aRow['supervisor_approval']) == 'yes' && isset($aRow['participant_supervisor']) && trim($aRow['participant_supervisor']) != '') {
                        $docScoreRow[] = $documentationScorePerItem;
                    } else {
                        $docScoreRow[] = 0;
                    }
                }

                if (isset($attributes['algorithm']) && $attributes['algorithm'] == 'myanmarNationalDtsAlgo') {
                    $docScoreRow[] = '-';
                } else {
                    if (self::isRehydrationDateValid($attributes['sample_rehydration_date'] ?? null, $shipmentReceiptDateRaw)) {
                        $docScoreRow[] = $documentationScorePerItem;
                    } else {
                        $docScoreRow[] = 0;
                    }
                }

                if (isset($aRow['shipment_test_date']) && Common::isDateValid($aRow['shipment_test_date'])) {
                    $docScoreRow[] = $documentationScorePerItem;
                } else {
                    $docScoreRow[] = 0;
                }

                if (isset($attributes['algorithm']) && $attributes['algorithm'] == 'myanmarNationalDtsAlgo') {
                    $docScoreRow[] = '-';
                } elseif (self::isTestedWithinRehydrationWindow($attributes['sample_rehydration_date'] ?? null, $aRow['shipment_test_date'] ?? null, $config['sampleRehydrateDays'] ?? 0)) {
                    $docScoreRow[] = $documentationScorePerItem;
                } else {
                    $docScoreRow[] = 0;
                }

                //$panelScore = !empty($panelScore) && (int) $panelScore > 0 ? ($panelScore/100) : 0.9;
                $documentScore = !empty($config['documentationScore']) && (int) $config['documentationScore'] > 0 ? (($aRow['documentation_score'] / $config['documentationScore']) * 100) : 0;
                $docScoreRow[] = $documentScore;

                $totalScoreRow = [];
                $totalScoreRow[] = $aRow['unique_identifier'];
                $totalScoreRow[] = $aRow['first_name'] . ' ' . $aRow['last_name'];
                $totalScoreRow[] = $aRow['institute_name'];
                $totalScoreRow[] = $aRow['province'];
                $totalScoreRow[] = $aRow['district'];
                $totalScoreRow[] = $aRow['city'];
                $totalScoreRow[] = $aRow['iso_name'];

                $participantResponse = $this->getParticipantResponse($aRow['map_id']);

                if (!empty($participantResponse)) {

                    foreach (range(1, 2) as $no) {
                        $resultReportRow[] = $participantResponse[0]['testKitName' . $no];
                        $resultReportRow[] = $participantResponse[0]['lot_no_' . $no];
                        $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['exp_date_' . $no]);
                        $resultReportRow[] = $participantResponse[0]['qc_done_' . $no];
                        $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['qc_date_' . $no]);
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $resultReportRow[] = $participantResponse[$k]['testResult' . $no];
                        }

                        /* Kit Additional Field Value Filling */
                        $kitResultCheck = false;
                        if (isset($kit1Result['additional_info_label']) && !empty($kit1Result['additional_info_label']) && $no == 1) {
                            $kitResultCheck = true;
                        }
                        if (isset($kit2Result['additional_info_label']) && !empty($kit2Result['additional_info_label']) && $no == 2) {
                            $kitResultCheck = true;
                        }
                        if ($kitResultCheck) {
                            for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                                $additionalValue = (array) json_decode($participantResponse[$k]['kit_additional_info']);
                                $resultReportRow[] = $additionalValue['test' . $no];
                            }
                        }
                    }
                    /* // TEST 1
                    $resultReportRow[] = $participantResponse[0]['testKitName1'];
                    $resultReportRow[] = $participantResponse[0]['lot_no_1'];
                    $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['exp_date_1']);
                    $resultReportRow[] = $participantResponse[0]['qc_done_1'];
                    $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['qc_date_1']);
                    for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                        $resultReportRow[] = $participantResponse[$k]['testResult1'];
                    }

                    // TEST 2
                    $resultReportRow[] = $participantResponse[0]['testKitName2'];
                    $resultReportRow[] = $participantResponse[0]['lot_no_2'];
                    $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['exp_date_2']);
                    $resultReportRow[] = $participantResponse[0]['qc_done_2'];
                    // $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['qc_date_2']);
                    for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                        $resultReportRow[] = $participantResponse[$k]['testResult2'];
                    }
                    if (isset($kit2Result['additional_info_label']) && !empty($kit2Result['additional_info_label'])) {
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $additionalValue = (array)json_decode($participantResponse[$k]['kit_additional_info']);
                            $resultReportRow[] = $additionalValue['test2'];
                        }
                    }*/

                    // TEST 3
                    if ($testThreeHidden !== true) {
                        $resultReportRow[] = $participantResponse[0]['testKitName3'];
                        $resultReportRow[] = $participantResponse[0]['lot_no_3'];
                        $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['exp_date_3']);
                        $resultReportRow[] = $participantResponse[0]['qc_done_3'];
                        $resultReportRow[] = Pt_Commons_General::excelDateFormat($participantResponse[0]['qc_date_3']);
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $resultReportRow[] = $participantResponse[$k]['testResult3'];
                        }
                        if (isset($kit3Result['additional_info_label']) && !empty($kit3Result['additional_info_label'])) {
                            for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                                $additionalValue = (array) json_decode($participantResponse[$k]['kit_additional_info']);
                                $resultReportRow[] = $additionalValue['test3'];
                            }
                        }
                    }

                    // Repeat Tests
                    if (isset($config['allowRepeatTests']) && $config['allowRepeatTests'] == 'yes') {
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $resultReportRow[] = $participantResponse[$k]['repeatTestResult1'];
                        }
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $resultReportRow[] = $participantResponse[$k]['repeatTestResult2'];
                        }
                        if ($testThreeHidden !== true) {
                            for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                                $resultReportRow[] = $participantResponse[$k]['repeatTestResult3'];
                            }
                        }
                    }

                    // Final Result
                    for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                        $resultReportRow[] = $participantResponse[$k]['finalResult'];
                        $panelScoreRow[] = $participantResponse[$k]['finalResult'];
                        if (isset($participantResponse[$k]['calculated_score']) && $participantResponse[$k]['calculated_score'] == 'Pass' && $participantResponse[$k]['sample_id'] == $refResult[$k]['sample_id']) {
                            $countCorrectResult++;
                        }
                    }

                    // RTRI Panel
                    if (isset($shipmentAttributes['enableRtri']) && $shipmentAttributes['enableRtri'] == 'yes') {
                        /* -- RTRI SECTION STARTED -- */
                        // for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                        // 	/* For showing samples labels */
                        // 	$resultReportRow[] = $refResult[$k]['sample_label'];
                        // }
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $participantResponse[$k]['dts_rtri_control_line'] = (isset($participantResponse[$k]['dts_rtri_control_line']) && $participantResponse[$k]['dts_rtri_control_line']) ? $participantResponse[$k]['dts_rtri_control_line'] : null;
                            $r++;
                            $resultReportRow[] = ucwords($participantResponse[$k]['dts_rtri_control_line']);
                            /* Merge titiles */
                            if ($k == 0) {
                                $controlStart = $rtriHeadingColumn;
                                /* For showing which sample for wich tittle */
                                $rtriFirstCellName = Coordinate::stringFromColumnIndex($controlStart);
                                $rtriSecondCellName = Coordinate::stringFromColumnIndex(($controlStart + $totalSamples - 1));
                                $resultsReportedSheet->mergeCells($rtriFirstCellName . '3:' . $rtriSecondCellName . '3');
                                $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($controlStart) . '3', 'Control Line');
                            }
                        }
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $participantResponse[$k]['dts_rtri_diagnosis_line'] = (isset($participantResponse[$k]['dts_rtri_diagnosis_line']) && $participantResponse[$k]['dts_rtri_diagnosis_line']) ? $participantResponse[$k]['dts_rtri_diagnosis_line'] : null;
                            $r++;
                            $resultReportRow[] = ucwords($participantResponse[$k]['dts_rtri_diagnosis_line']);
                            /* Merge titiles */
                            if ($k == 0) {
                                $verificationStart = $rtriHeadingColumn + $totalSamples;
                                /* For showing which sample for wich tittle */
                                $rtriFirstCellName = Coordinate::stringFromColumnIndex($verificationStart);
                                $rtriSecondCellName = Coordinate::stringFromColumnIndex(($verificationStart + $totalSamples - 1));
                                $resultsReportedSheet->mergeCells($rtriFirstCellName . '3:' . $rtriSecondCellName . '3');
                                $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($verificationStart) . '3', 'Verification Line');
                            }
                        }
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $participantResponse[$k]['dts_rtri_longterm_line'] = (isset($participantResponse[$k]['dts_rtri_longterm_line']) && $participantResponse[$k]['dts_rtri_longterm_line']) ? $participantResponse[$k]['dts_rtri_longterm_line'] : null;
                            $r++;
                            $resultReportRow[] = ucwords($participantResponse[$k]['dts_rtri_longterm_line']);
                            /* Merge titiles */
                            if ($k == 0) {
                                $longtermStart = $rtriHeadingColumn + ($totalSamples * 2);
                                /* For showing which sample for wich tittle */
                                $rtriFirstCellName = Coordinate::stringFromColumnIndex($longtermStart);
                                $rtriSecondCellName = Coordinate::stringFromColumnIndex(($longtermStart + $totalSamples - 1));
                                $resultsReportedSheet->mergeCells($rtriFirstCellName . '3:' . $rtriSecondCellName . '3');
                                $resultsReportedSheet->setCellValue(Coordinate::stringFromColumnIndex($longtermStart) . '3', 'Longterm Line');
                            }
                        }
                        for ($k = 0; $k < ($aRow['number_of_samples'] + $aRow['number_of_controls']); $k++) {
                            $participantResponse[$k]['rtrifinalResult'] = (isset($participantResponse[$k]['rtrifinalResult']) && $participantResponse[$k]['rtrifinalResult']) ? $participantResponse[$k]['rtrifinalResult'] : null;
                            $resultReportRow[] = ucwords($participantResponse[$k]['rtrifinalResult']);
                        }
                        /* -- RTRI SECTION END -- */
                    }

                    if (!empty($haveCustom) && $haveCustom == 'yes') {
                        if (isset($customField1) && $customField1 != '') {
                            $resultReportRow[] = $aRow['custom_field_1'];
                        }
                        if (isset($customField2) && $customField2 != '') {
                            $resultReportRow[] = $aRow['custom_field_2'];
                        }
                    }

                    $resultReportRow[] = $aRow['user_comment'];

                    $panelScoreRow[] = $countCorrectResult;
                    $panelScoreRow[] = $aRow['shipment_score'];
                }
                // A participant who did not test has no result cells. Pad so the reason stays in the last column.
                $resultReportRow = array_pad($resultReportRow, count($reportHeadings) - 1, '');
                $resultReportRow[] = Application_Model_DbTable_ResponseNotTestedReasons::exportText($aRow);

                $totalScoreRow[] = $countCorrectResult;
                $totalScoreRow[] = $aRow['shipment_score'];
                $totalScoreRow[] = round((float) $aRow['documentation_score'], 2);
                $totalScoreRow[] = round((float) ($aRow['shipment_score'] + $aRow['documentation_score']), 2);
                $totalScoreRow[] = !empty($aRow['final_result']) ? $finalResultArray[$aRow['final_result']] : '';

                $warnings = '';
                if (!empty($aRow['failure_reason'])) {
                    $warningsArray = Pt_Commons_JsonUtility::safeDecode($aRow['failure_reason']);
                    $warnings = implode(', ', array_map(
                        static fn ($w) => html_entity_decode(strip_tags(Pt_Evaluation_FailureReason::warningHtml($w)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        array_filter((array) $warningsArray, static fn ($w) => is_array($w) || is_string($w))
                    ));
                }
                $totalScoreRow[] = $warnings;

                $docScoreSheetData[] = $docScoreRow;
                unset($docScoreRow);

                $totalScoreSheetData[] = $totalScoreRow;
                unset($totalScoreRow);

                $resultReportedSheetData[] = $resultReportRow;
                unset($resultReportRow);

                $panelScoreSheetData[] = $panelScoreRow;
                unset($panelScoreRow);

                $currentRow++;
            }
        }

        $styleArray = [
            'font' => [
                'bold' => true,
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ];

        //SHEET 1 - Participant List
        $participantListSheet = new Worksheet($excel, 'Participant List');
        $participantListSheet->getDefaultColumnDimension()->setWidth(24);
        $participantListSheet->getDefaultRowDimension()->setRowHeight(18);
        $excel->addSheet($participantListSheet, 0);
        $participantListSheet->setTitle('Participant List', true);
        $participantListHeadings = [
            $this->translator->_('Participant Code'),
            $this->translator->_('Participant Name'),
            $this->translator->_('Institute Name'),
            $this->translator->_('Department'),
            $this->translator->_('Country'),
            $this->translator->_('Address'),
            $this->translator->_('Province'),
            $this->translator->_('District'),
            $this->translator->_('City'),
            $this->translator->_('Telephone'),
            $this->translator->_('Email'),
        ];
        $participantListSheet->fromArray($participantListHeadings, null, 'A1');
        $participantListSheet->getStyle('A1:' . $participantListSheet->getHighestColumn() . '1')->applyFromArray($styleArray);

        $participantListSheet->fromArray($participantListSheetData, null, 'A2');
        unset($participantListSheetData, $participantListSheet);

        // SHEET 2 - Result Reported
        // Rearrange this sheet, since this was added already
        $excel->removeSheetByIndex($excel->getIndex($resultsReportedSheet));
        // Re-add the sheet at the desired index
        $excel->addSheet($resultsReportedSheet, 1);
        $resultsReportedSheet->fromArray($resultReportedSheetData, null, 'A4');
        unset($resultReportedSheetData, $resultsReportedSheet);

        // SHEET 3 - Panel Score
        $panelScoreSheet = new Worksheet($excel, 'Panel Score');
        $excel->addSheet($panelScoreSheet, 2);
        $panelScoreSheet->setTitle('Panel Score', true);
        $panelScoreSheet->getDefaultColumnDimension()->setWidth(20);
        $panelScoreSheet->getDefaultRowDimension()->setRowHeight(18);
        $panelScoreHeadings = [
            $this->translator->_('Participant Code'),
            $this->translator->_('Participant Name'),
            $this->translator->_('Institute Name'),
            $this->translator->_('Province'),
        ];
        $panelScoreHeadings = $this->addSampleNameInArray($shipmentId, $panelScoreHeadings);
        array_push($panelScoreHeadings, $this->translator->_('No. of Correct Responses'), $this->translator->_('% Correct'));
        $panelScoreSheet->fromArray($panelScoreHeadings, null, 'A1');
        $panelScoreSheet->getStyle('A1:' . $panelScoreSheet->getHighestColumn() . '1')->applyFromArray($styleArray);

        $panelScoreSheet->fromArray($panelScoreSheetData, null, 'A2');
        unset($panelScoreSheetData, $panelScoreSheet);

        // SHEET 4 - Documentation Score
        $docScoreSheet = new Worksheet($excel, 'Documentation Score');
        $excel->addSheet($docScoreSheet, 3);
        $docScoreSheet->setTitle('Documentation Score', true);
        $docScoreSheet->getDefaultColumnDimension()->setWidth(20);
        $docScoreSheet->getDefaultRowDimension()->setRowHeight(25);
        $docScoreHeadings = [
            $this->translator->_('Participant Code'),
            $this->translator->_('Participant Name'),
            $this->translator->_('Institute Name'),
            $this->translator->_('Province'),
            $this->translator->_('Supervisor signature'),
            $this->translator->_('Panel Receipt Date'),
            $this->translator->_('Sample Rehydration Date'),
            $this->translator->_('Tested Date'),
            $this->translator->_('Rehydration Test In Specified Time'),
            $this->translator->_('Documentation Score %'),
        ];
        $docScoreSheet->fromArray($docScoreHeadings, null, 'A1');
        $docScoreSheet->getStyle('A1:' . $docScoreSheet->getHighestColumn() . '1')->applyFromArray($styleArray);

        $docScoreSheet->fromArray(['', '', '', '', $documentationScorePerItem, $documentationScorePerItem, $documentationScorePerItem, $documentationScorePerItem, $documentationScorePerItem, '', ''], null, 'A2');
        $docScoreSheet->getStyle('A2:' . $docScoreSheet->getHighestColumn() . '2')->applyFromArray($styleArray);

        $docScoreSheet->fromArray($docScoreSheetData, null, 'A3');
        unset($docScoreSheetData, $docScoreSheet);

        // SHEET 5 - Total Score
        $totalScoreSheet = new Worksheet($excel, 'Total Score');
        $excel->addSheet($totalScoreSheet, 4);
        $totalScoreSheet->setTitle('Total Score', true);
        $totalScoreSheet->getDefaultColumnDimension()->setWidth(20);
        $totalScoreSheet->getDefaultRowDimension()->setRowHeight(30);
        $totalScoreHeadings = [
            $this->translator->_('Participant Code'),
            $this->translator->_('Participant Name'),
            $this->translator->_('Institute Name'),
            $this->translator->_('Province'),
            $this->translator->_('District'),
            $this->translator->_('City'),
            $this->translator->_('Country'),
            $this->translator->_('No. of Correct Samples') . ' (N=' . $result['number_of_samples'] . ')',
            $this->translator->_('Panel Score'),
            $this->translator->_('Documentation Score'),
            $this->translator->_('Total Score'),
            $this->translator->_('Overall Performance'),
            $this->translator->_('Warnings and/or Reasons for Failure'),
        ];
        $totalScoreSheet->fromArray($totalScoreHeadings, null, 'A1');
        $totalScoreSheet->getStyle('A1:' . $totalScoreSheet->getHighestColumn() . '1')->applyFromArray($styleArray);

        $totalScoreSheet->fromArray($totalScoreSheetData, null, 'A2');
        unset($totalScoreSheetData, $totalScoreSheet);

        $excel->setActiveSheetIndex(0);

        Application_Model_DbTable_AuditLog::record('Downloaded DTS Rapid HIV report - ' . ($shipmentCode ?? '?'), 'shipment', [
            'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $shipmentCode],
        ]);

        Pt_Commons_SpreadsheetUtility::removeEmptyDefaultSheet($excel);
        $writer = IOFactory::createWriter($excel, 'Xlsx');
        $filename = $shipmentCode . '-' . date('d-M-Y-H-i-s') . '.xlsx';
        $writer->save(TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $filename);
        return $filename;
    }

    private function getShipmentResult($shipmentId)
    {

        // Admin pages see every lab; a data manager sees only their own labs.
        $scopedDmId = Application_Service_Common::getScopedDmId();

        $sql = $this->db->select()->from(['s' => 'shipment'], ['s.shipment_id', 's.shipment_code', 's.number_of_samples', 's.number_of_controls', 'shipment_attributes'])
            ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id=s.shipment_id', ['sp.map_id', 'sp.participant_id', 'sp.attributes', 'sp.shipment_test_date', 'sp.shipment_receipt_date', 'sp.shipment_test_report_date', 'sp.supervisor_approval', 'sp.participant_supervisor', 'sp.shipment_score', 'sp.documentation_score', 'sp.final_result', 'sp.is_excluded', 'sp.failure_reason', 'sp.user_comment', 'sp.custom_field_1', 'sp.custom_field_2', 'sp.is_pt_test_not_performed', 'sp.pt_test_not_performed_comments'])
            ->joinLeft(['ntr' => 'r_response_not_tested_reasons'], 'ntr.ntr_id = sp.pt_not_tested_reason', ['ntTestedReason' => 'ntr.ntr_reason'])
            ->join(['p' => 'participant'], 'p.participant_id=sp.participant_id', ['p.unique_identifier', 'p.institute_name', 'p.department_name', 'p.lab_name', 'p.region', 'p.first_name', 'p.last_name', 'p.address', 'p.city', 'p.mobile', 'p.email', 'p.status', 'province' => 'p.state', 'p.district'])
            ->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.participant_id=p.participant_id', ['pmm.dm_id'])
            ->joinLeft(['dm' => 'data_manager'], 'dm.dm_id=pmm.dm_id', ['dm.institute', 'dataManagerFirstName' => 'dm.first_name', 'dataManagerLastName' => 'dm.last_name'])
            ->joinLeft(['c' => 'countries'], 'c.id=p.country', ['iso_name'])
            ->joinLeft(['st' => 'r_site_type'], 'st.r_stid=p.site_type', ['st.site_type'])
            ->joinLeft(['en' => 'enrollments'], 'en.participant_id=p.participant_id', ['en.enrolled_on'])
            ->where('s.shipment_id = ?', $shipmentId)
            ->group(['sp.map_id']);
        if ($scopedDmId !== null) {
            $sql = $sql
                ->where('pmm.dm_id = ?', $scopedDmId);
        }
        return $this->db->fetchAll($sql);
    }
    private function getParticipantResponse($mapId)
    {

        $responseQuery = $this->db->select()->from(['rrdts' => 'response_result_dts'])
            ->joinLeft(['tk1' => 'r_testkitnames'], 'tk1.TestKitName_ID=rrdts.test_kit_name_1', ['testKitName1' => 'tk1.TestKit_Name'])
            ->joinLeft(['tk2' => 'r_testkitnames'], 'tk2.TestKitName_ID=rrdts.test_kit_name_2', ['testKitName2' => 'tk2.TestKit_Name'])
            ->joinLeft(['tk3' => 'r_testkitnames'], 'tk3.TestKitName_ID=rrdts.test_kit_name_3', ['testKitName3' => 'tk3.TestKit_Name'])
            ->joinLeft(['r' => 'r_possibleresult'], 'r.id=rrdts.test_result_1', ['testResult1' => 'r.response'])
            ->joinLeft(['rp' => 'r_possibleresult'], 'rp.id=rrdts.test_result_2', ['testResult2' => 'rp.response'])
            ->joinLeft(['rpr' => 'r_possibleresult'], 'rpr.id=rrdts.test_result_3', ['testResult3' => 'rpr.response'])
            ->joinLeft(['rpr1' => 'r_possibleresult'], 'rpr1.id=rrdts.repeat_test_result_1', ['repeatTestResult1' => 'rpr1.response'])
            ->joinLeft(['rpr2' => 'r_possibleresult'], 'rpr2.id=rrdts.repeat_test_result_2', ['repeatTestResult2' => 'rpr2.response'])
            ->joinLeft(['rpr3' => 'r_possibleresult'], 'rpr3.id=rrdts.repeat_test_result_3', ['repeatTestResult3' => 'rpr3.response'])
            ->joinLeft(['fr' => 'r_possibleresult'], 'fr.id=rrdts.reported_result', ['finalResult' => 'fr.response'])
            ->joinLeft(['rtrifr' => 'r_possibleresult'], 'rtrifr.id=rrdts.dts_rtri_reported_result', ['rtrifinalResult' => 'rtrifr.response'])
            ->where('rrdts.shipment_map_id = ?', $mapId);
        return $this->db->fetchAll($responseQuery);
    }
    private function getShipmentReferenceResults($shipmentId)
    {

        $referenceResultsQuery = $this->db->select()->from(['refRes' => 'reference_result_dts'], ['refRes.sample_label', 'sample_id', 'refRes.sample_score', 'refRes.dts_rtri_reference_result'])
            ->joinLeft(['r' => 'r_possibleresult'], 'r.id=refRes.reference_result', ['referenceResult' => 'r.response'])
            ->joinLeft(['rtri' => 'r_possibleresult'], 'rtri.id=refRes.dts_rtri_reference_result', ['rtriReferenceResult' => 'rtri.response'])
            ->where('refRes.shipment_id = ?', $shipmentId);
        $refResult = $this->db->fetchAll($referenceResultsQuery);
        if (!empty($refResult)) {
            foreach ($refResult as $key => $refRes) {
                $refDtsQuery = $this->db->select()->from(['refDts' => 'reference_dts_rapid_hiv'], ['refDts.lot_no', 'refDts.expiry_date', 'refDts.result'])
                    ->joinLeft(['r' => 'r_possibleresult'], 'r.id=refDts.result', ['referenceKitResult' => 'r.response'])
                    ->joinLeft(['tk' => 'r_testkitnames'], 'tk.TestKitName_ID=refDts.testkit', ['testKitName' => 'tk.TestKit_Name'])
                    ->where('refDts.shipment_id = ?', $shipmentId)
                    ->where('refDts.sample_id = ?', $refRes['sample_id']);
                $refResult[$key]['kitReference'] = $this->db->fetchAll($refDtsQuery);
            }
        }

        return $refResult;
    }

    private function getResultCodeFromId($resultId)
    {
        if ($resultId == null || $resultId == '') {
            return '-';
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()->from('r_possibleresult', ['result_code'])->where('id = ?', $resultId);
        return $db->fetchOne($query) ?? '-';
    }

    /**
     * Check if test result (Result-1) is consistent with reported interpretation.
     * For Myanmar Screening: REACTIVE test → must report POSITIVE/REACTIVE
     *                        NONREACTIVE test → must report NEGATIVE/NONREACTIVE
     * @param string $testResultCode Result code from test_result_1 (R, NR, etc.)
     * @param string $reportedResultCode Result code from reported_result (P, N, R, NR, etc.)
     */
    private function isTestResultConsistentWithReported(string $testResultCode, string $reportedResultCode): bool
    {
        // REACTIVE test (R) is consistent with POSITIVE (P) or REACTIVE (R)
        if ($testResultCode === 'R') {
            return in_array($reportedResultCode, ['P', 'R']);
        }
        // NONREACTIVE test (NR) is consistent with NEGATIVE (N) or NONREACTIVE (NR)
        if ($testResultCode === 'NR') {
            return in_array($reportedResultCode, ['N', 'NR']);
        }
        // For other cases (invalid, etc.), consider consistent
        return true;
    }

    public function addSampleNameInArray($shipmentId, $headings)
    {
        foreach ($this->getSampleLabels($shipmentId) as $label) {
            $headings[] = $label;
        }
        return $headings;
    }

    private function getSampleLabels($shipmentId)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()->from('reference_result_dts', ['sample_label'])
            ->where('shipment_id = ?', $shipmentId)->order('sample_id');
        $result = $db->fetchAll($query);
        return array_column($result, 'sample_label');
    }

    private function appendSampleLabels(array $headings, array $sampleLabels): array
    {
        foreach ($sampleLabels as $label) {
            $headings[] = $label;
        }
        return $headings;
    }

    // Returns an array:
    // [
    //   'algoResult' => 'Pass'|'Fail',
    //   'scorePct' => float,            // e.g. 0.5 for Myanmar, else 0
    //   'sypAlgoResult' => 'Pass'|'Fail'|null,
    //   'rtriAlgoResult' => 'Pass'|'Fail'|null,
    //   'failureReason' => array<array{warning:string, correctiveAction:string}>,
    //   'correctiveActionList' => int[]
    // ]
    private function evaluateAlgorithm(
        array $attributes,
        // Nullable: a plain DTS shipment with no national algorithm has dtsSchemeType = null
        // (see evaluateSingleShipment, line ~45). null falls through every scheme-specific
        // branch below to the standard path, exactly like 'standard'. Without ?, a standard
        // shipment throws a TypeError here and the whole evaluation aborts (job marked failed,
        // shipment stuck in 'processing').
        ?string $dtsSchemeType,
        array $result,                            // full $result row (for sample_label + RTRI fields)
        ?string $result1,
        ?string $result2,
        ?string $result3,
        ?string $reportedResultCode,
        ?string $expectedResultCode,
        int $noOfTestsInPanel = 0,
        string $repeatResult1 = '-',
        string $repeatResult2 = '-',
        bool $isScreening = false,
        bool $isConfirmatory = false,
        bool $rtriEnabled = false,
        bool $syphilisEnabled = false,
        ?string $syphilisResult = null,
        ?string $reportedSyphilisResultCode = null,
        array $correctiveActions = [],
        array $possibleRecencyResults = [],
        bool $requireTest3 = false
    ): array {
        $out = [
            'algoResult' => 'Fail',
            'scorePct' => 0.0,
            'sypAlgoResult' => null,
            'rtriAlgoResult' => null,
            'failureReason' => [],
            'correctiveActionList' => [],
        ];

        // Vietnam (NIHE): tier-aware + sample-type-aware qualitative evaluation.
        // MUST run before the generic screening short-circuit below, because Vietnam
        // screening needs an active "never conclude Positive" check, not a skip-and-pass.
        if ($dtsSchemeType === 'vietnam' || ($attributes['algorithm'] ?? '') === 'vietnamNationalDtsAlgo') {
            $this->algoVietnam(
                $result,
                $result1,
                $result2,
                $result3,
                $repeatResult1,
                $reportedResultCode,
                $expectedResultCode,
                $isScreening,
                $out
            );
            return $out;
        }

        // Screening: no algorithm check
        if ($isScreening) {
            $out['algoResult'] = 'Pass';
            return $out;
        }

        // Confirmatory / updated-3-tests
        if ((isset($dtsSchemeType) && $dtsSchemeType === 'updated-3-tests') || $isConfirmatory) {

            $this->checkAlgorithmRules(
                $requireTest3 ? Pt_Evaluation_Dts_Algorithm::ThreeTestsRequireTest3 : Pt_Evaluation_Dts_Algorithm::ThreeTests,
                $result,
                [
                    'test1' => $this->normalizeAlgoResult($result1),
                    'test2' => $this->normalizeAlgoResult($result2),
                    'test3' => $this->normalizeAlgoResult($result3),
                    'repeat1' => $this->normalizeAlgoResult($repeatResult1),
                ],
                match (true) {
                    $reportedResultCode === 'P' => 'P',
                    $reportedResultCode === 'N' => 'N',
                    $this->isIndeterminateFinalCode($reportedResultCode) => 'IND',
                    default => (string) $reportedResultCode,
                },
                $out
            );

            // Optional RTRI check (only if enabled & sample allowed)
            if ($rtriEnabled && (($result['dts_rtri_is_editable'] ?? '') === 'yes')) {
                $this->algoRTRI($result, $possibleRecencyResults, $out);
            }
            return $out;
        }

        // Serial and parallel do not check the final result.
        elseif (in_array($attributes['algorithm'] ?? '', ['serial', 'parallel'], true)) {
            $this->checkAlgorithmRules(
                Pt_Evaluation_Dts_Algorithm::from($attributes['algorithm']),
                $result,
                ['test1' => (string) $result1, 'test2' => (string) $result2, 'test3' => (string) $result3],
                '',
                $out
            );
            return $out;
        }

        // Sierra Leone
        elseif ($dtsSchemeType === 'sierraLeone' || ($attributes['algorithm'] ?? '') === 'sierraLeoneNationalDtsAlgo') {
            $this->checkAlgorithmRules(
                Pt_Evaluation_Dts_Algorithm::SierraLeone,
                $result,
                ['test1' => (string) $result1, 'test2' => (string) $result2, 'test3' => (string) $result3],
                match ($reportedResultCode) {
                    'P', 'R' => 'P',
                    'N' => 'N',
                    'I' => 'IND',
                    default => (string) $reportedResultCode,
                },
                $out
            );
            return $out;
        }

        // Cote d'Ivoire
        elseif ($dtsSchemeType === 'cotedivoire' || ($attributes['algorithm'] ?? '') === 'cotedivoireNationalDtsAlgo') {
            $this->checkAlgorithmRules(
                Pt_Evaluation_Dts_Algorithm::CoteDivoire,
                $result,
                ['test1' => (string) $result1, 'test2' => (string) $result2, 'test3' => (string) $result3, 'repeat1' => $repeatResult1],
                // Côte d'Ivoire reports a positive as the HIV type.
                in_array(strtoupper(trim((string) $reportedResultCode)), ['VIH1', 'VH1', 'VIH2', 'VH2', 'VIH1&2', 'VH1&2', 'P'], true)
                    ? 'P'
                    : $this->exactFinal($reportedResultCode),
                $out
            );
            return $out;
        }

        // Myanmar (50% score weight if algorithm right)
        elseif ($dtsSchemeType === 'myanmar' || ($attributes['algorithm'] ?? '') === 'myanmarNationalDtsAlgo') {
            $this->algoMyanmar(
                $result,
                $result1,
                $result2,
                $result3,
                $expectedResultCode,
                $reportedResultCode,
                $correctiveActions,
                $out
            );
            return $out;
        }

        // Malawi
        elseif ($dtsSchemeType === 'malawi' || ($attributes['algorithm'] ?? '') === 'malawiNationalDtsAlgo') {
            $this->checkAlgorithmRules(
                $noOfTestsInPanel === 3 ? Pt_Evaluation_Dts_Algorithm::MalawiThreeTestPanel : Pt_Evaluation_Dts_Algorithm::Malawi,
                $result,
                [
                    'test1' => $this->normalizeAlgoResult($result1),
                    'test2' => $this->normalizeAlgoResult($result2),
                    'test3' => $this->normalizeAlgoResult($result3),
                    'repeat1' => $this->normalizeAlgoResult($repeatResult1),
                ],
                $this->exactFinal($reportedResultCode),
                $out
            );
            return $out;
        }

        // Ghana (+ optional syphilis)
        elseif ($dtsSchemeType === 'ghana') {
            if ($syphilisEnabled) {
                $out['sypAlgoResult'] = $this->algoGhanaSyphilis($syphilisResult, $reportedSyphilisResultCode);
            }
            $this->checkAlgorithmRules(
                Pt_Evaluation_Dts_Algorithm::Ghana,
                $result,
                [
                    'test1' => (string) $result1,
                    'test2' => (string) $result2,
                    'test3' => (string) $result3,
                    'repeat1' => $repeatResult1,
                    'repeat2' => $repeatResult2,
                ],
                $this->exactFinal($reportedResultCode),
                $out
            );
            return $out;
        }

        // Default: Fail with standard warning
        $this->warningForAlgo($out, $result);
        return $out;
    }

    /**
     * Fails the sample on an algorithm that is not written as rules yet. The message
     * says only that the algorithm was not followed.
     *
     * @param array<string, mixed> $result the response row for the sample
     */
    private function warningForAlgo(array &$out, array $result): void
    {
        $action = Pt_Evaluation_Dts_CorrectiveAction::FollowNationalAlgorithm;
        $out['algoResult'] = 'Fail';
        $out['failureReason'][] = Pt_Evaluation_FailureReason::dts(
            Pt_Evaluation_Dts_Reason::AlgorithmNotFollowed,
            ['sample' => (string) ($result['sample_label'] ?? '')],
            $action
        );
        $out['correctiveActionList'][] = $action->value;
    }

    /**
     * Checks a sample against an algorithm written as rules, and records each problem
     * with the corrective action that answers it.
     *
     * @param array<string, mixed> $result the response row for the sample
     * @param array<string, string> $tests result code by test (test1, test2, test3, repeat1)
     * @param string $final the reported final result as P, N or IND
     */
    private function checkAlgorithmRules(
        Pt_Evaluation_Dts_Algorithm $algorithm,
        array $result,
        array $tests,
        string $final,
        array &$out
    ): void {
        $feedback = Pt_Evaluation_Dts_AlgorithmCheck::feedback($algorithm, $tests, $final, (string) ($result['sample_label'] ?? ''));
        $out['algoResult'] = $feedback['pass'] ? 'Pass' : 'Fail';
        array_push($out['failureReason'], ...$feedback['items']);
        array_push($out['correctiveActionList'], ...$feedback['actions']);
    }

    /**
     * Vietnam feedback line: attaches an NIHE recommendation for one sample to
     * $out['failureReason']. The item stores the recommendation's ID, so the report shows
     * it in the reader's language, and its English text. Sets the verdict to Fail when $fail
     * is true; otherwise leaves it (Pass branches carry acceptable-with-note feedback).
     */
    private function vietnamFeedback(array &$out, string $sampleLabel, ?Pt_Evaluation_Dts_CorrectiveAction $note, bool $fail = false): void
    {
        if ($fail) {
            $out['algoResult'] = 'Fail';
        }
        // No note is meaningful: the NIHE workbook leaves the Feedback column blank for
        // combinations the laboratory got right, so nothing must be printed for that sample.
        if ($note === null) {
            return;
        }
        $out['failureReason'][] = [
            'warning' => Pt_Commons_MiscUtility::escapeHtml($sampleLabel),
            'correctiveAction' => $note->action(),
            'correctiveActionId' => $note->value,
        ];
    }

    /**
     * True when none of the performed tests came out Reactive or Weak Reactive — i.e. the
     * participant missed the sample entirely. Gates the Vietnam peer-consensus exemption,
     * which NIHE defines only for a participant reporting Non Reactive on a diluted sample.
     */
    private function vietnamMissedWeakPositive(?string ...$testResults): bool
    {
        $codes = array_map(
            static fn ($r) => strtoupper(trim((string) $r)),
            $testResults
        );
        return empty(array_intersect(['R', 'WR'], $codes));
    }

    /**
     * The final result as P, N or IND for an algorithm that matches exact codes, where
     * Indeterminate is 'I'. Any other code, 'IND' included, becomes a value that no
     * algorithm gives.
     */
    private function exactFinal(?string $code): string
    {
        return match ($code) {
            'P' => 'P',
            'N' => 'N',
            'I' => 'IND',
            default => 'code:' . $code,
        };
    }

    /**
     * Whether a DTS final-result code means Indeterminate or Inconclusive. Matched on the
     * response label because the codes drift between instances: Indeterminate is 'I' on
     * some databases and 'IND' on others, where 'I' is Invalid.
     */
    private function isIndeterminateFinalCode(?string $code): bool
    {
        if ($code === null || $code === '' || $code === '-') {
            return false;
        }
        static $codes = null;
        $codes ??= $this->db->fetchCol(
            $this->db->select()
                ->from('r_possibleresult', ['result_code'])
                ->where('scheme_id = ?', 'dts')
                ->where('scheme_sub_group = ?', 'DTS_FINAL')
                ->where('UPPER(response) IN (?)', ['INDETERMINATE', 'INCONCLUSIVE'])
        );
        return in_array($code, $codes, true);
    }

    private function normalizeAlgoResult(?string $result): string
    {
        return (in_array(trim(strtolower($result)), [null, '', 'x', 'n/a'], true)) ? '-' : $result;
    }

    /**
     * Vietnam (NIHE) HIV serology — qualitative Acceptable/Unacceptable.
     *
     * Tier-aware: a screening lab may run up to three tests but must NEVER conclude
     * Positive (it refers reactive samples as Inconclusive/Indeterminate); a confirmatory
     * lab must run all three tests to conclude Positive. Sample-type-aware: diluted samples
     * are weak-positive, so Indeterminate — or a carefully-interpreted Positive — is expected.
     *
     * Sets $out['algoResult'] Pass/Fail; the presentation layer relabels Pass→Acceptable,
     * Fail→Unacceptable, excluded→Not Evaluated. Peer-consensus for diluted samples reported
     * on a non-reference test kit is handled in the post-deadline pass, not here.
     * Spec (kept out of repo): ~/Downloads/VIETNAM/vietnam-dts-algorithm.md
     *
     * Codes: tests R/WR/NR/IND/-, final N/P/IND(Indeterminate)/INC(Inconclusive), reference N/P.
     */
    private function algoVietnam(
        array $result,
        ?string $result1,
        ?string $result2,
        ?string $result3,
        ?string $repeatResult1,
        ?string $reportedResultCode,
        ?string $expectedResultCode,
        bool $isScreening,
        array &$out
    ) {
        $t1 = $this->normalizeAlgoResult($result1);
        $t2 = $this->normalizeAlgoResult($result2);
        $t3 = $this->normalizeAlgoResult($result3);
        $r1 = $this->normalizeAlgoResult($repeatResult1);
        // Final-interpretation codes (r_possibleresult DTS_FINAL): N, P, INC (Inconclusive),
        // and I = Indeterminate (long-existing id 6 — NOT 'IND'; 'IND' is the test-level
        // Indeterminate, DTS_TEST id 52, which appears in $t1/$t2/$t3, never here).
        $final = strtoupper(trim((string) $reportedResultCode)); // N / P / I (Indeterminate) / INC
        $ref   = strtoupper(trim((string) $expectedResultCode)); // N / P

        // NIHE treats Inconclusive and Indeterminate as interchangeable final interpretations —
        // both mean "cannot conclude, refer onward". They stay two separate options for the
        // participant to pick from, but every rule below must accept either, so canonicalise
        // INC to I here and compare against I alone from this point on.
        if ($final === 'INC') {
            $final = 'I';
        }
        $diluted = in_array(
            strtolower(trim((string) ($result['is_sample_diluted'] ?? ''))),
            ['yes', '1', 'true'],
            true
        );
        $sampleLabel = $result['sample_label'] ?? '';

        $tests       = array_values(array_filter([$t1, $t2, $t3], static fn ($t) => $t !== '-'));
        $testsDone   = count($tests);
        $anyReactive = (bool) array_intersect(['R', 'WR'], $tests);
        $hasWeak     = in_array('WR', $tests, true);
        // "Follow MOH HIV testing strategy" is not a catch-all remark, and the two tiers use it
        // differently. Confirmatory: only when the laboratory carried on testing after a
        // non-reactive Test 1 — a reactive Test 1 justifies the further tests (workbook rows
        // 8-13). Screening: whenever the laboratory ran more than one test, reactive or not,
        // diluted or not (NIHE, Sep 2026). A lab that stopped where it should have gets no
        // remark at all. (Too FEW tests on a positive is handled in the failure branches below.)
        $extraTesting = $testsDone > 1 && $t1 === 'NR';

        // NIHE recommendation/feedback wording (workbook Feedback/Note/Recommendation columns).
        // The wording lives in Pt_Evaluation_Dts_CorrectiveAction.
        $FOLLOW_MOH    = Pt_Evaluation_Dts_CorrectiveAction::FollowMohStrategy;
        $T1_NOTE       = Pt_Evaluation_Dts_CorrectiveAction::Test1Unacceptable;
        $INTERPRET_WP  = Pt_Evaluation_Dts_CorrectiveAction::InterpretWeakPositive;
        $CHECK_WR      = Pt_Evaluation_Dts_CorrectiveAction::CheckWeakReactive;
        $REVIEW_KIT    = Pt_Evaluation_Dts_CorrectiveAction::ReviewKitInterpretation;
        $REVIEW_SAMPLE = Pt_Evaluation_Dts_CorrectiveAction::ReviewSampleHandling;
        $REFER_CONF    = Pt_Evaluation_Dts_CorrectiveAction::ReferToConfirmationLab;
        $SCREEN_NO_POS = Pt_Evaluation_Dts_CorrectiveAction::ScreeningMustNotConcludePositive;

        $screeningMoh = $testsDone > 1 ? $FOLLOW_MOH : null;

        $labComment = strtolower(trim((string) ($result['lab_comment'] ?? '')));

        if ($isScreening) {
            // 1. A screening lab must never conclude Positive.
            if ($final === 'P') {
                $this->vietnamFeedback($out, $sampleLabel, $SCREEN_NO_POS, true);
                return;
            }
            // 2. A positive sample (or any reactive test) reported as Negative fails.
            if ($final === 'N' && ($ref === 'P' || $anyReactive)) {
                $this->vietnamFeedback($out, $sampleLabel, $REVIEW_KIT, true);
                return;
            }
            // 3. Correctly-called Negative -> MOH remark if more than one test was run.
            if ($ref === 'N' && $final === 'N') {
                $out['algoResult'] = 'Pass';
                $this->vietnamFeedback($out, $sampleLabel, $screeningMoh);
                return;
            }
            // 4. Inconclusive/Indeterminate is the right call. Without the "Sent for
            //    confirmation" comment it is still Acceptable, but the lab is told to refer the
            //    sample (criterion #3, as revised by NIHE Sep 2026; workbook rows 14, 20, 24).
            if ($final === 'I') {
                $out['algoResult'] = 'Pass';
                $this->vietnamFeedback(
                    $out,
                    $sampleLabel,
                    $labComment === 'sent_for_confirmation' ? $screeningMoh : $REFER_CONF
                );
                return;
            }
            $this->vietnamFeedback($out, $sampleLabel, $REVIEW_KIT, true);
            return;
        }

        // Confirmatory — Negative reference: the final must resolve to Negative (intermediate
        // reactivity is fine as long as the workup lands on Negative).
        if ($ref === 'N') {
            if ($final === 'N') {
                $out['algoResult'] = 'Pass';
                // Reactive Test 1 on a true-negative sample: acceptable final, but flag Test 1
                // — unless the lab repeated Test 1 and it came out non-reactive, which is the
                // correction the remark would have asked for (workbook rows 8, 10, 11, 13).
                // With Test 1 in order, the only remark due is the MOH nudge, and only when
                // the lab kept testing past a non-reactive Test 1.
                $t1Flagged = in_array($t1, ['R', 'WR'], true) && $r1 !== 'NR';
                $note = $t1Flagged
                    ? $T1_NOTE
                    : ($extraTesting ? $FOLLOW_MOH : null);
                $this->vietnamFeedback($out, $sampleLabel, $note);
                return;
            }
            $this->vietnamFeedback($out, $sampleLabel, $REVIEW_KIT, true);
            return;
        }

        // Positive reference — reporting Negative misses a positive.
        if ($final === 'N') {
            $this->vietnamFeedback($out, $sampleLabel, $REVIEW_SAMPLE, true);
            return;
        }

        if (!$diluted) {
            // Non-diluted positive: concluding Positive requires all three tests; a clear
            // positive must not be under-called as Indeterminate.
            if ($final === 'P' && $testsDone >= 3) {
                $out['algoResult'] = 'Pass';
                $note = $hasWeak ? $CHECK_WR : null;
                $this->vietnamFeedback($out, $sampleLabel, $note);
                return;
            }
            // Indeterminate under-call -> check the weak-reactive, but only if one was
            // actually reported (workbook row 18 leaves it blank); else (e.g. only 2 tests) MOH.
            $note = ($final === 'I')
                ? ($hasWeak ? $CHECK_WR : null)
                : $FOLLOW_MOH;
            $this->vietnamFeedback($out, $sampleLabel, $note, true);
            return;
        }

        // Diluted positive (weak positive expected). Participant assumed on the reference kit;
        // non-reference-kit peer-consensus is evaluated post-deadline.
        if ($testsDone >= 3) {
            // With a weak-reactive present, both Positive and Indeterminate/Inconclusive are
            // acceptable; when all three are strongly reactive, that is an under-call.
            if (in_array($final, $hasWeak ? ['P', 'I'] : ['P'], true)) {
                $out['algoResult'] = 'Pass';
                // "Interpret weak positive results carefully" only makes sense when the lab
                // actually reported a weak reactive; three strong reactives called Positive is
                // simply correct and the workbook leaves the Feedback column blank.
                $note = ($final === 'P' && $hasWeak) ? $INTERPRET_WP : null;
                $this->vietnamFeedback($out, $sampleLabel, $note);
                return;
            }
            $this->vietnamFeedback($out, $sampleLabel, null, true);
            return;
        }

        // Fewer than three tests on a diluted positive: only Indeterminate/Inconclusive works.
        if ($final === 'I') {
            $out['algoResult'] = 'Pass';
            $this->vietnamFeedback($out, $sampleLabel, null);
            return;
        }
        $this->vietnamFeedback($out, $sampleLabel, $FOLLOW_MOH, true);
    }

    /** RTRI rule-check, only sets rtriAlgoResult; leaves HIV algo as-is */
    private function algoRTRI(array $result, array $possibleRecencyResults, array &$out)
    {
        $control = $result['dts_rtri_control_line'] ?? '';
        $verify = $result['dts_rtri_diagnosis_line'] ?? '';
        $longterm = $result['dts_rtri_longterm_line'] ?? '';
        $refRes = $result['dts_rtri_reference_result'] ?? null;

        $r = 'Pass'; // optimistic; fail on rule breaks

        // basic invalids
        if ((empty($control) && empty($verify) && empty($longterm)) || $control === 'absent') {
            $r = 'Fail';
        }

        if ($refRes === ($possibleRecencyResults['N'] ?? null)) {
            if (!($control === 'present' && $verify === 'absent' && $longterm === 'absent')) {
                $r = 'Fail';
            }
        } elseif ($refRes === ($possibleRecencyResults['R'] ?? null)) {
            if (!($control === 'present' && $verify === 'present' && $longterm === 'absent')) {
                $r = 'Fail';
            }
        } elseif ($refRes === ($possibleRecencyResults['LT'] ?? null)) {
            if (!($control === 'present' && $verify === 'present' && $longterm === 'present')) {
                $r = 'Fail';
            }
        }

        $out['rtriAlgoResult'] = $r;
    }

    /** Myanmar (sets 50% score if algorithm is right) */
    private function algoMyanmar(
        array $result,
        ?string $result1,
        ?string $result2,
        ?string $result3,
        ?string $expectedResultCode,
        ?string $reportedResultCode,
        array $correctiveActions,
        array &$out
    ) {
        $pass = false;

        if ($result1 === 'NR' && $result2 === '-' && $result3 === '-' && $expectedResultCode === 'N' && $reportedResultCode === 'N') {
            $pass = true;
        } elseif ($result1 === 'R' && $result2 === 'R' && in_array($result3, ['R', '-'], true) && $expectedResultCode === 'P' && $reportedResultCode === 'P') {
            $pass = true;
        } elseif ($result1 === 'R' && $result2 === 'R' && $result3 === 'R' && $expectedResultCode === 'R' && $reportedResultCode === 'R') {
            $pass = true;
        } elseif ($result1 === 'R' && $result2 === 'NR' && $result3 === 'NR' && $expectedResultCode === 'N' && $reportedResultCode === 'N') {
            $pass = true;
        } elseif ($result1 === 'R' && $result2 === 'NR' && $result3 === 'R' && $expectedResultCode === 'I' && $reportedResultCode === 'I') {
            $pass = true;
        } elseif ($result1 === 'R' && $result2 === 'R' && $result3 === 'NR' && in_array($expectedResultCode, ['P', 'I'], true) && $reportedResultCode === $expectedResultCode) {
            $pass = true;
        }

        if ($pass) {
            $out['algoResult'] = 'Pass';
            $out['scorePct'] = 0.5; // Myanmar rule
            return;
        }
        $this->warningForAlgo($out, $result);
    }

    /** Ghana syphilis mini-check */
    private function algoGhanaSyphilis(?string $syphilisResult, ?string $reportedSyphilisResultCode): ?string
    {
        if ($syphilisResult === null || $reportedSyphilisResultCode === null) {
            return null;
        }
        if ($syphilisResult === 'R' && $reportedSyphilisResultCode === 'P') {
            return 'Pass';
        }
        if ($syphilisResult === 'NR' && $reportedSyphilisResultCode === 'N') {
            return 'Pass';
        }
        return 'Fail';
    }

    public function getDtsPanelSettings($config, array $shipmentAttributes = [], array $participantAttributes = [], ?string $dtsSchemeType = null, ?array $allowedAlgorithms = null): array
    {
        $allowRepeatTests = (isset($config['allowRepeatTests']) && $config['allowRepeatTests'] != '') ? $config['allowRepeatTests'] : 'no';
        $allowRepeatTests = ($allowRepeatTests === 'yes');
        $repeatTest1 = false;
        $testThreeHidden = false;
        $testTwoHidden = false;
        $screeningTest = false;
        $syphilisActive = false;
        $displaySampleConditionFields = false;
        $isThisRetestField = false;

        if ($allowedAlgorithms === null) {
            $allowedAlgorithms = [];
            if (isset($config['allowedAlgorithms'])) {
                $allowedAlgorithms = is_array($config['allowedAlgorithms'])
                    ? $config['allowedAlgorithms']
                    : explode(',', $config['allowedAlgorithms']);
            }
        }
        if ($dtsSchemeType === null) {
            $dtsSchemeType = (isset($config['dtsSchemeType']) && $config['dtsSchemeType'] != '') ? $config['dtsSchemeType'] : 'standard';
        }

        if (isset($participantAttributes['dts_test_panel_type']) && $participantAttributes['dts_test_panel_type'] == 'confirmatory') {
            $testThreeHidden = false;
        } elseif (isset($config['dtsOptionalTest3']) && $config['dtsOptionalTest3'] == 'yes') {
            $testThreeHidden = true;
        }
        if ($dtsSchemeType == 'updated-3-tests') {
            $allowedAlgorithms = ['dts-3-tests'];
            $allowRepeatTests = $repeatTest1 = true;
            $testThreeHidden = false;
            $testTwoHidden = false;
        } elseif ($dtsSchemeType == 'malawi') {
            $displaySampleConditionFields = true;
            $allowRepeatTests = $repeatTest1 = true;
            $testThreeHidden = false;
            $testTwoHidden = false;
        } elseif ($dtsSchemeType == 'myanmar') {
            $testThreeHidden = false;
            $testTwoHidden = false;
        } elseif ($dtsSchemeType == 'ghana') {
            $testThreeHidden = false;
            $testTwoHidden = false;
            if (isset($shipmentAttributes['enableSyphilis']) && $shipmentAttributes['enableSyphilis'] == 'yes') {
                $syphilisActive = true;
                $isThisRetestField = true;
            }
        }

        if (isset($shipmentAttributes['noOfTestsInPanel']) && !empty($shipmentAttributes['noOfTestsInPanel'])) {
            if ($shipmentAttributes['noOfTestsInPanel'] == 2) {
                $testTwoHidden = false;
                $testThreeHidden = true;
            } elseif ($shipmentAttributes['noOfTestsInPanel'] == 3) {
                $testTwoHidden = $testThreeHidden = false;
            }
        }

        if (
            (isset($shipmentAttributes['screeningTest']) && $shipmentAttributes['screeningTest'] == 'yes')
            || (isset($participantAttributes['dts_test_panel_type']) && $participantAttributes['dts_test_panel_type'] === 'screening')
        ) {
            $screeningTest = true;
            // Vietnam (NIHE) screening labs may still run up to three tests — they just
            // can't conclude Positive on their own. Keep all three columns visible for
            // them; the algorithm enforces the tier-specific rules.
            if ($dtsSchemeType !== 'vietnam') {
                $testTwoHidden = true;
                $testThreeHidden = true;
                $allowRepeatTests = $repeatTest1 = false;
                if (isset($participantAttributes['algorithm']) && $participantAttributes['algorithm'] != 'myanmarNationalDtsAlgo') {
                    $allowedAlgorithms = ['screening'];
                }
            }
        }

        $noTest = $testTwoHidden ? 1 : ($testThreeHidden ? 2 : 3);

        return [
            'allowRepeatTests' => $allowRepeatTests,
            'repeatTest1' => $repeatTest1,
            'testThreeHidden' => $testThreeHidden,
            'testTwoHidden' => $testTwoHidden,
            'screeningTest' => $screeningTest,
            'syphilisActive' => $syphilisActive,
            'displaySampleConditionFields' => $displaySampleConditionFields,
            'isThisRetestField' => $isThisRetestField,
            'allowedAlgorithms' => $allowedAlgorithms,
            'dtsSchemeType' => $dtsSchemeType,
            'noTest' => $noTest,
        ];
    }
}
