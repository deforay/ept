<?php

require_once 'constants.php';

// PHP's fatal errors go to the app log too, with the run's ID. First, so a
// broken upgrade that fails to load Composer's packages is logged as well.
require_once ROOT_PATH . '/library/Pt/Commons/PhpErrors.php';
Pt_Commons_PhpErrors::register();
require_once 'env-loader.php';

loadRootEnvFile(ROOT_PATH . DIRECTORY_SEPARATOR . '.env');

set_include_path(implode(PATH_SEPARATOR, [
    realpath(ROOT_PATH . '/vendor'),
    realpath(ROOT_PATH . '/library'),
    get_include_path(),
]));

require_once ROOT_PATH . '/vendor/autoload.php';

// MIGRATE_DB_NAME=<name> points every CLI script at another database on the
// same server, without editing application.ini. Example:
//   MIGRATE_DB_NAME=ept-malawi composer migrate
// It covers heal-schema, the db-tools commands (db-tools.php reads this
// bootstrap's db resource) and bin/migrate.php.
$config = APPLICATION_PATH . '/configs/application.ini';
$dbOverride = getenv('MIGRATE_DB_NAME');
if (is_string($dbOverride) && $dbOverride !== '') {
    $config = (new Zend_Config_Ini($config, APPLICATION_ENV))->toArray();
    $config['resources']['db']['params']['dbname'] = $dbOverride;
}

$application = new Zend_Application(APPLICATION_ENV, $config);

$application->bootstrap();
