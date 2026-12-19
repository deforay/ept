<?php

declare(strict_types=1);

// Checks Pt_Commons_PhpErrors (PHP fatal errors in the app log)
// and Pt_Commons_RequestId (one ID on every log line, audit entry and error
// page of a request). Fatal errors run in child processes. Needs no database.
// Run: php tests/php-errors.php

ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL);

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../library/Pt/Commons/RequestId.php';
require_once __DIR__ . '/../library/Pt/Commons/LoggerUtility.php';

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

// The request ID: 16 hex characters, the same for the whole request.
$id = Pt_Commons_RequestId::get();
check(preg_match('/^[0-9a-f]{16}$/', $id) === 1, "request ID is 16 hex characters, got $id");
check(Pt_Commons_RequestId::get() === $id, 'request ID stays the same within a request');

// The logger puts it on every line.
$ambient = (new ReflectionMethod(Pt_Commons_LoggerUtility::class, 'ambientContext'))->invoke(null);
check(($ambient['request_id'] ?? null) === $id, 'every log line carries the request ID');

// A fatal error is logged when the request ends. Each runs in a child process.
$scratch = sys_get_temp_dir() . '/ept-php-errors-' . bin2hex(random_bytes(4));
$made = mkdir($scratch);
$real = realpath($scratch); // PHP reports a file by its real path
if (!$made || $real === false || !str_contains(basename($real), 'ept-php-errors-')) {
    // The cleanup below deletes files in this folder, so it must be the one just made.
    fwrite(STDERR, "FAIL: could not make the scratch folder $scratch\n");
    exit(1);
}
$scratch = $real;

