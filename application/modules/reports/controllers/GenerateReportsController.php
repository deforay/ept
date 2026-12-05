<?php

class Reports_GenerateReportsController extends Zend_Controller_Action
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
        }
        /** @var Zend_Controller_Action_Helper_AjaxContext $ajaxContext */
        $ajaxContext = $this->_helper->getHelper('AjaxContext');
        $ajaxContext->addActionContext('index', 'html')
            ->addActionContext('get-shipments', 'html')
            ->addActionContext('generate-reports', 'html')
            ->addActionContext('generate-summary-reports', 'html')
            ->addActionContext('get-job-progress', 'json')
            ->addActionContext('cancel-job', 'json')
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
            $distributionService = new Application_Service_Distribution();
            $distributionService->getAllDistributionReports($params);
        } else {
            $this->view->schemeList = (new Application_Service_Schemes())->getAllSchemes();
        }
    }

    public function getShipmentsAction()
    {
        if ($this->hasParam('did')) {
            $id = (int) ($this->_getParam('did'));
            $shipmentService = new Application_Service_Shipments();
            $this->view->shipments = $shipmentService->getShipmentInReports($id);
        } else {
            $this->view->shipments = false;
        }
    }

    public function shipmentAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $evalService = new Application_Service_Evaluation();

        if (!$this->hasParam('sid')) {
            $this->redirect('/reports/generate-reports/');
            return;
        }

        $id = (int) base64_decode($this->_getParam('sid'));

        // Draft reports end when the shipment is finalized. An old link (a
        // notification, an email, a bookmark) opens the finalized shipment page,
        // where the final reports are downloaded. The DataTables POST from a
        // stale tab gets nothing.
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
            // DataTables AJAX call — echoes JSON and exits.
            $params = $this->getAllParams();
            $reportStatus = $evalService->getReportStatus($id, 'generateReport');
            $reportQueue = (isset($reportStatus['status']) && $reportStatus['status'] === 'pending') ? 'disabled' : '';
            $evalService->getDistributionShipmentParticipantsForDataTable($id, $params, $reportQueue);
            return;
        }

        $shipmentService = new Application_Service_Shipments();
        $header = $evalService->getFinalizedShipmentHeader($id);
        if (empty($header)) {
            $this->redirect('/reports/generate-reports/');
            return;
        }
        $participants = new Application_Service_Participants();
        $shipmentParticipantMap = new Application_Model_DbTable_ShipmentParticipantMap();

        $this->view->countries = $participants->getUniqueCountry();
        $this->view->regions = $participants->getUniqueRegion();
        $this->view->states = $participants->getUniqueState();
        $this->view->districts = $participants->getUniqueDistrict();
        $this->view->results = $shipmentParticipantMap->fetchAllFinalResults();

        $this->view->shipment = [$header];
        $this->view->shipmentId = $id;
        $this->view->shipmentStatus = $evalService->getReportStatus($id, 'generateReport');
        $this->view->responseCount = $evalService->getResponseCount($id, $header['distribution_id']);
        $this->view->shipmentsUnderDistro = $shipmentService->getShipmentInReports($header['distribution_id']);
        $this->view->dtsSchemeType = $this->dtsSchemeTypeFromShipment($header);

        $navUrls = $evalService->getFinalizedShipmentNavUrls($id);
        $evSession = new Zend_Session_Namespace('evalShipmentList');
        $evSession->editUrlList = $navUrls['editUrlList'];
        $evSession->viewUrlList = $navUrls['viewUrlList'];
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

    public function finalizeAction()
    {
        $shipmentService = new Application_Service_Shipments();
        if ($this->hasParam('sid')) {
            $id = (int) base64_decode($this->_getParam('sid'));
            $reEvaluate = true;
            $evalService = new Application_Service_Evaluation();
            $participants = new Application_Service_Participants();

            $this->view->countries = $participants->getUniqueCountry();
            $this->view->regions = $participants->getUniqueRegion();
            $this->view->states = $participants->getUniqueState();
            $this->view->districts = $participants->getUniqueDistrict();

            $shipment = $this->view->shipment = $evalService->getShipmentToEvaluateReports($id, $reEvaluate);
            $this->view->shipmentStatus = $evalService->getReportStatus($id, 'finalized');
            $this->view->shipmentsUnderDistro = $shipmentService->getShipmentInReports($shipment[0]['distribution_id']);
            $this->view->responseCount = $evalService->getResponseCount($id, $shipment[0]['distribution_id']);
            $this->view->dtsSchemeType = $this->dtsSchemeTypeFromShipment($shipment[0] ?? []);
        } else {
            $this->redirect('/reports/finalize/');
        }
    }

    public function queueReportsGenerationAction()
    {
        $this->_helper->layout()->disableLayout();
        if ($this->hasParam('sid')) {
            $params = $this->getAllParams();
            $evalService = new Application_Service_Evaluation();
            $this->view->result = $evalService->queueReportsGeneration($params);
        } else {
            return false;
        }
    }

    /**
     * Correct the approval date and approver on a finalized shipment. Saves only those
     * two fields and does not finalize again. Access is checked in init(), the same as
     * finalize.
     */
    public function saveResultsApprovalAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost() || !$this->hasParam('sid')) {
            $this->getResponse()->setHttpResponseCode(400);
            $this->_helper->json(['status' => 'fail', 'message' => 'Bad request']);
            return;
        }
        $shipmentId = (int) base64_decode((string) $this->getParam('sid'));
        $evalService = new Application_Service_Evaluation();
        $this->_helper->json($evalService->updateResultsApproval($shipmentId, [
            'resultsApprovedOn' => (string) $this->getParam('resultsApprovedOn', ''),
            'resultsApprovedBy' => (string) $this->getParam('resultsApprovedBy', ''),
        ]));
    }

    public function getJobProgressAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        header('Content-Type: application/json');

        if ($this->hasParam('sid')) {
            $shipmentId = (int) base64_decode($this->_getParam('sid'));
            $evalService = new Application_Service_Evaluation();
            $progress = $evalService->getJobProgress($shipmentId);
            echo json_encode($progress);
        } else {
            echo json_encode(['error' => 'Missing shipment ID', 'in_progress' => false]);
        }
    }

    public function cancelJobAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        header('Content-Type: application/json');

        // Cancelling changes state, so a link or an image tag must not trigger it.
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            echo json_encode(['success' => false, 'message' => 'POST required']);
            return;
        }

        if ($this->hasParam('sid')) {
            $shipmentId = (int) base64_decode($this->_getParam('sid'));

            // Get the queue job ID for this shipment
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $job = $db->fetchRow(
                $db->select()
                    ->from('queue_report_generation', ['id'])
                    ->where('shipment_id = ?', $shipmentId)
                    ->where("status IN ('pending', 'generating', 'finalizing')")
                    ->order('id DESC')
                    ->limit(1)
            );

            if ($job) {
                $evalService = new Application_Service_Evaluation();
                $result = $evalService->cancelJob((int) $job['id'], 'report_generation');
                echo json_encode($result);
            } else {
                echo json_encode(['success' => false, 'message' => 'No active job found for this shipment']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Missing shipment ID']);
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
