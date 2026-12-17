<?php

declare(strict_types=1);

// Checks the memory sizing in the server scripts, run through bash:
// php_memory_limit_mb in bin/shared-functions.sh, and mysql_buffer_pool_mb
// and mysql_buffer_pool_instances in bin/upgrade.sh.
//
// The upgrade used to leave 1024 MB beside the buffer pool and set
// memory_limit to 75% of RAM. On a 2 GB machine that gave a 943 MB pool and
// a 1472M memory_limit for every PHP worker.
// Run: php tests/server-memory-sizing.php

$failures = 0;
function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

/** The named functions from a script, as bash source. */
function functions(string $script, array $names): string
{
    $source = '';
    foreach ($names as $name) {
        $range = escapeshellarg('/^' . $name . '\(\) \{/,/^}/');
        $function = (string) shell_exec('awk ' . $range . ' ' . escapeshellarg($script));
        if ($function === '') {
            fwrite(STDERR, "FAIL: $script has no $name\n");
            exit(1);
        }
        $source .= $function . "\n";
    }
    return $source;
}

/** Runs $calls after $source in bash and returns each output line as an int. */
function bash(string $source, string $calls): array
{
    $output = (string) shell_exec('bash -c ' . escapeshellarg($source . $calls));
    return array_map('intval', preg_split('/\s+/', trim($output)));
}

$root = dirname(__DIR__);
$mysql = functions("$root/bin/upgrade.sh", ['mysql_buffer_pool_mb', 'mysql_buffer_pool_instances']);
$php = functions("$root/bin/shared-functions.sh", ['php_memory_limit_mb']);

// total RAM in MB => [buffer pool MB, buffer pool instances]
$machines = [
    'a 1 GB machine gets the MySQL default' => [1024, 128, 1],
    'a 2 GB machine leaves 1536 MB to the rest' => [1963, 384, 1],
    'a 2 GB machine with a little more RAM still does' => [1984, 384, 1],
    'a 4 GB machine takes half, in 128 MB chunks' => [3900, 1920, 1],
    'a 5 GB machine keeps its reserve with 2 instances' => [4800, 2304, 2],
    'an 8 GB machine takes half, in chunks for 2 instances' => [7937, 3840, 2],
    'a 16 GB machine takes half, in chunks for 4 instances' => [16000, 7680, 4],
    'a 64 GB machine stops at 8 instances' => [64000, 31744, 8],
];
foreach ($machines as $label => [$total, $pool, $instances]) {
    [$gotPool, $gotInstances] = bash(
        $mysql,
        "mysql_buffer_pool_mb $total; mysql_buffer_pool_instances \"\$(mysql_buffer_pool_mb $total)\""
    );
    check($gotPool === $pool, "$label: pool $gotPool MB, expected $pool MB");
    check($gotInstances === $instances, "$label: $gotInstances instances, expected $instances");
    // MySQL rounds the pool up to whole 128 MB chunks per instance, so only a
    // pool that already is one leaves the reserve the script set aside.
    check($gotPool % (128 * $gotInstances) === 0, "$label: MySQL would round the pool up");
    // Above MySQL's 128 MB floor, the rest of the machine keeps its reserve.
    $reserve = max(1536, intdiv($total * 35, 100));
    check($gotPool === 128 || $total - $gotPool >= $reserve, "$label: leaves " . ($total - $gotPool) . " MB, under the $reserve MB reserve");
}

// total RAM in MB => memory_limit MB
$limits = [
    'unreadable RAM counts as small' => [0, 256],
    'a 2 GB machine' => [1963, 256],
    'just under 4 GB' => [4095, 256],
    'a 4 GB machine' => [4096, 512],
    'an 8 GB machine' => [8192, 1024],
    'a 16 GB machine' => [16384, 2048],
    'a 64 GB machine keeps the 16 GB ceiling' => [65536, 2048],
];
foreach ($limits as $label => [$total, $limit]) {
    [$got] = bash($php, "php_memory_limit_mb $total");
    check($got === $limit, "$label: memory_limit {$got}M, expected {$limit}M");
}

