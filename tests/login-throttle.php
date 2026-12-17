<?php

declare(strict_types=1);

// Checks the participant sign-in lock. It is read from failed attempts in
// user_login_history, not the session, so a client that drops its cookie is still
// locked. It keeps the rule the session counter had: a lock after $maxTemp failures,
// a new cycle after the lock ends, a permanent lock at $maxPerm within one cycle.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/login-throttle.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE user_login_history (history_id INTEGER PRIMARY KEY AUTOINCREMENT, login_context TEXT, user_id TEXT, login_id TEXT,
    login_attempted_datetime TEXT, login_status TEXT, ip_address TEXT, browser TEXT, operating_system TEXT)');

$failures = 0;
$check = function (string $label, $actual, $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
};
$rule = fn(array $ago, int $maxTemp = 3, int $maxPerm = 5, int $ban = 10) => Application_Model_DbTable_UserLoginHistory::lockStateFromFailures(
    array_map(fn($m) => 1_000_000 - $m * 60, $ago),
    $maxTemp,
    $maxPerm,
    $ban,
    1_000_000
);

// The rule on its own. Times are minutes before now.
$check('two failures stay open', $rule([5, 4])['state'], 'open');
$check('three failures lock', $rule([5, 4, 3])['state'], 'temporary');
$check('lock runs from the third failure', $rule([5, 4, 3])['until'], 1_000_000 + 7 * 60);
$check('an ended lock opens again', $rule([30, 29, 28])['state'], 'open');
$check('a failure after an ended lock starts a new cycle', $rule([30, 29, 28, 2])['state'], 'open');
$check('three more after an ended lock lock again', $rule([30, 29, 28, 3, 2, 1])['state'], 'temporary');
// As before, failures during a lock are refused unrecorded and a cycle restarts
// after it, so the permanent limit is reached only when it is at or below the
// temporary one.
$check('a 0-minute lock restarts the cycle each time', $rule([5, 4, 3, 2, 1], 3, 5, 0)['state'], 'open');
$check('limit 0 never locks', $rule([5, 4, 3, 2, 1], 0, 0)['state'], 'open');
$check('permanent at or below the temporary limit', $rule([3, 2], 3, 2)['state'], 'permanent');

// From the table: the failures of one login ID since its last success.
$history = new Application_Model_DbTable_UserLoginHistory();
$add = function (string $loginId, string $status, int $minutesAgo, string $context = 'participant') use ($db): void {
    $db->insert('user_login_history', [
        'login_context' => $context,
        'login_id' => $loginId,
        'login_status' => $status,
        'login_attempted_datetime' => date('Y-m-d H:i:s', time() - $minutesAgo * 60),
    ]);
};
foreach ([5, 4, 3] as $m) {
    $add('lab@example.org', 'failed', $m);
}
$check('three failures in the table lock, whatever the session', $history->participantLockState('lab@example.org', 3, 5, 10)['state'], 'temporary');
$check('other login IDs are not locked', $history->participantLockState('other@example.org', 3, 5, 10)['state'], 'open');
$check('the login ID is trimmed', $history->participantLockState(' lab@example.org ', 3, 5, 10)['state'], 'temporary');

foreach ([9, 8] as $m) {
    $add('ok@example.org', 'failed', $m);
}
$add('ok@example.org', 'success', 7);
$add('ok@example.org', 'failed', 6);
$check('a success ends the count', $history->participantLockState('ok@example.org', 3, 5, 10)['count'], 1);

foreach ([5, 4, 3] as $m) {
    $add('admin@example.org', 'failed', $m, 'admin');
}
$check('admin sign-ins do not count', $history->participantLockState('admin@example.org', 3, 5, 10)['state'], 'open');

foreach ([3000, 2999, 2998] as $m) {
    $add('old@example.org', 'failed', $m);
}
$check('failures older than a day do not count', $history->participantLockState('old@example.org', 3, 5, 10)['count'], 0);

// Same-second rows: row IDs order attempts, so a failure just after a success counts.
$now = date('Y-m-d H:i:s');
foreach (['failed', 'failed', 'success', 'failed'] as $status) {
    $db->insert('user_login_history', ['login_context' => 'participant', 'login_id' => 'tie@example.org', 'login_status' => $status, 'login_attempted_datetime' => $now]);
}
$check('a failure in the same second as a success counts', $history->participantLockState('tie@example.org', 3, 5, 10)['count'], 1);

// The service records each attempt as failed first, then marks its outcome.
$pdo->exec('CREATE TABLE global_config (name TEXT, value TEXT, context TEXT)');
foreach (['enable_login_attempt_ban' => 'yes', 'temporary_login_ban_time' => '10', 'max_attempts_for_temp_ban' => '3', 'max_attempts_for_perm_ban' => '5'] as $name => $value) {
    $db->insert('global_config', ['name' => $name, 'value' => $value]);
}
$throttle = new Application_Service_LoginThrottle();
$throttle->hold('svc@example.org');
$check('the lock is on', $throttle->enabled(), true);
$first = $throttle->recordAttempt('svc@example.org');
$check('an attempt is recorded', $first !== null, true);
$throttle->markAttempt($first, 'inactive', '7');
$check('an inactive account does not count as a failure', $throttle->lockState('svc@example.org')['count'], 0);
foreach ([1, 2, 3] as $n) {
    $throttle->recordAttempt('svc@example.org');
}
$check('three unmarked attempts lock', $throttle->lockState('svc@example.org')['state'], 'temporary');
$throttle->markAttempt($throttle->recordAttempt('svc@example.org'), 'success', '7');
$check('a success unlocks', $throttle->lockState('svc@example.org')['state'], 'open');
$throttle->release();

if ($failures > 0) {
    echo "$failures check(s) failed\n";
    exit(1);
}
echo "login-throttle: all checks passed\n";
