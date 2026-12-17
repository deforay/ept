<?php

class Admin_EvaluateController extends Zend_Controller_Action
{
    public function init()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $adminSession = new Zend_Session_Namespace('administrators');
        $privileges = explode(',', $adminSession->privileges);
        if (!in_array('analyze-generate-reports', $privileges)) {
            if ($request->isXmlHttpRequest()) {
                // init() returning does not abort ZF1 dispatch; halt so the
                // action never runs for unauthorized XHR callers.
                $this->getResponse()->setHttpResponseCode(403)->sendResponse();
                exit;
            }
            $this->redirect('/admin');
            return;
        }
        /** @var Zend_Controller_Action_Helper_AjaxContext $ajaxContext */
        $ajaxContext = $this->_helper->getHelper('AjaxContext');
        $ajaxContext->addActionContext('index', 'html')
            ->addActionContext('get-shipments', 'html')
            ->addActionContext('update-shipment-comment', 'html')
            ->addActionContext('update-shipment-status', 'html')
            ->addActionContext('delete-dts-response', 'html')
            ->addActionContext('vl-range', 'html')
            ->addActionContext('assay-formats', 'html')
            ->addActionContext('exclude-participant', 'html')
            ->addActionContext('shipment-participants', 'json')
            ->addActionContext('shipment', 'html')
            ->initContext();
        $this->_helper->layout()->pageName = 'analyze';
    }

    public function indexAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $evalService = new Application_Service_Evaluation();
            $evalService->getAllDistributions($params);
        }
        if ($this->hasParam('scheme') && $this->hasParam('showcalc')) {
            $this->view->showcalc = ($this->_getParam('showcalc'));
            $this->view->scheme = $this->_getParam('scheme');
        }
        // On normal page load (not the DataTables AJAX POST), surface shipments whose
        // scores are out of date because responses arrived after they were evaluated.
        // Only for admins with 'config-ept' — the re-evaluate endpoint enforces that
        // privilege, so there's no point nudging someone who can't act on it.
        if (!$request->isPost()) {
            $adminSession = new Zend_Session_Namespace('administrators');
            $privileges = $adminSession->privileges ? explode(',', $adminSession->privileges) : [];
            if (in_array('config-ept', $privileges, true)) {
                $this->view->staleShipments = (new Application_Service_Evaluation())->getShipmentsNeedingReEvaluation();
            }
            $this->view->schemeList = (new Application_Service_Schemes())->getAllSchemes();

            // Ranges were just changed on a shipment: offer to re-score it, reusing the same
            // nudge and queueing endpoint as the scheme settings pages. Read once and cleared,
            // so it fires on the redirect that follows the change, not on later visits.
            $nudge = new Zend_Session_Namespace('rangeReEval');
            $nudgeShipmentId = (int) ($nudge->shipmentId ?? 0);
            unset($nudge->shipmentId);
            if ($nudgeShipmentId > 0) {
                $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                $schemeType = $db->fetchOne(
                    $db->select()->from('shipment', ['scheme_type'])->where('shipment_id = ?', $nudgeShipmentId)
                );
                if (!empty($schemeType)) {
                    $this->view->reEvalScheme = $schemeType;
                    $this->view->reEvalShipmentIds = [$nudgeShipmentId];
                    $this->view->reEvalReason = 'ranges';
                }
            }
        }
    }

    public function getShipmentsAction()
    {
        if ($this->hasParam('did')) {
            $id = (int)($this->_getParam('did'));
            // $userConfig = ($this->_getParam('userConfig'));
            $evalService = new Application_Service_Evaluation();
            $this->view->shipments = $shipment = $evalService->getShipments($id);
            if (isset($shipment) && !empty($shipment)) {
                $this->view->shipmentStatus = $evalService->getReportStatus($shipment[0]['shipment_id'], 'generateReport', true);
            }
            // Per-shipment "needs re-evaluation" flags — the same set the page banner uses —
            // so each row can show a subtle badge when its scores are out of date.
            $needsReEval = [];
            foreach ($evalService->getShipmentsNeedingReEvaluation() as $r) {
                $needsReEval[(int) $r['shipment_id']] = true;
            }
            $this->view->needsReEval = $needsReEval;
        } else {
            $this->view->shipments = false;
        }
    }

    /**
     * Queue an evaluation from the Evaluate or Re-Evaluate button. POST only.
     *
     * A shipment with manual overrides is not queued at once. The answer carries
     * the dialog that lists them, and the page sends the request again with
     * overridesReviewed=1 and clearOverrides[], the map ids of the labs to
     * evaluate again. The job keeps every other override.
     */
    public function scheduleEvaluationAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost() || !$this->hasParam('sid')) {
            $this->getResponse()->setHttpResponseCode(400);
            echo 0;
            return;
        }
        // init() checks the privilege too, but a ZF1 init() does not always stop the action.
        $adminSession = new Zend_Session_Namespace('administrators');
        $privileges = $adminSession->privileges ? explode(',', (string) $adminSession->privileges) : [];
        if (!in_array('analyze-generate-reports', $privileges, true)) {
            $this->getResponse()->setHttpResponseCode(403);
            echo json_encode(['busy' => true, 'canReplace' => false, 'message' => Pt_Commons_TranslateUtility::safeTranslate('You do not have permission to evaluate shipments.')]);
            return;
        }

        $shipmentId = (int) base64_decode((string) $this->_getParam('sid'));
        $replace = (string) $this->_getParam('replace', '') === '1';
        $evalService = new Application_Service_Evaluation();

        // Ask about overrides only when the job can be queued, and before another
        // job is stopped for it: a Cancel in the dialog must leave everything as it was.
        $refusal = $evalService->evaluationRefusal($shipmentId, $replace);
        if ($refusal !== null) {
            echo json_encode($refusal);
            return;
        }

        if ((string) $this->_getParam('overridesReviewed', '') !== '1') {
            $overrides = $evalService->manualOverridesForReview($shipmentId);
            if ($overrides !== []) {
                $this->view->overrides = $overrides;
                echo json_encode([
                    'overrides' => true,
                    'title' => Pt_Commons_TranslateUtility::safeTranslate('Re-evaluate the shipment?'),
                    'html' => $this->view->render('evaluate/keep-overrides-dialog.phtml'),
                    'confirm' => Pt_Commons_TranslateUtility::safeTranslate('Re-evaluate'),
                    'cancel' => Pt_Commons_TranslateUtility::safeTranslate('Cancel'),
                ]);
                return;
            }
            $clearOverrides = [];
        } else {
            $clearOverrides = $evalService->validOverrideClearList($shipmentId, $this->_getParam('clearOverrides'));
            if ($clearOverrides === null) {
                $this->getResponse()->setHttpResponseCode(400);
                echo json_encode(['busy' => true, 'canReplace' => false, 'message' => Pt_Commons_TranslateUtility::safeTranslate('A lab you chose is not in this shipment. Reload the page, then try again.')]);
                return;
            }
        }

        $result = $evalService->scheduleEvaluation($shipmentId, false, $replace, $clearOverrides);
        // A busy shipment answers with JSON for the page to show (see reports.js).
        echo is_array($result) ? json_encode($result) : (int) $result;
    }

    /**
     * Cancel the evaluation or report job queued or running for a shipment, from
     * the Cancel button on its row. POST only.
     */
    public function cancelShipmentJobAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost() || !$this->hasParam('sid')) {
            $this->getResponse()->setHttpResponseCode(400);
            $this->_helper->json(['ok' => false, 'message' => 'Bad request']);
            return;
        }
        $shipmentId = (int) base64_decode((string) $this->_getParam('sid'));
        // The job the confirmed question was about. The Cancel and Stop buttons always
        // send it. The service refuses when the active job is a different one.
        $expected = null;
        if ($this->hasParam('kind')) {
            $expected = [
                'kind' => (string) $this->_getParam('kind'),
                'id' => (int) $this->_getParam('jobId'),
                'state' => (string) $this->_getParam('state'),
                'run' => (string) $this->_getParam('run'),
            ];
        }
        $this->_helper->json((new Application_Service_Evaluation())->cancelShipmentJob($shipmentId, $expected));
    }

    public function shipmentAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->hasParam('sid')) {
            $this->redirect('/admin/evaluate/');
            return;
        }

        $id = (int)base64_decode($this->_getParam('sid'));
        $override = '';
        if ($this->hasParam('override')) {
            $decoded = base64_decode($this->_getParam('override'));
            if ($decoded === 'yes' || $decoded === 'no') {
                $override = $decoded;
            }
        }
        $evalService = new Application_Service_Evaluation();

        // Evaluation ends when the shipment is finalized. An old link (a
        // notification, a bookmark, a stale tab) opens the finalized shipment
        // page instead. scheduleEvaluation() refuses a finalized shipment too, for
        // a Re-evaluate POST from a tab that was open before finalization.
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $status = $db->fetchOne($db->select()->from('shipment', ['status'])->where('shipment_id = ?', $id));
        if ($status === 'finalized') {
            if ($request->isPost()) {
                $this->getResponse()->setHttpResponseCode(409);
                $this->_helper->json(['sEcho' => (int) $this->_getParam('sEcho', 0), 'iTotalRecords' => 0, 'iTotalDisplayRecords' => 0, 'aaData' => []]);
                return;
            }
            $this->redirect('/reports/finalize/view-finalized-shipment/sid/' . base64_encode((string) $id));
            return;
        }

        if ($request->isPost()) {
            // DataTables AJAX call — read-only, paginated; echoes JSON and returns.
            // IMPORTANT: disable layout + view render BEFORE anything else runs here.
            // Without this, Zend still renders shipment.phtml (this same view) and the
            // admin layout after the JSON is echoed, appending a huge HTML blob to the
            // response body and breaking $.ajax({ dataType: "json" }) parsing on the client.
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();

            $adminSession = new Zend_Session_Namespace('administrators');
            $privileges = $adminSession->privileges ? explode(',', $adminSession->privileges) : [];
            $params = $this->getAllParams();
            $evalService->getEvaluateShipmentParticipantsForDataTable($id, $params, $override, $privileges);
            return;
        }

        $reEvaluate = false;
        if ($this->hasParam('re')) {
            if (base64_decode($this->_getParam('re')) == 'yes') {
                $reEvaluate = true;
            }
        }

        $this->view->override = $override;
        $this->view->id = $this->_getParam('sid');
        $participants = new Application_Service_Participants();

        $this->view->shipmentId = $id;
        $this->view->countries = $participants->getUniqueCountry();
        $this->view->regions = $participants->getUniqueRegion();
        $this->view->states = $participants->getUniqueState();
        $this->view->districts = $participants->getUniqueDistrict();

        // Initial GET still runs the existing evaluation flow (so first-load triggers
        // scheme-specific scoring). Subsequent paged loads come from the AJAX endpoint.
        $shipment = $this->view->shipment = $evalService->getShipmentToEvaluate($id, $reEvaluate, $override);
        if (empty($shipment[0]['distribution_id'])) {
            // Stale link (shipment deleted) or a shipment with no participants — bail out.
            $this->redirect('/admin/evaluate/');
            return;
        }
        $this->view->shipmentsUnderDistro = $evalService->getShipments($shipment[0]['distribution_id']);
        $this->view->dtsSchemeType = $this->dtsSchemeTypeFromShipment($shipment[0]);

    }

    /** Decode `shipment.shipment_attributes.dtsSchemeType` for view-side filter gating. */
    private function dtsSchemeTypeFromShipment(array $shipmentRow): string
    {
        $attrs = $shipmentRow['shipment_attributes'] ?? null;
        if (is_string($attrs) && $attrs !== '') {
            $decoded = json_decode($attrs, true);
            if (is_array($decoded) && isset($decoded['dtsSchemeType'])) {
                return (string) $decoded['dtsSchemeType'];
            }
        }
        return '';
    }

    public function editAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $request->getPost();
            $evalService = new Application_Service_Evaluation();
            $response = $evalService->updateShipmentResults($params);
            $shipmentId = base64_encode($params['shipmentId']);
            $alertMsg = new Zend_Session_Namespace('alertSpace');
            if ($response === false) {
                $alertMsg->message = Zend_Registry::get('translate')->_('Shipment Results NOT UPDATED for this participant');
            } else {
                $alertMsg->message = Zend_Registry::get('translate')->_('Shipment Results for this participant updated successfully');
            }

            if (isset($params['whereToGo']) && $params['whereToGo'] != '') {
                $this->redirect($params['whereToGo']);
            } else {
                $this->redirect("/admin/evaluate/shipment/sid/$shipmentId");
            }
        } else {
            if ($this->hasParam('sid') && $this->hasParam('pid')  && $this->hasParam('scheme')) {

                $this->view->currentUrl = '/admin/evaluate/edit/sid/' . $this->_getParam('sid') . '/pid/' . $this->_getParam('pid') . '/scheme/' . $this->_getParam('scheme');

                $sid = (int)base64_decode($this->_getParam('sid'));
                $pid = (int)base64_decode($this->_getParam('pid'));
                $this->view->scheme = $scheme = base64_decode($this->_getParam('scheme'));

                $evalService = new Application_Service_Evaluation();
                $this->view->evaluateData = $evaluateData = $evalService->editEvaluation($sid, $pid, $scheme);

                $schemeService = new Application_Service_Schemes();

                $vlModel = new Application_Model_Vl();

                $commonService = new Application_Service_Common();
                $this->view->modeOfReceipt = $commonService->getAllModeOfReceipt();
                $participantService = new Application_Service_Participants();
                $this->view->participant = $participantService->getParticipantDetails($pid);
                if ($scheme == 'eid') {
                    $this->view->extractionAssay = $schemeService->getEidExtractionAssay();
                    $this->view->detectionAssay = $schemeService->getEidDetectionAssay();
                } elseif ($scheme == 'dts') {
                    $this->view->allTestKits = $schemeService->getAllDtsTestKit();
                } elseif ($scheme == 'vl') {
                    $this->view->vlRange = $vlModel->getVlRange($sid);
                    $this->view->vlAssay = $vlModel->getVlAssay();
                } elseif ($scheme == 'recency') {
                    $this->view->recencyAssay = $schemeService->getRecencyAssay();
                } elseif ($scheme == 'covid19') {
                    $this->view->allTestTypes = $schemeService->getAllCovid19TestType();
                    $this->view->allGeneTypes = $schemeService->getAllCovid19GeneTypeResponseWise();
                    $this->view->geneIdentifiedTypes = $schemeService->getAllCovid19IdentifiedGeneTypeResponseWise($evaluateData['shipment']['map_id']);
                } elseif ($scheme == 'tb') {
                    $tbModel = new Application_Model_Tb();
                    $shipmentService = new Application_Service_Shipments();
                    $shipment = $schemeService->getShipmentData($sid, $pid);
                    $this->view->allNotTestedReason = $schemeService->getNotTestedReasons('tb');
                    $shipment['attributes'] = Pt_Commons_JsonUtility::safeDecode($shipment['attributes']);
                    $this->view->shipment = $shipment;
                    $this->view->shipId = $sid;
                    $this->view->participantId = $pid;
                    $this->view->scheme = $scheme;
                    $this->view->assay = $tbModel->getAllTbAssays();
                    $this->view->isEditable = $shipmentService->isShipmentEditable($sid, $pid);
                } elseif ($scheme == 'generic-test') {
                    $this->view->allNotTestedReason = $schemeService->getNotTestedReasons('generic-test');
                }
                $globalConfigDb = new Application_Model_DbTable_GlobalConfig();
                $this->view->customField1 = $globalConfigDb->getValue('custom_field_1');
                $this->view->customField2 = $globalConfigDb->getValue('custom_field_2');
                $this->view->haveCustom = $globalConfigDb->getValue('custom_field_needed');
            } else {
                $this->redirect('/admin/evaluate/');
            }
        }
    }

    public function updateShipmentCommentAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        $params = $request->getPost();
        if ($request->isPost()) {
            $evalService = new Application_Service_Evaluation();
            $result = $evalService->updateShipmentComment($params);
            if (isset($params['from']) && !empty($params['from']) && $params['from'] == 'evaluate') {
                $alertMsg->message = $result;
                $this->redirect('/admin/evaluate/shipment/sid/' . $params['sid']);
            } else {
                $this->view->message = $result;
            }
        } else {
            $this->view->message = 'Unable to update shipment status. Please try again later.';
        }
        /* if ($this->hasParam('sid')) {
            $sid = (int)base64_decode($this->_getParam('sid'));
            $comment = $this->_getParam('comment');
            $evalService = new Application_Service_Evaluation();
            $this->view->message = $evalService->updateShipmentComment($sid, $comment);
        } else {
            $this->view->message = "Unable to update shipment comment. Please try again later.";
        } */
    }

    public function updateShipmentStatusAction()
    {
        if ($this->hasParam('sid')) {
            $sid = (int)base64_decode($this->_getParam('sid'));
            $status = $this->_getParam('status');
            $evalService = new Application_Service_Evaluation();
            $this->view->message = $evalService->updateShipmentStatus($sid, $status);
        } else {
            $this->view->message = 'Unable to update shipment status. Please try again later.';
        }
    }

    public function deleteDtsResponseAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($this->hasParam('mid')) {
            if ($request->isPost()) {
                $mapId = (int)base64_decode($this->_getParam('mid'));
                $schemeType = ($this->_getParam('schemeType'));
                $userConfig = ($this->_getParam('userConfig'));
                $shipmentService = new Application_Service_Shipments();
                // User-configured (custom) tests share the generic-test storage regardless of
                // the surface scheme name (HBV, HCV, etc.) — route them there first.
                if ($userConfig === 'yes' || $schemeType === 'generic-test' || $schemeType === 'custom-test') {
                    $this->view->result = $shipmentService->removeGenericTestResults($mapId);
                } elseif ($schemeType == 'dts') {
                    $this->view->result = $shipmentService->removeDtsResults($mapId);
                } elseif ($schemeType == 'eid') {
                    $this->view->result = $shipmentService->removeDtsEidResults($mapId);
                } elseif ($schemeType == 'vl') {
                    $this->view->result = $shipmentService->removeDtsVlResults($mapId);
                } elseif ($schemeType == 'covid19') {
                    $this->view->result = $shipmentService->removeCovid19Results($mapId);
                } elseif ($schemeType == 'tb') {
                    $this->view->result = $shipmentService->removeTbResults($mapId);
                } else {
                    $this->view->result = 'Failed to delete';
                }
            }
        } else {
            $this->view->message = 'Unable to delete. Please try again later or contact system admin for help';
        }
    }

    public function lateSubmissionDecisionAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $response = $this->getResponse();
        $response->setHeader('Content-Type', 'application/json');

        if (!$request->isPost() || !$this->hasParam('mid')) {
            $response->setHttpResponseCode(400)->setBody(json_encode(['ok' => false, 'message' => 'Bad request']));
            return;
        }

        $mapId = (int) base64_decode($this->_getParam('mid'));
        $decision = (string) $this->_getParam('decision');
        $adminSession = new Zend_Session_Namespace('administrators');

        $evalService = new Application_Service_Evaluation();
        // A decision always names the response revision it is for. A page opened
        // before revisions existed sends none, and its decision is refused.
        $reviewed = (string) $this->_getParam('submitted', "\0");
        $result = $evalService->decideLateSubmission($mapId, $decision, $adminSession->admin_id ?? null, $reviewed);
        $response->setBody(json_encode($result));
    }

    public function vlRangeAction()
    {
        $vlModel       = new Application_Model_Vl();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($this->hasParam('manualRange')) {
            $params = $request->getPost();
            $shipmentId = (int)base64_decode($this->_getParam('sid'));

            // Save the System/Manual choices FIRST, then recalculate, so the recalculation
            // honours the choice just made. Previously these were two separate buttons and
            // recalculating was a link navigation, which silently discarded unsaved choices.
            $vlModel->updateVlInformation($params);
            $vlModel->setVlRange($shipmentId);
            $this->flagRangeChangeForReEvaluation($shipmentId);
            $this->redirect('/admin/evaluate/index/scheme/vl/showcalc/' . base64_encode((string) $shipmentId));
        }
        if ($this->hasParam('sid')) {
            if ($request->isPost()) {
                $shipmentId = (int)base64_decode($this->_getParam('sid'));
                $this->view->result = $vlModel->getVlRangeInformation($shipmentId);
                $this->view->shipmentId = $shipmentId;
            }
        } else {
            $this->view->message = 'Unable to fetch Viral Load Range for this Shipment.';
        } // action body

    }

    /**
     * Flag a shipment as needing re-evaluation after its reference ranges were changed.
     *
     * Recalculating ranges leaves every stored score computed against the OLD ranges, so the
     * admin has to be told. Carried through the redirect in the session because the range
     * screens all redirect back to the evaluate page rather than rendering in place.
     *
     * Gated on 'config-ept' because that is what the queueing endpoint itself requires --
     * nudging an admin who would only get a 403 is worse than staying quiet.
     */
    private function flagRangeChangeForReEvaluation(int $shipmentId): void
    {
        $adminSession = new Zend_Session_Namespace('administrators');
        $privileges = $adminSession->privileges ? explode(',', $adminSession->privileges) : [];
        if (!in_array('config-ept', $privileges, true)) {
            return;
        }

        $nudge = new Zend_Session_Namespace('rangeReEval');
        $nudge->shipmentId = $shipmentId;
    }

    /**
     * Save the combined-platform groups for a shipment and recalculate its reference ranges.
     *
     * Grouping is a per-shipment decision, so it lives beside the manual ranges on the same
     * screen. Recalculating here (rather than leaving it to the admin) keeps the displayed
     * ranges honest -- the grid the admin is looking at is the thing they just changed.
     */
    public function saveVlAssayGroupsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost() || !$this->hasParam('sid')) {
            $this->redirect('/admin/evaluate/');
            return;
        }

        $shipmentId = (int) base64_decode($this->_getParam('sid'));

        // Posted as one comma-separated list of assay ids per group row.
        $groups = [];
        foreach ((array) $request->getPost('assayGroup', []) as $row) {
            $members = array_filter(array_map('intval', explode(',', (string) $row)));
            if (count($members) > 1) {
                $groups[] = array_values($members);
            }
        }

        Application_Model_Vl::saveVlAssayGroups($shipmentId, $groups);

        $vlModel = new Application_Model_Vl();
        $vlModel->setVlRange($shipmentId);
        $this->flagRangeChangeForReEvaluation($shipmentId);

        $this->redirect('/admin/evaluate/index/scheme/vl/showcalc/' . base64_encode((string) $shipmentId));
    }

    public function recalculateVlRangeAction()
    {
        if ($this->hasParam('sid')) {
            $shipmentId = (int)($this->_getParam('sid'));
            $vlModel = new Application_Model_Vl();
            $this->view->result = $vlModel->setVlRange($shipmentId);
            $this->flagRangeChangeForReEvaluation($shipmentId);
            $this->redirect('/admin/evaluate/index/scheme/vl/showcalc/' . base64_encode((string) $shipmentId));
        } else {
            $this->redirect('/admin/evaluate/');
        }
    }

    public function vlSamplePlotAction()
    {
        $shipmentId = $this->_getParam('shipment');
        $sampleId = $this->_getParam('sample');

        $vlModel = new Application_Model_Vl();
        //$this->view->sampleVldata = $vlModel->getVlRangeInformation($shipmentId,$sampleId);
        $this->view->vlRange = $vlModel->getVlRange($shipmentId, $sampleId);
        $this->view->shipmentId = $shipmentId;
        $this->view->sampleId = $sampleId;
    }

    public function addManualLimitsBulkAction()
    {
        $vlModel = new Application_Model_Vl();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        $this->_helper->layout()->setLayout('modal');

        if ($request->isPost()) {
            $params = $request->getPost();
            $this->view->updatedResult = $vlModel->updateVlManualValueBulk($params);
            $this->view->shipmentId = $params['shipmentId'] ?? '';
        } elseif ($this->hasParam('id')) {
            $combineId = base64_decode($this->_getParam('id'));
            $expStr = explode('#', $combineId);
            $shipmentId = (int) ($expStr[0] ?? 0);
            $vlAssay = (int) ($expStr[1] ?? 0);
            $this->view->result = $vlModel->getVlBulkAssayValues($shipmentId, $vlAssay);
        }
    }

    public function assayFormatsAction()
    {
        $schemeService = new Application_Service_Schemes();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $sID = base64_decode($request->getParam('sid'));
        $pID = base64_decode($request->getParam('pid'));
        $type = $request->getParam('type');
        $assayType = $request->getParam('assayType');
        $assayDrug = $request->getParam('assayDrug');
        $tbModel = new Application_Model_Tb();
        $this->view->allSamples = $tbModel->getTbSamplesForParticipant($sID, $pID);
        $shipment = $schemeService->getShipmentData($sID, $pID);
        $shipment['attributes'] = Pt_Commons_JsonUtility::safeDecode($shipment['attributes']);
        $this->view->shipment = $shipment;
        $this->view->shipId = $sID;
        $this->view->type = $type;
        $this->view->assayType = $assayType;
        $this->view->assayDrug = $assayDrug;
    }

    public function excludeParticipantAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $participantService = new Application_Service_Participants();
        if ($request->isPost()) {
            $params = $request->getPost();
            $this->view->result = $participantService->excludeParticipantById($params);
        }
    }

    public function shipmentParticipantsAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        if ($this->hasParam('sid')) {
            $shipmentId = (int) base64_decode($this->_getParam('sid'));
            $params = $this->getAllParams();
            $evalService = new Application_Service_Evaluation();
            $result = $evalService->getShipmentParticipantsPaginated($shipmentId, $params);
            echo json_encode($result);
        } else {
            echo json_encode([
                'sEcho' => 0,
                'iTotalRecords' => 0,
                'iTotalDisplayRecords' => 0,
                'aaData' => [],
            ]);
        }
    }
}
