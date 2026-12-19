<?php

require_once '../constants.php';

// PHP's fatal errors go to the app log too, with the request ID. First, so a
// broken upgrade that fails to load Composer's packages is logged as well.
require_once ROOT_PATH . '/library/Pt/Commons/PhpErrors.php';
Pt_Commons_PhpErrors::register();

require_once ROOT_PATH . '/library/Pt/Commons/SecurityHeaders.php';

Pt_Commons_SecurityHeaders::send();

// Any origin may call the API, but without cookies: the mobile app (origin
// https://localhost) sends its auth token in the request, never a cookie.
// Echoing the Origin with Allow-Credentials would let any site read pages
// as the signed-in user.
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header('Access-Control-Allow-Origin: *'); // NOSONAR -- no Allow-Credentials, so browsers send no cookies
    header('Access-Control-Max-Age: 86400');    // cache for 1 day
}
// Access-Control headers are received during OPTIONS requests
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    }
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }
    exit(0);
}


//if (APPLICATION_ENV == 'production') {
// Suppress deprecation warnings, notices, and warnings
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
//}


set_include_path(implode(PATH_SEPARATOR, [
    realpath(ROOT_PATH . '/vendor'),
    realpath(ROOT_PATH . '/library'),
    get_include_path(),
]));

/** Zend_Application */
require_once ROOT_PATH . '/vendor/autoload.php';

// Create application, bootstrap, and run
$application = new Zend_Application(
    APPLICATION_ENV,
    APPLICATION_PATH . '/configs/application.ini'
);
$application->bootstrap()
    ->run();
