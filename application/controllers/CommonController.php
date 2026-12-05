<?php

class CommonController extends Zend_Controller_Action
{
    public function init()
    {
        /** @var Zend_Controller_Action_Helper_AjaxContext $ajaxContext */
        $ajaxContext = $this->_helper->getHelper('AjaxContext');
        $ajaxContext->addActionContext('check-duplicate', 'html')
            ->addActionContext('delete-response', 'html')
            ->addActionContext('get-all-countries', 'html')
            ->addActionContext('get-country-wise-states', 'html')
            ->addActionContext('get-state-wise-districts', 'html')
            ->addActionContext('generate-password', 'html')
            ->addActionContext('get-state-districts-wise-institute', 'html')
            ->addActionContext('get-shipments-by-scheme', 'html')
            ->addActionContext('get-shipments-by-date', 'html')
            ->addActionContext('get-options-by-value', 'html')
            ->addActionContext('get-finalised-shipments-by-scheme', 'html')
            ->addActionContext('testkit-list', 'html')
            ->addActionContext('update-report-download-datetime', 'html')
            ->addActionContext('get-corrective-actions', 'html')
            ->initContext();
    }

    public function indexAction()
    {
        // action body
    }

    public function heartbeatAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        $dmNs = new Zend_Session_Namespace('datamanagers');
        $admNs = new Zend_Session_Namespace('administrators');
        $isAdmin = !empty($admNs->admin_id);
        $isParticipant = !empty($dmNs->dm_id);

        if (!$isAdmin && !$isParticipant) {
            $this->getResponse()
                ->setHttpResponseCode(401)
                ->setHeader('Content-Type', 'application/json; charset=utf-8', true)
                ->setBody(json_encode([
                    'status' => 'session_expired',
                    'loginUrl' => '/auth/login',
                ]));
            return;
        }

