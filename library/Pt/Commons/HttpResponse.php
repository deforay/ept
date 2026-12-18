<?php

/**
 * The response object of every web request. Before the response goes out, it
 * lets the session download the export file the body names. See
 * Pt_Commons_TemporaryFiles.
 *
 * Zend's JSON helper sends the response itself and exits, so this hook sits in
 * sendResponse() rather than in a plugin that runs after dispatch.
 */
class Pt_Commons_HttpResponse extends Zend_Controller_Response_Http
{
    public function sendResponse()
    {
        if (!$this->isException()) {
            try {
                Pt_Commons_TemporaryFiles::grantFromBody($this->getBody());
            } catch (Throwable $e) {
                Pt_Commons_LoggerUtility::logError('Could not record an export for the session: ' . $e->getMessage());
            }
        }
        parent::sendResponse();
    }
}
