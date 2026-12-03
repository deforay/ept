<?php

// Helpers for the scripts in run-once/. They live here because bin/run-once.php runs every
// PHP file in run-once/ as a script.

/**
 * Ends a run-once script after an error. Rolls back an open transaction, prints and logs
 * the error, and exits with 1, so bin/run-once.php does not record the script and runs
 * it again at the next upgrade.
 *
 * @param string $tag    the prefix the script prints on each line, such as 'malawi-fks'
 * @param string $script the script name for the log
 */
function run_once_fail(string $tag, string $script, Throwable $e, ?Zend_Db_Adapter_Abstract $db): never
{
    if ($db !== null) {
        try {
            $db->rollBack();
        } catch (Throwable) {
            // no open transaction
        }
    }
    echo "[{$tag}] FAILED: {$e->getMessage()}\n";
    if (class_exists('Pt_Commons_LoggerUtility')) {
        Pt_Commons_LoggerUtility::logError("{$script} failed", [
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
    }
    exit(1);
}