// The upgrade uses what these functions return. Its own assignment lines are
// run here, so a hard-coded value in their place fails.
$upgrade = (string) file_get_contents("$root/bin/upgrade.sh");
$shared = (string) file_get_contents("$root/bin/shared-functions.sh");

/** The lines of $source that match $pattern, in order. */
function lines(string $source, string $pattern): string
{
    preg_match_all($pattern, $source, $m);
    return implode("\n", array_map('trim', $m[0])) . "\n";
}

// Both forms the upgrade uses, ["x"]="..." in the mysql_settings list and
// mysql_settings["x"]="..." after it, become setting_x="...", so this runs in
// any bash.
$settings = lines($upgrade, '/^\s*(mysql_settings)?\["innodb_buffer_pool_(size|instances)"\]=.*$/m');
$assignments = lines($upgrade, '/^buffer_pool_(mb|size|instances)=.*$/m')
    . preg_replace('/^(mysql_settings)?\["([a-z_]+)"\]=/m', 'setting_$2=', $settings);
check(substr_count($assignments, 'setting_innodb_buffer_pool_instances=') === 2, 'upgrade.sh sets the buffer pool instances for both MySQL branches');
check(substr_count($assignments, 'setting_innodb_buffer_pool_size=') === 1, 'upgrade.sh sets the buffer pool size once');
$mysqlOut = (string) shell_exec('bash -c ' . escapeshellarg(
    $mysql . "total_mem_mb=16000\n" . $assignments
    . 'echo "$setting_innodb_buffer_pool_size"; echo "$setting_innodb_buffer_pool_instances"'
));
[$size, $instances] = array_pad(array_map('trim', explode("\n", trim($mysqlOut))), 2, '');
check($size === '7680M', "upgrade.sh writes innodb_buffer_pool_size $size on a 16 GB machine, expected 7680M");
check($instances === '4', "upgrade.sh writes innodb_buffer_pool_instances $instances on a 16 GB machine, expected 4");

$phpLines = lines($shared, '/^\s*(local )?mem_limit_mb=.*$/m') . lines($shared, '/^\s*local desired_memory_limit=.*$/m');
$phpLines = preg_replace('/^local /m', '', $phpLines);
$directive = trim((string) shell_exec('bash -c ' . escapeshellarg(
    $php . "mem_total_mb=8192\n" . $phpLines . 'echo "$desired_memory_limit"'
)));
check($directive === 'memory_limit = 1024M', "configure_php_ini writes \"$directive\" on an 8 GB machine, expected memory_limit = 1024M");
check(preg_match('/^\s*configure_php_ini "/m', $upgrade) === 1, 'upgrade.sh runs configure_php_ini');

// The custom test import refuses a file over its cap before decoding it. A
// file of that size, of the shape that takes most memory to decode, must
// still decode under the smallest memory_limit above.
$controller = (string) file_get_contents("$root/application/modules/admin/controllers/CustomTestController.php");
if (preg_match('/IMPORT_FILE_MAX_BYTES = ([0-9 *]+);/', $controller, $m) !== 1) {
    check(false, 'CustomTestController has no IMPORT_FILE_MAX_BYTES');
} else {
    $cap = (int) array_product(array_map('intval', explode('*', $m[1])));
    $decode = '$s = "[" . implode(",", array_fill(0, intdiv(' . $cap . ', 4), "[0]")) . "]";'
        . ' echo is_array(json_decode($s, true)) ? "ok" : "fail";';
    $result = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=256M -r ' . escapeshellarg($decode) . ' 2>&1'));
    check($result === 'ok', "a {$cap}-byte import decodes under memory_limit 256M: $result");
}

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "server-memory-sizing: all checks passed\n";
