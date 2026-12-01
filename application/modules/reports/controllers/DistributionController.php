<?php

// The Generate Reports page moved from /reports/distribution to
// /reports/generate-reports. This keeps bookmarks, links in past emails and
// open browser tabs working: a GET is redirected to the same action and
// parameters at the new address.
class Reports_DistributionController extends Zend_Controller_Action
{
    public function __call($methodName, $args)
    {
        $request = $this->getRequest();
        $uri = (string) $request->getRequestUri();
        $target = preg_replace('#^/reports/distribution(?=/|\?|$)#', '/reports/generate-reports', $uri);
        if ($target === null || $target === $uri) {
            $target = '/reports/generate-reports';
        }
        // 308 keeps the method and body, so an old POST from a stale tab still lands.
        $this->getResponse()->setRedirect($target, 308)->sendResponse();
        exit;
    }
}
