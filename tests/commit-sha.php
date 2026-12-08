<?php

declare(strict_types=1);

// Checks Pt_Commons_CommitSha against fake install roots, and checks that
// Pt_Commons_LoggerUtility stamps the commit on error-level entries only.
// Needs no database.
// Run: php tests/commit-sha.php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../library/Pt/Commons/CommitSha.php';
require_once __DIR__ . '/../library/Pt/Commons/LoggerUtility.php';

const SHA = '0123456789abcdef0123456789abcdef01234567';
const OTHER_SHA = 'fedcba9876543210fedcba9876543210fedcba98';

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

function makeRoot(array $files): string
{
    $root = sys_get_temp_dir() . '/ept-commit-sha-' . bin2hex(random_bytes(4));
    foreach ($files as $path => $contents) {
        $full = $root . '/' . $path;
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0777, true);
        }
        file_put_contents($full, $contents);
    }
    if (!is_dir($root)) {
        mkdir($root, 0777, true);
    }
    return $root;
}

function removeRoot(string $root): void
{
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}

function shaFor(array $files): ?string
{
    $root = makeRoot($files);
    Pt_Commons_CommitSha::useRoot($root);
    $sha = Pt_Commons_CommitSha::current();
    removeRoot($root);
    return $sha;
}

// Lookup sources.
check(shaFor(['.git/HEAD' => SHA . "\n"]) === SHA, 'A detached HEAD gives its SHA.');
check(shaFor([
    '.git/HEAD' => "ref: refs/heads/master\n",
    '.git/refs/heads/master' => SHA . "\n",
]) === SHA, 'A branch HEAD gives the SHA in its loose ref.');
check(shaFor([
    '.git/HEAD' => "ref: refs/heads/master\n",
    '.git/packed-refs' => "# pack-refs with: peeled fully-peeled sorted\n"
        . OTHER_SHA . " refs/heads/other\n"
        . SHA . " refs/heads/master\n"
        . '^' . OTHER_SHA . "\n",
]) === SHA, 'A packed ref gives its SHA.');
check(shaFor([
    '.git' => "gitdir: main/.git/worktrees/wt\n",
    'main/.git/worktrees/wt/HEAD' => "ref: refs/heads/feature\n",
    'main/.git/worktrees/wt/commondir' => "../..\n",
    'main/.git/refs/heads/feature' => SHA . "\n",
]) === SHA, 'A worktree reads HEAD from its git folder and the ref from the common folder.');
check(shaFor(['.git' => "not a pointer\n"]) === null, 'A .git file without a gitdir line gives null.');
check(shaFor(['VERSION.txt' => SHA . "\n"]) === SHA, 'VERSION.txt gives its SHA when there is no .git.');
check(shaFor([
    '.git/HEAD' => "ref: refs/heads/missing\n",
    'VERSION.txt' => OTHER_SHA . "\n",
]) === OTHER_SHA, 'An unresolvable ref falls back to VERSION.txt.');
check(shaFor(['VERSION.txt' => "not a sha\n"]) === null, 'A VERSION.txt without a SHA gives null.');
check(shaFor([]) === null, 'A root with neither source gives null.');

// Short form, and the kept answer.
$root = makeRoot(['VERSION.txt' => SHA . "\n"]);
Pt_Commons_CommitSha::useRoot($root);
check(Pt_Commons_CommitSha::short() === '0123456', 'short() gives the first 7 characters.');
file_put_contents($root . '/VERSION.txt', OTHER_SHA . "\n");
check(Pt_Commons_CommitSha::current() === SHA, 'The SHA is kept for the rest of the request.');

// Logger stamp. Point ROOT_PATH at the fake root so the log file lands there.
define('ROOT_PATH', $root);
mkdir($root . '/logs');
Pt_Commons_LoggerUtility::logInfo('info entry');
Pt_Commons_LoggerUtility::logWarning('warning entry');
Pt_Commons_LoggerUtility::logError('error entry');
Pt_Commons_LoggerUtility::log('critical', 'critical entry', ['commit' => 'callers']);
$logFiles = glob($root . '/logs/*.log') ?: [];
check(count($logFiles) === 1, 'The logger writes one log file.');
$lines = [];
foreach (file((string) ($logFiles[0] ?? ''), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (preg_match('/app\.\w+: (\w+ entry)/', $line, $m)) {
        $lines[$m[1]] = $line;
    }
}
check(isset($lines['info entry']) && !str_contains($lines['info entry'], '"commit"'), 'Info entries carry no commit.');
check(isset($lines['warning entry']) && !str_contains($lines['warning entry'], '"commit"'), 'Warning entries carry no commit.');
check(isset($lines['error entry']) && str_contains($lines['error entry'], '"commit":"0123456"'), 'Error entries carry the short commit.');
check(isset($lines['critical entry']) && str_contains($lines['critical entry'], '"commit":"callers"'), 'A commit the caller passes is kept.');

Pt_Commons_CommitSha::useRoot(null);
removeRoot($root);

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed.\n");
    exit(1);
}
echo "All commit SHA checks passed.\n";