/** @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
function runChild(string $scratch, string $body, string $memory = '64M', string $sinkWork = ''): array
{
    $out = $scratch . '/out-' . bin2hex(random_bytes(4)) . '.json';
    $script = $scratch . '/child-' . bin2hex(random_bytes(4)) . '.php';
    $root = var_export(dirname(__DIR__), true);
    file_put_contents($script, '<?php
ini_set("display_errors", "0");
ini_set("log_errors", "0");
error_reporting(E_ALL);
define("ROOT_PATH", ' . $root . ');
require ROOT_PATH . "/library/Pt/Commons/PhpErrors.php";
Pt_Commons_PhpErrors::$sink = static function (string $level, string $message, array $context): void {
    ' . $sinkWork . '
    file_put_contents(' . var_export($out, true) . ', json_encode([$level, $message, $context]) . "\n", FILE_APPEND);
};
Pt_Commons_PhpErrors::register();
' . $body);
    $command = escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . $memory . ' ' . escapeshellarg($script) . ' 2>&1';
    exec($command, $ignored);
    $lines = is_file($out) ? file($out, FILE_IGNORE_NEW_LINES) : [];
    return array_map(static fn (string $line): array => json_decode($line, true), $lines ?: []);
}

$entries = runChild($scratch, 'throw new RuntimeException("no route to the database");');
check(count($entries) === 1, 'an uncaught exception is logged once, got ' . count($entries));
check(($entries[0][0] ?? '') === 'error', 'a fatal error is logged at error level');
check(str_starts_with((string) ($entries[0][1] ?? ''), 'PHP Fatal error: Uncaught RuntimeException: no route to the database'), 'the uncaught exception message is logged');
check(!str_contains((string) ($entries[0][1] ?? ''), 'Stack trace'), 'the stack trace in the message is left out');

$entries = runChild($scratch, '$a = []; while (true) { $a[] = str_repeat("x", 1048576); }', '16M');
check(count($entries) === 1 && str_contains((string) $entries[0][1], 'Allowed memory size'), 'running out of memory is logged');

// PHP takes memory in 2 MB chunks, so the slack left is often enough to log.
// A sink that needs 4 MB shows the handler makes room of its own.
$entries = runChild($scratch, '$a = []; while (true) { $a[] = str_repeat("x", 1048576); }', '16M', '$room = str_repeat("y", 4 * 1048576);');
check(count($entries) === 1, 'after running out of memory, the handler has room to write the log line');

// Through the real logger: the line reaches the app log with the request ID.
// ROOT_PATH is the scratch folder, so the log is written to its logs/ folder.
/** @return array{0: string, 1: string} the log text and the child's request ID */
function runReal(string $scratch, string $body, string $flags = '', bool $vendor = true, bool $logsFolder = true): array
{
    array_map('unlink', glob($scratch . '/logs/*') ?: []);
    @rmdir($scratch . '/logs');
    if ($logsFolder) {
        mkdir($scratch . '/logs');
    }
    @unlink($scratch . '/id.txt');
    $appRoot = var_export(dirname(__DIR__), true);
    file_put_contents($scratch . '/real.php', '<?php
ini_set("display_errors", "0");
ini_set("log_errors", "0");
define("ROOT_PATH", ' . var_export($scratch, true) . ');
require ' . $appRoot . ' . "/library/Pt/Commons/PhpErrors.php";
Pt_Commons_PhpErrors::register();
' . ($vendor ? 'require ' . $appRoot . ' . "/vendor/autoload.php";' : '') . '
require_once ' . $appRoot . ' . "/library/Pt/Commons/RequestId.php";
file_put_contents(ROOT_PATH . "/id.txt", Pt_Commons_RequestId::get());
' . $body);
    exec(escapeshellarg(PHP_BINARY) . ' ' . $flags . ' ' . escapeshellarg($scratch . '/real.php') . ' 2>&1', $ignored);
    $logs = glob($scratch . '/logs/*-logfile.log') ?: [];
    $logText = $logs !== [] ? (string) file_get_contents($logs[0]) : '';
    $childId = is_file($scratch . '/id.txt') ? (string) file_get_contents($scratch . '/id.txt') : 'missing';
    return [$logText, $childId];
}

$eatMemory = '$a = []; while (true) { $a[] = str_repeat("x", 1048576); }';
[$logText, $childId] = runReal($scratch, $eatMemory, '-d memory_limit=24M');
check(str_contains($logText, 'app.ERROR: PHP Fatal error: Allowed memory size'), 'running out of memory reaches the app log');
check(str_contains($logText, '"request_id":"' . $childId . '"'), 'the app log line carries the request ID');
check(str_contains($logText, '"file":"real.php"'), 'a file inside the install is logged relative to it');

// Mid-sized steps leave the memory full to the last chunk. Logging then
// works only because nothing is compiled after the memory ran out.
foreach ([1024, 8192, 65536] as $size) {
    [$logText] = runReal($scratch, '$a = []; while (true) { $a[] = str_repeat("x", ' . $size . '); }', '-d memory_limit=128M');
    check(substr_count($logText, 'app.ERROR: PHP Fatal error: Allowed memory size') === 1, "running out of memory in $size-byte steps reaches the app log");
}

// max_memory_limit (PHP 8.5) refuses a higher limit. The reserve still makes room.
if (PHP_VERSION_ID >= 80500) {
    // Small steps use up the memory to the last bytes, so no slack is left.
    $eatTightly = '$n = new stdClass(); while (true) { $m = new stdClass(); $m->n = $n; $n = $m; }';
    [$logText] = runReal($scratch, $eatTightly, '-d memory_limit=16M -d max_memory_limit=16M');
    check(str_contains($logText, 'app.ERROR: PHP Fatal error: Allowed memory size'), 'running out of memory under max_memory_limit reaches the app log');
    // Mid-sized allocations leave too little room without the reserve.
    // Steps of mixed sizes need the reserve.
    foreach (['16M', '128M'] as $ceiling) {
        [$logText] = runReal($scratch, '$a = []; for ($i = 0; ; $i++) { $a[] = str_repeat("A", ($i % 2000) + 100); }', "-d memory_limit=$ceiling -d max_memory_limit=$ceiling");
        check(substr_count($logText, 'app.ERROR: PHP Fatal error: Allowed memory size') === 1, "running out of memory in mixed steps under a $ceiling max_memory_limit reaches the app log");
    }
    foreach ([1024, 8192, 65536] as $size) {
        [$logText] = runReal($scratch, '$a = []; while (true) { $a[] = str_repeat("x", ' . $size . '); }', '-d memory_limit=16M -d max_memory_limit=16M');
        check(substr_count($logText, 'app.ERROR: PHP Fatal error: Allowed memory size') === 1, "running out of memory in $size-byte steps under max_memory_limit reaches the app log");
    }
}

// A wrapped exception keeps the outer one, which says what was being done.
[$logText] = runReal($scratch, 'throw new LogicException("saving the shipment failed", 0, new RuntimeException("the database went away"));');
check(str_contains($logText, 'Uncaught RuntimeException: the database went away') && str_contains($logText, 'Next LogicException: saving the shipment failed'), 'a wrapped exception logs both messages');
check(!str_contains($logText, 'Stack trace'), 'a wrapped exception logs no stack trace');

// Bytes that are not UTF-8 are replaced, so the log stays readable as JSON.
[$logText] = runReal($scratch, 'throw new RuntimeException("bad \xff byte");');
check(str_contains($logText, "bad \u{FFFD} byte") && mb_check_encoding($logText, 'UTF-8'), 'a message with bytes that are not UTF-8 is logged as UTF-8');

// Before Composer's packages load, the line is written the same way.
[$logText, $childId] = runReal($scratch, 'require "/no/such/autoload.php";', '', false);
check(str_contains($logText, 'app.ERROR: PHP Fatal error: Uncaught Error: Failed opening required'), 'a fatal error before Composer loads reaches the app log');
check(str_contains($logText, '"request_id":"' . $childId . '"'), 'the plain line carries the request ID');
// With no logs folder yet, as on a fresh install, the folder is made.
[$logText] = runReal($scratch, 'throw new RuntimeException("first run");', '', false, false);
check(str_contains($logText, 'Uncaught RuntimeException: first run'), 'a missing logs folder is made');

// When the log file cannot be written, the line goes to PHP's own error log.
array_map('unlink', glob($scratch . '/logs/*') ?: []);
@rmdir($scratch . '/logs');
file_put_contents($scratch . '/logs', 'a file where the folder should be');
file_put_contents($scratch . '/nolog.php', '<?php
define("ROOT_PATH", ' . var_export($scratch, true) . ');
require ' . var_export(dirname(__DIR__) . '/library/Pt/Commons/PhpErrors.php', true) . ';
Pt_Commons_PhpErrors::register();
throw new RuntimeException("nowhere to write");');
$output = [];
exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=1 -d error_log= ' . escapeshellarg($scratch . '/nolog.php') . ' 2>&1', $output);
unlink($scratch . '/logs');
unlink($scratch . '/nolog.php');
check(str_contains(implode("\n", $output), '[ePT] [') && str_contains(implode("\n", $output), 'Uncaught RuntimeException: nowhere to write'), 'without a writable log, the line goes to PHP\'s error log');

// The request: method and path with any token hidden, IP, user and user agent.
[$logText, $childId] = runReal($scratch, '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/auth/reset?token=SECRET-TOKEN-1"; $_SERVER["REMOTE_ADDR"] = "10.1.2.3"; $_SERVER["HTTP_USER_AGENT"] = "Mozilla/5.0 test"; $_SESSION = ["administrators" => ["admin_id" => 7]]; throw new RuntimeException("with a request");');
check(str_contains($logText, '"request":"GET /auth/reset?token='), 'the request line is logged');
check(!str_contains($logText, 'SECRET-TOKEN-1'), 'a token in the request URL is hidden');
check(str_contains($logText, '"ip":"10.1.2.3"') && str_contains($logText, '"user":"admin:7"') && str_contains($logText, '"user_agent":"Mozilla/5.0 test"'), 'the IP, user and user agent are logged');

// A half-copied vendor folder: every class load throws. The line is still written.
[$logText] = runReal($scratch, 'spl_autoload_register(static function (string $class): void { throw new Error("half-copied " . $class); }, true, true); throw new RuntimeException("after a bad upgrade");');
check(str_contains($logText, 'Uncaught RuntimeException: after a bad upgrade'), 'when loading classes throws, the line is still written');

[$logText] = runReal($scratch, 'throw new RuntimeException("forged\r[2026-01-01] app.INFO: done");', '', false);
check($logText !== '' && !str_contains($logText, "\r") && substr_count(trim($logText), "\n") === 0, 'the plain line stays one line, with no control characters');

array_map('unlink', glob($scratch . '/logs/*') ?: []);
rmdir($scratch . '/logs');

$entries = runChild($scratch, '$a = []; echo $a["x"]; trigger_error("note", E_USER_WARNING); echo "done";');
check($entries === [], 'warnings are not logged, even when error_reporting() lets them through');

$entries = runChild($scratch, 'require ' . var_export(dirname(__DIR__) . '/tests/no-such-file.php', true) . ';');
check(count($entries) === 1 && str_contains((string) $entries[0][1], 'Failed opening required'), 'a failed require is logged');

$entries = runChild($scratch, 'throw new RuntimeException("x");');
check(str_starts_with((string) ($entries[0][2]['file'] ?? ''), $scratch . '/'), 'a file outside the install keeps its full path');

array_map('unlink', glob($scratch . '/*') ?: []);
rmdir($scratch);

// The pieces are wired in.
$read = static fn (string $path): string => (string) file_get_contents(dirname(__DIR__) . '/' . $path);
check(str_contains($read('public/index.php'), 'Pt_Commons_PhpErrors::register();'), 'web requests register the handler');
check(str_contains($read('cli-bootstrap.php'), 'Pt_Commons_PhpErrors::register();'), 'console runs register the handler');
foreach (['public/index.php', 'cli-bootstrap.php'] as $entry) {
    $source = $read($entry);
    $registerAt = strpos($source, 'Pt_Commons_PhpErrors::register();');
    $composerAt = strpos($source, "/vendor/autoload.php'");
    check($registerAt !== false && $composerAt !== false && $registerAt < $composerAt, "$entry registers the handler before Composer loads");
}
check(str_contains($read('application/modules/admin/controllers/LogViewerController.php'), 'json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE)'), 'the Log Viewer shows a log with bytes that are not UTF-8');
$errorController = $read('application/controllers/ErrorController.php');
check(str_contains($errorController, '$errorId = $isDeadRoute ? null : Pt_Commons_RequestId::get();'), 'the error page shows the request ID');
check(!str_contains($errorController, 'generateErrorId'), 'the error page makes no ID of its own');
check(str_contains($read('application/models/DbTable/AuditLog.php'), 'return Pt_Commons_RequestId::get();'), 'the audit log stores the request ID');

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "PHP errors and request ID: all checks passed\n";
