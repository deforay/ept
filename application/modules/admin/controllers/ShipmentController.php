<?php

class Admin_ShipmentController extends Zend_Controller_Action
{
    public function init()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $adminSession = new Zend_Session_Namespace('administrators');
        $privileges = explode(',', $adminSession->privileges);
        if (!in_array('manage-shipments', $privileges)) {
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
            ->addActionContext('get-sample-form', 'html')
            ->addActionContext('get-shipment-code', 'html')
            ->addActionContext('view-enrollments', 'html')
            ->addActionContext('delete-shipment-participant', 'html')
            ->addActionContext('new-shipment-mail', 'html')
            ->addActionContext('unenrollments', 'html')
            ->addActionContext('response-switch', 'html')
            ->addActionContext('enroll-shipment-participant', 'html')
            ->addActionContext('shipment-responded-participants', 'html')
            ->addActionContext('shipment-not-responded-participants', 'html')
            ->addActionContext('shipment-not-enrolled-participants', 'html')
            ->addActionContext('export-shipment-responded-participants', 'html')
            ->addActionContext('export-shipment-not-responded-participants', 'html')
            ->addActionContext('get-participants', 'html')
            ->addActionContext('get-enrollment-list', 'html')
            ->addActionContext('get-shipment-participants', 'html')
            ->addActionContext('generate-tb-form', 'html')
            ->addActionContext('cancel', 'html')
            ->addActionContext('round-participants', 'html')
            ->initContext();
        $this->_helper->layout()->pageName = 'manageMenu';
    }