        $this->getResponse()
            ->setHeader('Content-Type', 'application/json; charset=utf-8', true)
            ->setBody(json_encode(['status' => 'ok']));
    }

    public function sendMailAction()
    {
        $commonServices = new Application_Service_Common();
        $this->view->data = $commonServices->sendTempMail();
    }

    public function checkDuplicateAction()
    {
        if (!$this->hasParam('tableName')) {
            $this->view->data = '';
        } else {
            $params = $this->getAllParams();
            $commonServices = new Application_Service_Common();
            $this->view->data = $commonServices->checkDuplicate($params);
        }
    }

    public function deleteAction()
    {
        /** Yet to do function for deleting record */
    }

    public function deleteResponseAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($this->hasParam('mid')) {
            if ($request->isPost()) {
                $mapId = (int)base64_decode($this->_getParam('mid'));
                $userConfig = $this->_getParam('userConfig');
                $schemeType = ($this->_getParam('schemeType'));
                $shipmentService = new Application_Service_Shipments();

                // The grids only hide the Delete button; enforce the same locks here.
                $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                $map = $db->fetchRow($db->select()
                    ->from(['spm' => 'shipment_participant_map'], ['shipment_id', 'participant_id'])
                    ->join(['s' => 'shipment'], 's.shipment_id = spm.shipment_id', ['allow_editing_response'])
                    ->where('spm.map_id = ?', $mapId));
                $dmSession = new Zend_Session_Namespace('datamanagers');
                if (
                    empty($map)
                    || $dmSession->view_only_access === 'yes'
                    || $map['allow_editing_response'] === 'no'
                    || !$shipmentService->isShipmentEditable($map['shipment_id'], $map['participant_id'])
                ) {
                    $this->view->message = 'Unable to delete. This response can no longer be changed.';
                    return;
                }

                try {
                    if ($schemeType == 'dts') {
                        $this->view->result = $shipmentService->removeDtsResults($mapId);
                    } elseif ($schemeType == 'eid') {
                        $this->view->result = $shipmentService->removeDtsEidResults($mapId);
                    } elseif ($schemeType == 'vl') {
                        $this->view->result = $shipmentService->removeDtsVlResults($mapId);
                    } elseif ($schemeType == 'recency') {
                        $this->view->result = $shipmentService->removeRecencyResults($mapId);
                    } elseif ($schemeType == 'covid19') {
                        $this->view->result = $shipmentService->removeCovid19Results($mapId);
                    } elseif ($schemeType == 'tb') {
                        $this->view->result = $shipmentService->removeTbResults($mapId);
                    } elseif ($schemeType == 'generic-test' || $userConfig == 'yes') {
                        $this->view->result = $shipmentService->removeGenericTestResults($mapId);
                    } else {
                        // An empty reply reads as success, so an unknown scheme must say it did nothing.
                        $this->view->message = 'Unable to delete. Please try again later or contact system admin for help';
                    }
                } catch (Throwable $e) {
                    // The remove methods log the error and roll back. Tell the participant it failed.
                    $this->view->message = 'Unable to delete. Please try again later or contact system admin for help';
                }
            }
        } else {
            $this->view->message = 'Unable to delete. Please try again later or contact system admin for help';
        }
    }

    public function notifyStatusAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        // Notifications belong to the admin header: only a signed-in admin may
        // mark them read.
        $admNs = new Zend_Session_Namespace('administrators');
        if (empty($admNs->admin_id)) {
            $this->getResponse()->setHttpResponseCode(401);
            $this->view->result = 0;
            return;
        }
        if ($request->isPost()) {
            $id = (string) $request->getPost('nid', '');
            if ($id !== 'all' && !ctype_digit($id)) {
                $this->view->result = 0;
                return;
            }
            $commonService = new Application_Service_Common();
            $this->view->result = $commonService->saveNotifyStatus($id);
        }
    }

    public function getAllCountriesAction()
    {
        $this->_helper->layout()->disableLayout();
        $commonService = new Application_Service_Common();
        if ($this->hasParam('search')) {
            $search = $this->_getParam('search');
            $this->view->countries = $commonService->getAllCountries($search);
        }
    }

    public function getCountryWiseStatesAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        if ($request->isPost()) {
            $id = $this->_getParam('cid');
            $commonService = new Application_Service_Common();
            $this->view->states = $commonService->getParticipantsProvinceList($id);
        }
    }

    public function getStateWiseDistrictsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        if ($request->isPost()) {
            $id = $this->_getParam('pid');
            $commonService = new Application_Service_Common();
            $this->view->districts = $commonService->getParticipantsDistrictList($id);
        }
    }

    public function getStateDistrictsWiseInstituteAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        if ($request->isPost()) {
            $pid = $this->_getParam('pid');
            $did = $this->_getParam('did');
            $commonService = new Application_Service_Common();
            $this->view->institutes = $commonService->getAllInstitutes($pid, $did);
        }
    }

    public function generatePasswordAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        if ($request->isPost()) {
            $commonService = new Application_Service_Common();
            $this->view->result = $commonService->generatePassword();
        }
    }

    public function getShipmentsBySchemeAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $schemeType = $this->_getParam('schemeType');
            $startDate = $this->_getParam('startDate');
            $endDate = $this->_getParam('endDate');
            $reportService = new Application_Service_Reports();
            $response = $reportService->getShipmentsByScheme($schemeType, $startDate, $endDate);
            $this->view->shipmentList = $response;
        }
    }

    public function getShipmentsByDateAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $schemeType = $this->_getParam('schemeType');
            $startDate = $this->_getParam('startDate');
            $endDate = $this->_getParam('endDate');
            $reportService = new Application_Service_Reports();
            $response = $reportService->getShipmentsByDate($schemeType, $startDate, $endDate);
            $this->view->shipmentList = $response;
        }
    }

    public function getOptionsByValueAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $commonService = new Application_Service_Common();
            $params = $this->getAllParams();
            $this->view->result = $commonService->getOptionsByValue($params);
            $this->view->params = $params;
        }
    }

    public function getFinalisedShipmentsBySchemeAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $schemeType = $this->_getParam('schemeType');
            $startDate = $this->_getParam('startDate');
            $endDate = $this->_getParam('endDate');
            $reportService = new Application_Service_Reports();
            $response = $reportService->getFinalisedShipmentsByScheme($schemeType, $startDate, $endDate);
            $this->view->shipmentList = $response;
        }
    }
    public function testkitListAction()
    {
        $this->_helper->layout()->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isGet()) {
            $commonService = new Application_Service_Common();
            $this->view->result = $commonService->getAllTestKitBySearch($this->_getParam('q'));
        }
    }

    public function updateReportDownloadDatetimeAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $id = $this->_getParam('id');
            $type = $this->_getParam('type');
            $reportService = new Application_Service_Reports();
            $this->view->result = $reportService->saveReportDownloadDateTime($id, $type);
        }
    }

    public function validatePasswordAction()
    {
        $this->_helper->layout()->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $commonService = new Application_Service_Common();
            $password = $this->_getParam('password');
            $name = $this->_getParam('name') ?? null;
            $email = $this->_getParam('email') ?? null;
            $length = $commonService->getConfig('participant_login_password_length') ?? 8;
            $this->view->result = $commonService->validatePassword($password, $name, $email, $length);
        }
    }

    public function getCorrectiveActionsAction()
    {
        $this->_helper->layout()->disableLayout();
        if ($this->hasParam('mid')) {
            $mapId = (int) $this->_getParam('mid');
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $failureReason = $db->fetchOne(
                $db->select()
                    ->from('shipment_participant_map', 'failure_reason')
                    ->where('map_id = ?', $mapId)
            );
            $this->view->warnings = Pt_Commons_JsonUtility::safeDecode($failureReason);
        } else {
            $this->view->warnings = [];
        }
    }
}
