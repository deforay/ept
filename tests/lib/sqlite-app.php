<?php

declare(strict_types=1);

// Setup shared by the tests that run app code on an in-memory SQLite database: the
// class loader, check() and finish(), and $db, the app's default database adapter.
// The test creates the tables it needs.

require_once __DIR__ . '/../../constants.php';
require_once __DIR__ . '/../../vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    foreach (['Application_Service_' => 'services', 'Application_Model_' => 'models'] as $prefix => $folder) {
        if (str_starts_with($class, $prefix)) {
            require_once __DIR__ . "/../../application/$folder/" . str_replace('_', '/', substr($class, strlen($prefix))) . '.php';
        }
    }
    if (str_starts_with($class, 'Pt_')) {
        require_once __DIR__ . '/../../library/' . str_replace('_', '/', $class) . '.php';
    }
});

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

/** Ends the test: exit code 1 when a check failed. */
function finish(string $test): void
{
    global $failures;
    if ($failures > 0) {
        fwrite(STDERR, "$failures check(s) failed\n");
        exit(1);
    }
    echo "$test: all checks passed\n";
}

Zend_Session::$_unitTestEnabled = true;
Zend_Registry::set('translate', new Zend_Translate('array', ['x' => 'x'], 'en'));
date_default_timezone_set('UTC');

$db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
Zend_Db_Table_Abstract::setDefaultAdapter($db);
// The MySQL functions these queries use.
$pdo = $db->getConnection();
$pdo->sqliteCreateFunction('now', static fn (): string => date('Y-m-d H:i:s'), 0);
$pdo->sqliteCreateFunction('concat', static fn (...$parts): string => implode('', $parts));
$pdo->sqliteCreateFunction('json_unquote', static fn ($value) => $value, 1);