    public function indexAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $shipmentService = new Application_Service_Shipments();
            $shipmentService->getAllShipments($params);
        } elseif ($this->hasParam('searchString')) {
            $this->view->searchData = $this->_getParam('searchString');
        }
        $scheme = new Application_Service_Schemes();
        $this->view->schemes = $scheme->getAllSchemes();
        if ($this->hasParam('did')) {
            $this->view->selectedDistribution = (int) base64_decode($this->_getParam('did'));
        } else {
            $this->view->selectedDistribution = '';
        }
        $distro = new Application_Service_Distribution();
        $this->view->unshippedDistro = $distro->getUnshippedDistributions();
    }

    public function addAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $request->getPost();
            if (
                empty($params['sampleName']) || !is_array($params['sampleName'])
                || empty($params['control']) || !is_array($params['control'])
            ) {
                $this->redirect('/admin/shipment');
            }
            $shipmentService = new Application_Service_Shipments();
            $newShipmentId = $shipmentService->addShipment($params);

            // A shipment that promises participants a feedback form can't be finalized
            // until that form exists, so send the admin straight to the builder rather
            // than letting them discover the block weeks later at finalization.
            if (
                !empty($newShipmentId)
                && ($params['collectFeedBack'] ?? 'no') === 'yes'
                && in_array('config-ept', explode(',', (new Zend_Session_Namespace('administrators'))->privileges))
            ) {
                $alertMsg = new Zend_Session_Namespace('alertSpace');
                $alertMsg->message = Zend_Registry::get('translate')->_('Shipment saved. It collects participant feedback, so please build its feedback form now — the shipment cannot be finalized until you do.');
                $this->redirect('/admin/feedback-responses/feedback-form/id/' . base64_encode($newShipmentId));
            }

            if (isset($params['selectedDistribution']) && $params['selectedDistribution'] != '' && $params['selectedDistribution'] != null) {
                $this->redirect('/admin/shipment/index/did/' . base64_encode($params['selectedDistribution']));
            } else {
                $this->redirect('/admin/shipment');
            }
        }
        $common = new Application_Service_Common();
        $this->view->feedbackOption = $common->getConfig('participant_feedback');
    }

    public function getSampleFormAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $scheme = new Application_Service_Schemes();
            $this->view->scheme = $sid = strtolower($this->_getParam('sid'));
            $this->view->schemeDetails = $scheme->getSchemeById($sid);
            $this->view->userconfig = $userconfig = strtolower($this->_getParam('userconfig'));
            $this->view->config = Pt_Commons_SchemeConfig::get($sid);
            if ($sid == 'vl') {
                $vlModel = new Application_Model_Vl();
                $this->view->vlControls = $scheme->getSchemeControls($sid);
                $this->view->vlAssay = $vlModel->getVlAssay();
            } elseif ($sid == 'eid') {
                $this->view->eidControls = $scheme->getSchemeControls($sid);
                $this->view->eidPossibleResults = $scheme->getPossibleResults('eid', 'admin');
            } elseif ($sid == 'dts') {
                $this->view->isMalawiInstance = Application_Service_Common::isInstance('malawi');
                $dtsSchemeType = Pt_Commons_SchemeConfig::get('dts.dtsSchemeType') ?? 'updated-3-tests';
                $this->view->dtsPossibleResults = $scheme->getPossibleResults('dts', 'admin');
                if ($dtsSchemeType == 'updated-3-tests') {
                    $this->view->rtriPossibleResults = $scheme->getPossibleResults('recency', 'admin');
                }
                $this->view->allTestKits = $scheme->getAllDtsTestKit();
                $this->view->wb = $scheme->getDbsWb();
                $this->view->eia = $scheme->getDbsEia();
            } elseif ($sid == 'recency') {
                $this->view->recencyPossibleResults = $scheme->getPossibleResults('recency', 'admin');
                $this->view->recencyAssay = $scheme->getRecencyAssay();
            } elseif ($sid == 'covid19') {
                $this->view->covid19PossibleResults = $scheme->getPossibleResults('covid19', 'admin');
                $this->view->allTestKits = $scheme->getAllCovid19TestType();

                $this->view->wb = $scheme->getDbsWb();
                $this->view->eia = $scheme->getDbsEia();
            } elseif ($sid == 'tb') {
                $this->view->tbPossibleResults = $scheme->getPossibleResults('tb', 'admin');
                $tbModel = new Application_Model_Tb();
                $this->view->assay = $tbModel->getAllTbAssays();
            } elseif ($userconfig == 'yes') {
                // Shipment add/edit only configures the expected (final) result, so request the
                // FINAL namespace; getPossibleResults falls back to all options for single-namespace
                // or legacy schemes.
                $this->view->otherTestsPossibleResults = $scheme->getPossibleResults($sid, 'admin', 'FINAL');
            }
        }
    }

    public function shipItAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $shipmentService = new Application_Service_Shipments();
        if ($request->isPost()) {
            $params = $request->getPost();
            // Cancelled shipments are locked, and enrollment closes at the due date.
            // shipItNow() checks again inside its transaction.
            $shipmentService->shipItNow($params);
            $this->redirect('/admin/shipment');
        } else {
            if ($this->hasParam('sid')) {
                $participantService = new Application_Service_Participants();
                $sid = (int) base64_decode($this->_getParam('sid'));
                if ($shipmentService->isShipmentCancelled($sid) || $shipmentService->isShipmentPastDeadline($sid)) {
                    $alertMsg = new Zend_Session_Namespace('alertSpace');
                    $alertMsg->message = $shipmentService->isShipmentCancelled($sid)
                        ? Zend_Registry::get('translate')->_('This shipment is cancelled and can no longer be changed.')
                        : Zend_Registry::get('translate')->_('Enrollment closed at the due date. Extend the due date to add participants.');
                    $this->redirect('/admin/shipment');
                }
                $this->view->shipment = $shipmentDetails = $shipmentService->getShipment($sid);
                $this->view->previouslySelected = $previouslySelected = $participantService->getEnrolledByShipmentId($sid);

                $this->view->participantListsName = $participantService->getParticipantsListNames();
                // Other shipments whose participants can be copied in (current scheme on top).
                $this->view->existingShipments = $shipmentService->getShipmentsWithParticipantsForCopy($sid);
                if ($previouslySelected == '' || $previouslySelected == null) {
                    $this->view->enrolledParticipants = $participantService->getEnrolledBySchemeCode($shipmentDetails['scheme_type']);
                    $this->view->unEnrolledParticipants = $participantService->getUnEnrolled($shipmentDetails['scheme_type']);
                } else {
                    $this->view->previouslyUnSelected = $participantService->getUnEnrolledByShipmentId($sid);
                }
            }
        }
    }

    public function getEnrollmentListAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $participantService = new Application_Service_Participants();
            $this->view->participantListsName = $participantService->getParticipantsListNamesByUniqueId($params['unique'], $params['scheme'] ?? null);
        }
    }

    // Returns the (active) participants enrolled in a source shipment as a CSV of
    // participant ids, so ship-it can pre-select the same set on another shipment.
    public function getShipmentParticipantsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->view->participants = [];
        if ($request->isPost() && $this->hasParam('sourceId')) {
            $sourceId = (int) $this->_getParam('sourceId');
            if ($sourceId > 0) {
                $participantService = new Application_Service_Participants();
                $this->view->participants = $participantService->getEnrolledByShipmentId($sourceId);
            }
        }
    }

    // Cancel / expire a shipment. Permanent and irreversible — see cancelShipment().
    // The admin must type CANCEL and supply a reason (both validated server-side).
    public function cancelAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost() || !$this->hasParam('sid')) {
            $this->view->message = 'Invalid request.';
            return;
        }
        $sid = (int) base64_decode($this->_getParam('sid'));
        $reason = (string) $this->_getParam('reason');
        $confirmToken = (string) $this->_getParam('confirmToken');
        $shipmentService = new Application_Service_Shipments();
        $result = $shipmentService->cancelShipment($sid, $reason, $confirmToken);
        $this->view->message = $result['message'];
    }

    public function editAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->isPost()) {
            $shipmentService = new Application_Service_Shipments();
            $params = $request->getPost();

            if (!empty($params['shipmentId']) && $shipmentService->isShipmentCancelled((int) $params['shipmentId'])) {
                $this->redirect('/admin/shipment');
            }
            $shipmentService->updateShipment($params);
            $this->redirect('/admin/shipment');
        } else {
            if ($this->hasParam('sid')) {
                $sid = (int) base64_decode($this->_getParam('sid'));
                $userConfig = base64_decode($this->_getParam('userConfig'));
                if ((new Application_Service_Shipments())->isShipmentCancelled($sid)) {
                    $this->redirect('/admin/shipment');
                }
                $response = $this->prepareShipmentFormView($sid, $userConfig);
                // Oops !! Nothing to edit....
                if ($response == null || $response == '' || $response === false) {
                    $this->redirect('/admin/shipment');
                }
            } else {
                $this->redirect('/admin/shipment');
            }
        }
    }

    /**
     * Clone an existing shipment: pre-fill the shipment form (sample panel,
     * expected results, config) from a source shipment and let the admin save it
     * as a brand-new shipment. The form reuses the edit view but posts to the add
     * action, so nothing is created until the admin picks a PT Survey and saves.
     */
    public function cloneAction()
    {
        if (!$this->hasParam('sid')) {
            $this->redirect('/admin/shipment');
        }
        $sid = (int) base64_decode($this->_getParam('sid'));
        $userConfig = base64_decode($this->_getParam('userConfig'));
        $response = $this->prepareShipmentFormView($sid, $userConfig);
        if ($response == null || $response == '' || $response === false) {
            $this->redirect('/admin/shipment');
        }
        $shipmentService = new Application_Service_Shipments();
        $distro = new Application_Service_Distribution();
        $commonServices = new Application_Service_Common();
        $this->view->cloneMode = true;
        $this->view->unshippedDistro = $distro->getUnshippedDistributions();
        $this->view->selectedDistribution = '';
        // Feeds the inline "Add New PT Survey" modal on this screen.
        $this->view->distributionDates = $distro->getDistributionDates();
        $this->view->autogeneratePtCode = $commonServices->getConfig('auto_generate_pt_survey_code');
        $this->view->cloneSchemeId = $response['shipment']['scheme_type'];
        $this->view->cloneUserConfig = ($userConfig == 'yes') ? 'yes' : 'no';
        // Fresh, collision-free code so the clone never duplicates the source code.
        $this->view->newShipmentCode = $shipmentService->getShipmentCode($response['shipment']['scheme_type'], null, $this->view->cloneUserConfig);
        // Reuse the edit view in clone mode.
        $this->_helper->viewRenderer->setRender('edit');
    }

    /**
     * Populate the view variables the shipment edit/clone form needs for a given
     * source shipment. Shared by editAction and cloneAction. Returns the
     * getShipmentForEdit() payload (or a falsey value when the shipment is gone).
     */
    private function prepareShipmentFormView($sid, $userConfig)
    {
        $schemeService = new Application_Service_Schemes();
        $shipmentService = new Application_Service_Shipments();
        $this->view->isMalawiInstance = Application_Service_Common::isInstance('malawi');
        $this->view->tbPossibleResults = $schemeService->getPossibleResults('tb', 'admin');
        $this->view->shipmentData = $response = $shipmentService->getShipmentForEdit($sid);
        if ($response == null || $response == '' || $response === false) {
            return $response;
        }
        $this->view->schemeDetails = $schemeService->getSchemeById($response['shipment']['scheme_type']);
        $this->view->config = Pt_Commons_SchemeConfig::get($response['shipment']['scheme_type']);
        if ($response['shipment']['scheme_type'] == 'dts') {
            $this->view->wb = $schemeService->getDbsWb();
            $this->view->eia = $schemeService->getDbsEia();
            $this->view->dtsPossibleResults = $schemeService->getPossibleResults('dts', 'admin');
            $this->view->rtriPossibleResults = $schemeService->getPossibleResults('recency', 'admin');
            $this->view->allTestKits = $schemeService->getAllDtsTestKit();
        } elseif ($response['shipment']['scheme_type'] == 'covid19') {
            $this->view->covid19PossibleResults = $schemeService->getPossibleResults('covid19', 'admin');
            $this->view->allTestTypes = $schemeService->getAllCovid19TestType();
        } elseif ($response['shipment']['scheme_type'] == 'vl') {
            $vlModel = new Application_Model_Vl();
            $this->view->vlAssay = $vlModel->getVlAssay();
        } elseif ($response['shipment']['scheme_type'] == 'recency') {
            $this->view->recencyPossibleResults = $schemeService->getPossibleResults('recency', 'admin');
            $this->view->recencyAssay = $schemeService->getRecencyAssay();
        } elseif ($response['shipment']['scheme_type'] == 'tb') {
            $tbModel = new Application_Model_Tb();
            $this->view->assay = $tbModel->getAllTbAssays();
        } elseif ($userConfig == 'yes') {
            // Shipment add/edit only configures the expected (final) result — see editAction.
            $this->view->otherTestsPossibleResults = $schemeService->getPossibleResults($response['shipment']['scheme_type'], 'admin', 'FINAL');
        }
        $common = new Application_Service_Common();
        $this->view->feedbackOption = $common->getConfig('participant_feedback');
        // Lets the form tell the admin whether the promised feedback form actually exists.
        $this->view->feedbackQuestionCount = Application_Service_FeedBack::getMappedQuestionCount($sid);
        return $response;
    }

    public function viewEnrollmentsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        //$this->_helper->layout()->setLayout('modal');
        $participantService = new Application_Service_Participants();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $participantService->getShipmentEnrollement($params);
        }
        if ($this->hasParam('id')) {
            $shipmentId = (int) base64_decode($this->_getParam('id'));
            $shipmentService = new Application_Service_Shipments();
            $this->view->shipment = $shipmentService->getShipment($shipmentId);
            $this->view->shipmentCode = $this->_getParam('shipmentCode');
        } else {
            $this->redirect('/admin/index');
        }
    }

    public function deleteShipmentParticipantAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($this->hasParam('mid')) {
            if ($request->isPost()) {
                $mapId = (int) base64_decode($this->_getParam('mid'));
                // The enrollment grids send the shipment id as `sid`.
                $shipmentId = (int) base64_decode($this->_getParam('sid'));
                $shipmentService = new Application_Service_Shipments();
                $this->view->result = $shipmentService->removeShipmentParticipant($mapId, $shipmentId);
            }
        } else {
            $this->view->message = 'Unable to delete. Please try again later or contact system admin for help';
        }
    }

    public function unenrollmentsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $participantService = new Application_Service_Participants();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $participantService->getShipmentUnEnrollements($params);
        }
    }

    public function addEnrollmentsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $shipmentService = new Application_Service_Shipments();
            $shipmentService->addEnrollements($params);
            $this->redirect('/admin/shipment/view-enrollments/id/' . $params['shipmentId']);
        }
    }

    public function getShipmentCodeAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $sid = strtolower($this->_getParam('sid'));
            $userconfig = strtolower($this->_getParam('userconfig'));
            $shipmentService = new Application_Service_Shipments();
            $this->view->code = $shipmentService->getShipmentCode($sid, null, $userconfig);
        }
    }

    public function newShipmentMailAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $sid = strtolower(base64_decode($this->_getParam('sid')));
            $shipmentService = new Application_Service_Shipments();
            if ($shipmentService->isShipmentCancelled((int) $sid)) {
                $this->view->pcount = 0;
                return;
            }
            $this->view->pcount = $shipmentService->sendShipmentMailAlertToParticipants($sid);
        }
    }

    public function notParticipatedMailAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $sid = strtolower(base64_decode($this->_getParam('sid')));
            $shipmentService = new Application_Service_Shipments();
            $this->view->pcount = $shipmentService->getShipmentNotParticipated($sid);
            $this->_helper->layout()->disableLayout();
        }
    }

    public function manageEnrollAction()
    {
        if ($this->hasParam('sid')) {
            $shipmentId = (int) base64_decode($this->_getParam('sid'));
            $schemeType = base64_decode($this->_getParam('sctype'));
            $shipmentService = new Application_Service_Shipments();
            $this->view->shipment = $shipmentService->getShipmentForEdit($shipmentId);
            $this->view->shipmentId = $shipmentId;
            $this->view->schemeType = $schemeType;
            $this->view->isMtbeptInstance = (Application_Service_Common::getConfig('instance') === 'mtbept');
            // Labs can still be listed and removed after the due date, not added.
            $this->view->enrollmentClosed = $shipmentService->isShipmentPastDeadline($shipmentId);
        }
    }

    /**
     * AJAX endpoint for the Manage Enrollment copy-email buttons.
     * Returns unique, deliverable participant and data-manager emails
     * for the requested audience (enrolled / not-responded / not-enrolled /
     * passed / failed), plus 'ptcc' on the MTBEPT instance.
     */
    public function manageEnrollEmailsAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        header('Content-Type: application/json');

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $response = ['participantEmails' => [], 'dataManagerEmails' => []];
        $scope = $this->_getParam('scope', 'enrolled');
        $allowedScopes = ['enrolled', 'not-responded', 'not-enrolled', 'passed', 'failed'];
        if (Application_Service_Common::getConfig('instance') === 'mtbept') {
            $allowedScopes[] = 'ptcc';
        }
        if (
            $request->isPost() && $this->hasParam('shipmentId')
            && in_array($scope, $allowedScopes, true)
        ) {
            $participantService = new Application_Service_Participants();
            $response = $participantService->getShipmentEmailsByScope((int) $this->_getParam('shipmentId'), $scope);
        }
        echo json_encode($response);
    }

    public function shipmentRespondedParticipantsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $clientsServices = new Application_Service_Participants();
            $clientsServices->getShipmentRespondedParticipants($params);
        }
    }

    public function shipmentNotRespondedParticipantsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $clientsServices = new Application_Service_Participants();
            $clientsServices->getShipmentNotRespondedParticipants($params);
        }
    }

    public function shipmentNotEnrolledParticipantsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $clientsServices = new Application_Service_Participants();
            $clientsServices->getShipmentNotEnrolledParticipants($params);
        }
    }

    public function enrollShipmentParticipantAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($this->hasParam('sid') && $this->hasParam('pid')) {
            if ($request->isPost()) {
                $shipmentId = (int) base64_decode($this->_getParam('sid'));
                $participantId = $this->_getParam('pid');
                $shipmentService = new Application_Service_Shipments();
                $this->view->result = $shipmentService->enrollShipmentParticipant($shipmentId, $participantId);
            }
        } else {
            $this->view->message = 'Please try again later or contact system admin for help';
        }
    }

    public function responseSwitchAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($this->hasParam('sid') && $this->hasParam('switchStatus')) {
            if ($request->isPost()) {
                $shipmentId = (int) ($this->_getParam('sid'));
                $switchStatus = strtolower((string) $this->_getParam('switchStatus'));
                $shipmentService = new Application_Service_Shipments();
                $translate = Zend_Registry::get('translate');
                if ($shipmentService->isShipmentCancelled($shipmentId)) {
                    $this->view->message = $translate->_('This shipment is cancelled and can no longer be changed.');
                    return;
                }
                $shipment = $shipmentService->getShipment($shipmentId);
                if ($shipment === null || !in_array($switchStatus, ['on', 'off'], true)) {
                    $this->view->message = $translate->_('Unable to update status. Please try again later or contact system admin for help');
                    return;
                }
                if (($shipment['status'] ?? '') === 'finalized') {
                    $this->view->message = $translate->_('This shipment is finalized. Responses can no longer be changed.');
                    return;
                }
                if ($switchStatus === 'on' && !Application_Service_Shipments::canReopenResponses($shipment)) {
                    $this->view->message = $translate->_('The due date has passed. Extend the due date to reopen responses.');
                    return;
                }
                $this->view->message = $shipmentService->responseSwitch($shipmentId, $switchStatus);
            }
        } else {
            $this->view->message = Zend_Registry::get('translate')->_('Unable to update status. Please try again later or contact system admin for help');
        }
    }

    public function exportShipmentRespondedParticipantsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $clientsServices = new Application_Service_Participants();
            $this->view->result = $clientsServices->exportShipmentRespondedParticipantsDetails($params);
        }
    }

    public function exportShipmentNotRespondedParticipantsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $clientsServices = new Application_Service_Participants();
            $this->view->result = $clientsServices->exportShipmentNotRespondedParticipantsDetails($params);
        }
    }

    public function getParticipantsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $request->getPost();
            // Filter values are JSON-encoded into a single 'filters' POST var
            // to dodge PHP's max_input_vars truncating large multi-selects.
            if (!empty($params['filters']) && is_string($params['filters'])) {
                $decoded = Pt_Commons_JsonUtility::safeDecode($params['filters']);
                if (is_array($decoded)) {
                    $params = array_merge($params, $decoded);
                }
            }

            if ($params['sid']) {
                $participantService = new Application_Service_Participants();
                $shipmentService = new Application_Service_Shipments();
                $sid = $params['sid'];

                $this->view->shipment = $shipmentDetails = $shipmentService->getShipment($sid);
                $this->view->previouslySelected = $previouslySelected = $participantService->getEnrolledByShipmentId($sid);

                if (empty($previouslySelected) || $previouslySelected == '') {
                    $this->view->enrolledParticipants = $participantService->getEnrolledBySchemeCode($shipmentDetails['scheme_type']);
                    $this->view->unEnrolledParticipants = $participantService->getUnEnrolled($shipmentDetails['scheme_type'], $params);
                } else {

                    $this->view->previouslyUnSelected = $participantService->getUnEnrolledByShipmentId($sid, $params);
                }
            }
        }
    }

    public function downloadTbAction()
    {
        $this->_helper->layout()->disableLayout();
        if ($this->hasParam('file')) {
            $params = $this->getAllParams();
            $file = base64_decode($params['file']);
            if (!isset($params['file']) || empty($params['file']) || !file_exists($file)) {
                $shipmentService = new Application_Service_Shipments();
                $shipmentService->generateTbPdf($params['sid'], $params['pid']);
            }
            $this->view->file = $params['file'];
        } else {
            $this->redirect('/participant/current-scheme');
        }
    }

    public function generateTbFormAction()
    {
        $this->_helper->layout()->disableLayout();
        if ($this->hasParam('sid')) {
            $params = $this->getAllParams();
            // die(base64_decode($file['file']));
            $sid = base64_decode($params['sid']);
            $shipmentService = new Application_Service_Shipments();
            $this->view->status = $shipmentService->runTbFormCron($sid);
        }
    }

    public function shipmentTestKitsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $kitDb = new Application_Model_DbTable_Testkitnames();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $kitDb->testKitsMapping($params);
            // Stay on the testkit-map page (shows the saved state + success message)
            // instead of bouncing back to the shipment list.
            $sid = $params['shipmentId'] ?? $this->_getParam('sid');
            if (!empty($sid)) {
                $this->redirect('/admin/shipment/shipment-test-kits/sid/' . $sid);
            }
            $this->redirect('/admin/shipment');
        }
        $this->view->shipmentId = $this->_getParam('sid');
        $this->view->testKits = $kitDb->getAllTestKitList('dts', 0);
        // Shipment-specific overrides (optional intermediate layer); the view seeds the
        // picker from these per position, falling back to the global flags when absent.
        $dtsModel = new Application_Model_Dts();
        $this->view->shipmentKitPositions = $dtsModel->getShipmentTestkitPositions(base64_decode((string) $this->_getParam('sid')));
    }

    public function roundParticipantsAction()
    {
        $shipmentId = (int) $this->_getParam('id');
        $status = (string) $this->_getParam('status', 'outstanding');

        // No whitelist here: which buckets are valid depends on whether the
        // round is finalized, so the service normalizes an unrecognized status
        // against that shipment. $status only ever picks a switch branch — it
        // never reaches a query.
        $dashboardService = new Application_Service_Dashboard();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            // DataTables server-side draw — echoes JSON and returns, same
            // calling convention as Application_Model_DbTable_Participants::getAllParticipants().
            $params = $this->getAllParams();
            $dashboardService->getRoundParticipantsDataTable($shipmentId, $status, $params);
            return;
        }

        // Initial page load: just the shipment header + count for the panel
        // heading. The table body itself is populated by the AJAX draw above.
        $result = $dashboardService->getRoundParticipantsList($shipmentId, $status);
        if ($result === null) {
            throw new Zend_Controller_Action_Exception('Shipment not found', 404);
        }

        $this->view->shipment = $result['shipment'];
        $this->view->status = $result['status'];
        $this->view->statusLabel = $result['statusLabel'];
        $this->view->tabs = $result['tabs'];
        $this->view->tabCounts = $result['tabCounts'];
        $this->view->labCount = $result['count'];
    }
}
