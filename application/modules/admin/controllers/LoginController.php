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
            $username = trim((string) ($params['username'] ?? ''));
            $sessionAlert = new Zend_Session_Namespace('alertSpace');
            $translate = Zend_Registry::get('translate');

            // The same sign-in lock as participants, on admin attempt rows: one
            // attempt at a time per login ID, recorded before the password is
            // checked, and refused while locked. Admins are never locked for good.
            $throttle = new Application_Service_LoginThrottle('admin');
            $refuse = function (string $message) use ($sessionAlert, $throttle): void {
                $throttle->release();
                $sessionAlert->message = $message;
                $sessionAlert->status = 'failure';
                $this->redirect('/admin');
            };
            if (!$throttle->hold($username)) {
                $refuse($translate->_('An unexpected error occurred. Please try again.'));
                return;
            }
            $lock = $throttle->lockState($username);
            if ($lock['state'] === 'temporary') {
                $refuse(sprintf($translate->_('Your account is temporarily locked. Please try again in %s minutes.'), ceil(($lock['until'] - time()) / 60)));
                return;
            }
            $attemptId = $throttle->recordAttempt($username);
            if ($attemptId === null && $throttle->enabled()) {
                $refuse($translate->_('An unexpected error occurred. Please try again.'));
                return;
            }

            $result = $systemAdminDb->fetchSystemAdminByMail($username, $params['password']);
            $passwordVerify = !empty($result)
                ? password_verify((string) $params['password'], (string) $result['password'])
                : Application_Service_AccountStamp::verifyAgainstNothing((string) $params['password']);
            // Checked only after the password matches, so account status can't be probed.
            if ($passwordVerify && strtolower(trim((string) ($result['status'] ?? ''))) !== 'active') {
                $throttle->markAttempt($attemptId, 'inactive', $result['admin_id']);
                $refuse($translate->_('Your account is inactive. Please contact the PT Administrator for support.'));
                return;
            }
            if (isset($result) && !empty($result) && $passwordVerify) {
                // Session cookie only (no rememberMe). The 30-min idle in
                // PreSetter governs lifetime; closing the browser ends the
                // session, which is the right behavior for admin auth.
                // Regenerate to prevent fixation before setting session data.
                Zend_Session::regenerateId();
                // Recorded after the new session ID, so the row carries this session.
                $throttle->markAttempt($attemptId, 'success', $result['admin_id']);
                $throttle->release();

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
                    'primary_email'      => $username,
                    'admin_id'           => $row['admin_id'] ?? null,
                    'credentialStamp'    => Application_Service_AccountStamp::stamp((string) ($row['password'] ?? '')),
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

                $this->redirect('/admin');
            } else {
                // The attempt is already recorded as failed.
                if ($throttle->enabled() && $throttle->lockState($username)['state'] === 'temporary') {
                    $refuse(sprintf($translate->_('Your account has been temporarily locked. Please try again in %s minutes.'), $throttle->banMinutes()));
                    return;
                }
                $throttle->release();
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
