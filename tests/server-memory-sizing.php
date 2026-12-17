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

// The upgrade uses what these functions return. A hard-coded value in its
// place would leave every check above passing.
$upgrade = (string) file_get_contents("$root/bin/upgrade.sh");
$shared = (string) file_get_contents("$root/bin/shared-functions.sh");
check(
    str_contains($upgrade, 'buffer_pool_mb="$(mysql_buffer_pool_mb "$total_mem_mb")"'),
    'upgrade.sh sizes the buffer pool with mysql_buffer_pool_mb'
);
check(
    str_contains($upgrade, '["innodb_buffer_pool_size"]="${buffer_pool_size}"'),
    'upgrade.sh writes the buffer pool size it computed'
);
check(
    preg_match_all('/\["innodb_buffer_pool_instances"\]="([^"]*)"/', $upgrade, $m) === 2
        && array_unique($m[1]) === ['${buffer_pool_instances}'],
    'upgrade.sh writes the computed buffer pool instances for every MySQL version'
);
check(
    str_contains($shared, 'mem_limit_mb=$(php_memory_limit_mb "$mem_total_mb")')
        && str_contains($shared, 'local desired_memory_limit="memory_limit = ${mem_limit_mb}M"'),
    'configure_php_ini writes the memory_limit php_memory_limit_mb returns'
);

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "server-memory-sizing: all checks passed\n";
