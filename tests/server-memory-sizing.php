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

// The upgrade's own lines are run here, so a hard-coded value in their place
// fails. Both forms it uses, ["x"]="..." in the mysql_settings list and
// mysql_settings["x"]="..." after it, become setting_x="...", so this runs in
// any bash. The instances line is set once for each MySQL version branch, and
// each is run on its own.
$toVariable = static fn(string $line): string => preg_replace('/^(mysql_settings)?\["([a-z_]+)"\]=/m', 'setting_$2=', $line);
$computed = lines($upgrade, '/^buffer_pool_(mb|size|instances)=.*$/m');
$sizeLines = lines($upgrade, '/^\s*(mysql_settings)?\["innodb_buffer_pool_size"\]=.*$/m');
check(substr_count($sizeLines, "\n") === 1, 'upgrade.sh sets the buffer pool size once');
foreach ([16000 => '7680M', 1963 => '384M'] as $total => $expected) {
    $size = trim((string) shell_exec('bash -c ' . escapeshellarg(
        $mysql . "total_mem_mb=$total\n" . $computed . $toVariable($sizeLines) . 'echo "$setting_innodb_buffer_pool_size"'
    )));
    check($size === $expected, "upgrade.sh writes innodb_buffer_pool_size $size on a {$total} MB machine, expected $expected");
}

preg_match_all('/^\s*(mysql_settings)?\["innodb_buffer_pool_instances"\]=.*$/m', $upgrade, $m);
check(count($m[0]) === 2, 'upgrade.sh sets the buffer pool instances for both MySQL version branches');
// Two machine sizes with different answers, so a fixed number fails one.
foreach ($m[0] as $n => $line) {
    foreach ([16000 => '4', 4800 => '2'] as $total => $expected) {
        $instances = trim((string) shell_exec('bash -c ' . escapeshellarg(
            $mysql . "total_mem_mb=$total\n" . $computed . $toVariable(trim($line)) . "\n" . 'echo "$setting_innodb_buffer_pool_instances"'
        )));
        check($instances === $expected, 'MySQL branch ' . ($n + 1) . " writes innodb_buffer_pool_instances $instances on a {$total} MB machine, expected $expected");
    }
}

$phpLines = lines($shared, '/^\s*(local )?mem_limit_mb=.*$/m') . lines($shared, '/^\s*local desired_memory_limit=.*$/m');
$phpLines = preg_replace('/^local /m', '', $phpLines);
foreach ([8192 => 'memory_limit = 1024M', 1963 => 'memory_limit = 256M'] as $total => $expected) {
    $directive = trim((string) shell_exec('bash -c ' . escapeshellarg(
        $php . "mem_total_mb=$total\n" . $phpLines . 'echo "$desired_memory_limit"'
    )));
    check($directive === $expected, "configure_php_ini writes \"$directive\" on a {$total} MB machine, expected $expected");
}
check(preg_match('/^\s*configure_php_ini "/m', $upgrade) === 1, 'upgrade.sh runs configure_php_ini');

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "server-memory-sizing: all checks passed\n";
