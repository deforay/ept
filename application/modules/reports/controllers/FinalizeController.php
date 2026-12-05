<?php

class Reports_FinalizeController extends Zend_Controller_Action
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
            ->addActionContext('shipments', 'html')
            ->addActionContext('get-finalized-shipments', 'html')
            ->addActionContext('send-report-mail', 'html')
            ->addActionContext('approve-replace-summary-report', 'html')
            ->addActionContext('view-finalized-shipment', 'html')
            ->addActionContext('download-history', 'html')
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
            $id = (int)($this->_getParam('did'));
            $shipmentService = new Application_Service_Shipments();
            $this->view->shipments = $shipmentService->getShipmentInReports($id);
        } else {
            $this->view->shipments = false;
        }
    }

    public function shipmentsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $this->getAllParams();
            $shipmentService = new Application_Service_Shipments();
            $shipmentService->getAllFinalizedShipments($params);
        } else {
            $this->view->schemeList = (new Application_Service_Schemes())->getAllSchemes();
        }
    }

    public function getFinalizedShipmentsAction()
    {
        if ($this->hasParam('did')) {
            $id = (int)($this->_getParam('did'));
            $shipmentService = new Application_Service_Shipments();
            $this->view->shipments = $shipmentService->getFinalizedShipmentInReports($id);
        } else {
            $this->view->shipments = false;
        }
    }

    public function sendReportMailAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $id = (int) $this->_getParam('sid');
        // Emails go to every participant, so only a POST for a finalized
        // shipment queues them. A link or a stray GET sends nothing.
        if (!$request->isPost() || Application_Service_Shipments::finalizedShipmentCode($id) === null) {
            $this->view->result = false;
            return;
        }
        $shipmentService = new Application_Service_Shipments();
        $this->view->result = $shipmentService->sendReportMailForParticiapnts($id);
    }

    public function approveReplaceSummaryReportAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        if (!Application_Service_Shipments::canReplaceFinalizedSummary()) {
            // The page reads this answer to say why. A 403 would skip its handler.
            $this->view->result = 'no-permission';
            return;
        }
        $code = Application_Service_Shipments::finalizedShipmentCode((int) $this->_getParam('shipmentId'));
        if (!$request->isPost() || $code === null) {
            $this->view->result = false;
            return;
        }
        $shipmentService = new Application_Service_Shipments();
        $this->view->result = $shipmentService->moveSummaryReport(['shipmentCode' => $code]);
    }

    public function viewFinalizedShipmentAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $evalService = new Application_Service_Evaluation();

        if (!$this->hasParam('sid')) {
            $this->redirect('/reports/finalize/');
            return;
        }

        $id = (int)base64_decode($this->_getParam('sid'));

        if ($request->isPost()) {
            // DataTables AJAX call — echoes JSON and exits.
            $params = $this->getAllParams();
            $evalService->getFinalizedShipmentParticipantsForDataTable($id, $params);
            return;
        }

        $shipmentService = new Application_Service_Shipments();
        $header = $evalService->getFinalizedShipmentHeader($id);
        if (empty($header)) {
            $this->redirect('/reports/finalize/');
            return;
        }
        $participants = new Application_Service_Participants();

        $this->view->countries = $participants->getUniqueCountry();
        $this->view->regions = $participants->getUniqueRegion();
        $this->view->states = $participants->getUniqueState();
        $this->view->districts = $participants->getUniqueDistrict();
        $this->view->shipment = [$header];
        $this->view->shipmentId = $id;
        $this->view->responseCount = $evalService->getResponseCount($id, $header['distribution_id']);
        $this->view->shipmentsUnderDistro = $shipmentService->getShipmentInReports($header['distribution_id']);
        $this->view->dtsSchemeType = $this->dtsSchemeTypeFromShipment($header);
        $this->view->isMtbeptInstance = (Application_Service_Common::getConfig('instance') === 'mtbept');

        $navUrls = $evalService->getFinalizedShipmentNavUrls($id);
        $evSession = new Zend_Session_Namespace('evalShipmentList');
        $evSession->editUrlList = $navUrls['editUrlList'];
        $evSession->viewUrlList = $navUrls['viewUrlList'];
    }

    /** Child row on the finalized page: who at this lab downloaded the report. */
    public function downloadHistoryAction()
    {
        $reportType = $this->_getParam('reportType') === 'summary' ? 'summary' : 'individual';
        $evalService = new Application_Service_Evaluation();
        $this->view->reportType = $reportType;
        $this->view->downloads = $evalService->getParticipantDownloadHistory((int) $this->_getParam('mapId'), $reportType);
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

    public function replaceSummaryReportAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $finalizedList = '/reports/finalize/shipments';
        if (!Application_Service_Shipments::canReplaceFinalizedSummary()) {
            $this->redirect($finalizedList);
            return;
        }
        // The shipment code names the file, so it comes from the shipment
        // itself, and only a finalized shipment's summary can be replaced.
        $id = $request->isPost() ? (int) $this->_getParam('schipmentId') : (int) base64_decode((string) $this->_getParam('id'));
        $code = Application_Service_Shipments::finalizedShipmentCode($id);
        if ($code === null) {
            $this->redirect($finalizedList);
            return;
        }
        $shipmentService = new Application_Service_Shipments();
        if ($request->isPost()) {
            $shipmentService->replaceSummaryReport(['shipmentCode' => $code]);
            $this->redirect('/reports/finalize/replace-summary-report/id/' . base64_encode((string) $id));
            return;
        }
        $evalService = new Application_Service_Evaluation();
        $this->view->shipment = $evalService->getShipmentToEvaluateReports($id, false);
        $this->view->id = $id;
    }
}
