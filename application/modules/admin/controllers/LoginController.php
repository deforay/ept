<?php

use Application_Service_SecurityService as SecurityService;

class Admin_LoginController extends Zend_Controller_Action
{
    public function init()
    {
        $this->_helper->layout()->disableLayout();
    }

    public function indexAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if ($request->isPost()) {
            $params = $request->getPost();
            if (
                !empty($params['website_url']) ||
                !Application_Service_Common::consumeFormToken($params['form_token'] ?? null, 'adminLoginTokens')
            ) {
                $this->redirect('/admin');
                return;
            }
            if (!Application_Service_Common::consumeCaptcha()) {
                $sessionAlert = new Zend_Session_Namespace('alertSpace');
                $sessionAlert->message = Zend_Registry::get('translate')->_('Sorry. Unable to log you in. Please check the text from image');
                $sessionAlert->status = 'failure';
                $this->redirect('/admin');
                return;
            }
            $systemAdminDb = new Application_Model_DbTable_SystemAdmin();

            $result = $systemAdminDb->fetchSystemAdminByMail($params['username'], $params['password']);
            $passwordVerify = true;
            if (isset($result) && !empty($result)) {
                $passwordVerify = password_verify((string) $params['password'], (string) $result['password']);
            }
            if (isset($result) && !empty($result) && $passwordVerify) {
                // Session cookie only (no rememberMe). The 30-min idle in
                // PreSetter governs lifetime; closing the browser ends the
                // session, which is the right behavior for admin auth.
                // Regenerate to prevent fixation before setting session data.
                Zend_Session::regenerateId();

                // Convert the row to an array so missing columns null-coalesce instead of
                // throwing mid-write. A partially-populated session (e.g. admin_id set but
                // privileges unset) presents as "logged in" but with no menus.
                $row = is_object($result) && method_exists($result, 'toArray') ? $result->toArray() : (array)$result;

                $schemeService = new Application_Service_Schemes();
                $schemeList = [];
                foreach ($schemeService->getAllSchemes() as $scheme) {
                    $schemeList[] = $scheme['scheme_id'];
                }

                $sessionData = [
                    'primary_email'      => $params['username'],
                    'admin_id'           => $row['admin_id'] ?? null,
                    'first_name'         => $row['first_name'] ?? null,
                    'last_name'          => $row['last_name'] ?? null,
                    'phone'              => $row['phone'] ?? null,
                    'language'           => $row['language'] ?? 'en_US',
                    'secondary_email'    => $row['secondary_email'] ?? null,
                    'forcePasswordReset' => $row['force_password_reset'] ?? null,
                    'privileges'         => $row['privileges'] ?? '',
                    'activeScheme'       => $row['scheme'] ?? null,
                    'activeSchemes'      => $schemeList,
                ];

                $authNameSpace = new Zend_Session_Namespace('administrators');
                foreach ($sessionData as $key => $value) {
                    $authNameSpace->$key = $value;
                }

                // Clear the "Not now" mute on the re-evaluation nudge so a fresh login
                // always re-surfaces any shipments needing re-evaluation (see
                // partials/re-evaluate-stale-banner.phtml).
                if (isset($_COOKIE['reeval_nudge_dismissed'])) {
                    setcookie('reeval_nudge_dismissed', '', [
                        'expires' => time() - 3600,
                        'path' => '/',
                        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                        'httponly' => true,
                        'samesite' => 'Strict',
                    ]);
                    unset($_COOKIE['reeval_nudge_dismissed']);
                }

                // Insert login history
                $userId = $row['admin_id'] ?? null;

                $loginHistoryModel = new Application_Model_DbTable_UserLoginHistory();
                $loginData = [
                    'user_id' => $userId,
                    'login_context' => 'admin', // or 'failed' if login failed
                    'login_status' => 'success', // Indicate successful login
                    'login_id' => $params['username'], // This can be set to a unique ID if needed
                ];

                $loginHistoryModel->addLoginHistory($loginData);

                $this->redirect('/admin');
            } else {
                // Insert login history

                $loginHistoryModel = new Application_Model_DbTable_UserLoginHistory();
                $loginData = [
                    'user_id' => null,
                    'login_context' => 'admin', // or 'failed' if login failed
                    'login_status' => 'failed', // Indicate failed login
                    'login_id' => $params['username'], // This can be set to a unique ID if needed
                ];

                $loginHistoryModel->addLoginHistory($loginData);
                $sessionAlert = new Zend_Session_Namespace('alertSpace');
                $sessionAlert->message = Zend_Registry::get('translate')->_('Sorry. Unable to log you in. Please check your login credentials');
                $sessionAlert->status = 'failure';
                // Back to a fresh form: the one-time form token and the captcha
                // are only issued on GET, so re-rendering this POST would leave
                // the next attempt with a spent token and bounce it silently
                $this->redirect('/admin');
            }
        } else {
            $commonServices = new Application_Service_Common();
            $this->view->instituteName = $commonServices->getConfig('institute_name');
            $this->view->formToken = Application_Service_Common::generateFormToken();
            // We are destroying the session here in case this person has
            // logged in as a User as well..
            // We don't want that
            //
            // clearIdentity() alone never achieved that: dm_id lives in the
            // `datamanagers` session namespace, which Zend_Auth does not touch. A
            // participant login left open in the same browser therefore survived
            // into the admin session and silently scoped the admin report grids to
            // that one data manager's labs (see Common::getScopedDmId()). Clear the
            // participant namespaces outright so the comment above is actually true.
            Zend_Auth::getInstance()->clearIdentity();
            (new Zend_Session_Namespace('datamanagers'))->unsetAll();
            (new Zend_Session_Namespace('loggedUser'))->unsetAll();
            (new Zend_Session_Namespace('impersonationBackup'))->unsetAll();
            //Zend_Session::destroy();
            SecurityService::generateCSRF();
        }
    }

    public function logOutAction()
    {
        Zend_Auth::getInstance()->clearIdentity();
        Zend_Session::destroy();
        $this->redirect('/admin');
    }
}
