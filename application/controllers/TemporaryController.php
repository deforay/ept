<?php

/**
 * /temporary/<name>: serves an export from public/temporary to the visitor it
 * was made for. public/.htaccess sends these addresses here, so Apache never
 * serves the files itself. Pt_Commons_TemporaryFiles decides who may have
 * which file. Anyone else gets a 404, so a guessed name says nothing.
 */
class TemporaryController extends Zend_Controller_Action
{
    public function indexAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        // The route's own copy of the name went through urldecode(), which
        // turns a "+" into a space. Read the address as the browser sent it.
        $path = (string) parse_url((string) $this->getRequest()->getRequestUri(), PHP_URL_PATH);
        $relative = Pt_Commons_TemporaryFiles::resolve(rawurldecode($path));
        if ($relative === null || !Pt_Commons_TemporaryFiles::isGranted($relative)) {
            throw new Zend_Controller_Action_Exception('File not found', 404);
        }

        $this->view->filePath = realpath(TEMP_UPLOAD_PATH) . DIRECTORY_SEPARATOR . $relative;
        echo $this->view->render('download/index.phtml');
    }
}
