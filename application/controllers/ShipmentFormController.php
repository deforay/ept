<?php

class ShipmentFormController extends Zend_Controller_Action
{
    public function init()
    {
        /** @var Zend_Controller_Action_Helper_AjaxContext $ajaxContext */
        $ajaxContext = $this->_helper->getHelper('AjaxContext');
        $ajaxContext->addActionContext('index', 'html')
            ->initContext();
        $this->_helper->layout()->pageName = 'shipmentForm';
    }

    public function indexAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            //SHIPMENT_CURRENT
            $params = $this->getAllParams();
            $shipmentService = new Application_Service_Shipments();
            $shipmentService->getAllShipmentForm($params);
        } else {
            $authNameSpace = new Zend_Session_Namespace('datamanagers');
            if (empty($authNameSpace->dm_id)) {
                $this->_helper->layout()->setLayout('home');
            }
        }
    }

    public function downloadAction()
    {
        $this->_helper->layout()->disableLayout();
        if ($this->hasParam('sid')) {
            $id = (int)base64_decode($this->_getParam('sid'));
            $reportService = new Application_Service_Reports();
            //$schemeService = new Application_Service_Schemes();
            //$this->view->referenceDetails = $schemeService->getDtsReferenceData($id);
            $this->view->header = $reportService->getReportConfigValue('report-header');
            $this->view->logo = $reportService->getReportConfigValue('logo');
            $this->view->logoRight = $reportService->getReportConfigValue('logo-right');
            $shipmentService = new Application_Service_Shipments();
            $this->view->shipment = $shipmentService->getShipmentRowData($id);
            $this->view->customConfig = Pt_Commons_SchemeConfig::get('dts');
        }
    }

    public function tbDownloadAction()
    {
        $this->_helper->layout()->disableLayout();

        $sID = (int)base64_decode($this->_getParam('sid'));
        $pID = null;
        if ($this->hasParam('pid')) {
            $pID = (int)base64_decode($this->_getParam('pid'));
        }

        // Each request writes to a folder of its own. In the shipment's shared
        // folder, the next visitor's form would replace this one, or be copied
        // half written. Housekeeping prunes the folder after 7 days.
        $folder = 'tb-form-' . bin2hex(random_bytes(8));
        $tbModel = new Application_Model_Tb();
        $fileName = $tbModel->generateFormPDF($sID, $pID, false, false, true, $folder);
        $file = $folder . '/' . $fileName;
        // A redirect skips the response hook that grants exports, so grant here
        Pt_Commons_TemporaryFiles::grant($file);
        $this->redirect('/temporary/' . $folder . '/' . rawurlencode($fileName));
    }
}
