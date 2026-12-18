<?php

declare(strict_types=1);

// Checks the cleanup of API request and reply copies under uploads/track-api:
// recent copies get secrets hidden, old copies are deleted, and a folder that
// cannot be checked, or is a link, raises an error instead of passing as empty.
// Works in the real uploads/track-api, so it skips when that folder holds copies.
// Run: php tests/api-tracking-files.php

require_once __DIR__ . '/lib/sqlite-app.php';

$root = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'track-api';
if (is_link($root) || glob("$root/*/*") !== []) {
    echo "api-tracking-files: skipped, uploads/track-api holds files\n";
    exit(0);
}
// Empty folders left by other tests.
foreach (['requests', 'responses'] as $kind) {
    @rmdir("$root/$kind");
}
@rmdir($root);

$failures = 0;
$check = function (string $label, $actual, $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
};
$F = Pt_Commons_ApiTrackingFiles::class;
$write = function (string $kind, string $id, string $json, int $age = 0) use ($root): string {
    @mkdir("$root/$kind", 0777, true);
    $path = "$root/$kind/$id.json.zip";
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString("$id.json", $json);
    $zip->close();
    touch($path, time() - $age);
    return $path;
};
$read = function (string $path): string {
    $zip = new ZipArchive();
    $zip->open($path);
    $text = (string) $zip->getFromIndex(0);
    $zip->close();
    return $text;
};
$cleanup = function () use ($root): void {
    foreach (['requests', 'responses'] as $kind) {
        if (is_link("$root/$kind")) {
            unlink("$root/$kind");
            continue;
        }
        @chmod("$root/$kind", 0777);
        foreach (glob("$root/$kind/*") ?: [] as $file) {
            unlink($file);
        }
        @rmdir("$root/$kind");
    }
    @chmod($root, 0777);
    @rmdir($root);
};

try {
    $check('no folder means nothing to do', file_exists($root) ? [] : $F::folders(), []);

    $leaked = $write('requests', 'leaked', '{"userId":"lab@example.org","key":"hunter2"}', 3600);
    $clean = $write('requests', 'clean', '{"userId":"lab@example.org","key":"(hidden)"}', 3600);
    $cleanTime = filemtime($clean);
    $reply = $write('responses', 'reply', '{"data":{"authToken":"tok-123"}}', 3600);
    $old = $write('requests', 'old', '{"key":"ancient"}', 100 * 86400);

    [$rewritten] = $F::redactRecent(3 * 86400, true);
    $check('dry run counts the two recent leaked copies', $rewritten, 2);
    $check('dry run changes nothing', str_contains($read($leaked), 'hunter2'), true);

    [$rewritten] = $F::redactRecent(3 * 86400, false);
    $check('two recent copies rewritten', $rewritten, 2);
    $check('password hidden', str_contains($read($leaked), 'hunter2'), false);
    $check('other fields kept', str_contains($read($leaked), 'lab@example.org'), true);
    $check('token in a reply hidden', str_contains($read($reply), 'tok-123'), false);
    clearstatcache();
    $check('already clean copy left as it is', filemtime($clean), $cleanTime);
    $check('old copy not rewritten', str_contains($read($old), 'ancient'), true);

    [$pruned] = $F::pruneOlderThan(90, false);
    $check('one old copy deleted', $pruned, 1);
    $check('old copy gone', file_exists($old), false);
    $check('recent copies kept', file_exists($leaked) && file_exists($reply), true);

    $raised = function (callable $fn): bool {
        try {
            $fn();
            return false;
        } catch (RuntimeException) {
            return true;
        }
    };
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        chmod($root, 0000);
        clearstatcache();
        $check('unreadable track-api raises', $raised(fn () => $F::folders()), true);
        chmod($root, 0777);
        chmod("$root/requests", 0000);
        clearstatcache();
        $check('unreadable requests folder raises', $raised(fn () => $F::folders()), true);
        chmod("$root/requests", 0777);
    }
    foreach (glob("$root/responses/*") ?: [] as $file) {
        unlink($file);
    }
    rmdir("$root/responses");
    $outside = sys_get_temp_dir() . '/ept-track-api-outside-' . bin2hex(random_bytes(4));
    mkdir($outside);
    symlink($outside, "$root/responses");
    $check('linked folder raises', $raised(fn () => $F::folders()), true);
    unlink("$root/responses");
    rmdir($outside);
} finally {
    $cleanup();
}

if ($failures > 0) {
    echo "$failures check(s) failed\n";
    exit(1);
}
echo "api-tracking-files: all checks passed\n";
