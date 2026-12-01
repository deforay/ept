<?php

// The PT Survey pages moved from /admin/distributions to /admin/pt-surveys.
// This keeps bookmarks and open browser tabs working: every action is
// redirected to the same action and parameters at the new address.
class Admin_DistributionsController extends Zend_Controller_Action
{
    public function __call($methodName, $args)
    {
        $uri = (string) $this->getRequest()->getRequestUri();
        $target = preg_replace('#^/admin/distributions(?=/|\?|$)#', '/admin/pt-surveys', $uri);
        if ($target === null || $target === $uri) {
            $target = '/admin/pt-surveys';
        }
        // 308 keeps the method and body, so an old POST from a stale tab still lands.
        $this->getResponse()->setRedirect($target, 308)->sendResponse();
        exit;
    }
}
