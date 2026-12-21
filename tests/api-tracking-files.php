<?php

declare(strict_types=1);

// Checks the cleanup of API request and reply copies under uploads/track-api:
// recent copies get secrets hidden, old copies are deleted, and a folder that
// cannot be checked, or is a link, raises an error instead of passing as empty.
// Works in a scratch uploads folder, never the install's own.
// Run: php tests/api-tracking-files.php

require_once __DIR__ . '/lib/sqlite-app.php';

$uploads = sys_get_temp_dir() . '/ept-uploads-' . bin2hex(random_bytes(6));
mkdir($uploads);
Pt_Commons_ApiTrackingFiles::$uploads = $uploads;
$root = $uploads . DIRECTORY_SEPARATOR . 'track-api';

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
// Removes the scratch uploads folder only.
$cleanup = function () use ($uploads, $root): void {
    foreach (['requests', 'responses'] as $kind) {
        if (is_link("$root/$kind")) {
            unlink("$root/$kind");
            continue;
        }
        @chmod("$root/$kind", 0700);
        foreach (glob("$root/$kind/*") ?: [] as $file) {
            unlink($file);
        }
        @rmdir("$root/$kind");
    }
    @chmod($root, 0700);
    @rmdir($root);
    @rmdir($uploads);
};

try {
    $check('no folder means nothing to do', $F::folders(), []);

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

    // Stored URLs: all rows, or only the last few days.
    $pdo->exec('CREATE TABLE track_api_requests (api_track_id INTEGER PRIMARY KEY AUTOINCREMENT, requested_on TEXT, api_url TEXT)');
    $db->insert('track_api_requests', ['requested_on' => date('Y-m-d H:i:s'), 'api_url' => '/api/init/get?authToken=NEW']);
    $db->insert('track_api_requests', ['requested_on' => date('Y-m-d H:i:s', time() - 30 * 86400), 'api_url' => '/api/init/get?authToken=OLD']);
    $db->insert('track_api_requests', ['requested_on' => date('Y-m-d H:i:s'), 'api_url' => '/api/login']);
    $check('dry run counts the recent URL', $F::redactStoredUrls($db, 7, true), 1);
    $check('recent URL redacted', $F::redactStoredUrls($db, 7, false), 1);
    $urls = $db->fetchCol('SELECT api_url FROM track_api_requests ORDER BY api_track_id');
    $check('only the recent URL changed', $urls, ['/api/init/get?authToken=(hidden)', '/api/init/get?authToken=OLD', '/api/login']);
    $check('all rows when no window', $F::redactStoredUrls($db, null, false), 1);
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        // A copy that cannot be rewritten is reported, not counted as done.
        $stuck = $write('requests', 'stuck', '{"key":"still-here"}', 60);
        chmod("$root/requests", 0500);
        clearstatcache();
        $check('failed rewrite raises', $raised(fn () => $F::redactRecent(3 * 86400, false)), true);
        chmod("$root/requests", 0700);
        $check('failed copy keeps its content for the next run', str_contains($read($stuck), 'still-here'), true);
        $F::redactRecent(3 * 86400, false);
        $check('next run hides it', str_contains($read($stuck), 'still-here'), false);

        // An unreadable copy is reported, and the others are still rewritten.
        $locked = $write('requests', 'locked', '{"key":"locked-secret"}', 60);
        $other = $write('responses', 'other', '{"authToken":"other-secret"}', 60);
        chmod($locked, 0000);
        $check('unreadable copy raises', $raised(fn () => $F::redactRecent(3 * 86400, false)), true);
        $check('other copies still rewritten', str_contains($read($other), 'other-secret'), false);
        chmod($locked, 0600);
        $F::redactRecent(3 * 86400, false);
        $check('unlocked copy hidden next run', str_contains($read($locked), 'locked-secret'), false);

        // An old copy that cannot be deleted is reported.
        $stale = $write('requests', 'stale', '{}', 100 * 86400);
        chmod("$root/requests", 0500);
        clearstatcache();
        $check('failed delete raises', $raised(fn () => $F::pruneOlderThan(90, false)), true);
        chmod("$root/requests", 0700);
        $check('failed delete keeps the copy', file_exists($stale), true);
        $F::pruneOlderThan(90, false);

        chmod($root, 0000);
        clearstatcache();
        $check('unreadable track-api raises', $raised(fn () => $F::folders()), true);
        chmod($root, 0700);
        chmod("$root/requests", 0000);
        clearstatcache();
        $check('unreadable requests folder raises', $raised(fn () => $F::folders()), true);
        chmod("$root/requests", 0700);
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
