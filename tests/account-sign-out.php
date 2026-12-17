<?php

declare(strict_types=1);

// Checks that a signed-in session ends when its account is turned off, removed or
// given a new password elsewhere, and survives the user's own password change.
// Also checks the admin sign-in lock: temporary only, never permanent.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/account-sign-out.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE data_manager (dm_id INTEGER PRIMARY KEY, password TEXT, status TEXT)');
$pdo->exec('CREATE TABLE system_admin (admin_id INTEGER PRIMARY KEY, password TEXT, status TEXT)');
$pdo->exec('CREATE TABLE global_config (name TEXT, value TEXT, context TEXT)');
$pdo->exec('CREATE TABLE user_login_history (history_id INTEGER PRIMARY KEY AUTOINCREMENT, login_context TEXT, user_id TEXT, login_id TEXT,
    login_attempted_datetime TEXT, login_status TEXT, ip_address TEXT, browser TEXT, operating_system TEXT)');

$failures = 0;
$check = function (string $label, $actual, $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
};
$Stamp = Application_Service_AccountStamp::class;

$db->insert('data_manager', ['dm_id' => 1, 'password' => 'hash-1', 'status' => 'active']);
$dm = new Zend_Session_Namespace('datamanagers');
$dm->dm_id = 1;
$dm->credentialStamp = $Stamp::stamp('hash-1');
$check('an unchanged account stays signed in', $Stamp::dataManagerRevoked($dm), false);

$db->update('data_manager', ['password' => 'hash-2'], ['dm_id = ?' => 1]);
$check('a password changed elsewhere signs out', $Stamp::dataManagerRevoked($dm), true);

$dm->credentialStamp = $Stamp::stamp('hash-2');
$check('your own change keeps you signed in', $Stamp::dataManagerRevoked($dm), false);

$db->update('data_manager', ['status' => 'inactive'], ['dm_id = ?' => 1]);
$check('a turned-off account signs out', $Stamp::dataManagerRevoked($dm), true);

$db->delete('data_manager', ['dm_id = ?' => 1]);
$check('a removed account signs out', $Stamp::dataManagerRevoked($dm), true);

$db->insert('system_admin', ['admin_id' => 5, 'password' => 'admin-hash', 'status' => 'active']);
$admin = new Zend_Session_Namespace('administrators');
$admin->admin_id = 5;
unset($admin->credentialStamp);
$check('a session from before stamps signs in again', $Stamp::adminRevoked($admin), true);
$admin->credentialStamp = $Stamp::stamp('admin-hash');
$check('a stamped admin stays signed in', $Stamp::adminRevoked($admin), false);
$db->update('system_admin', ['password' => 'reset-hash'], ['admin_id = ?' => 5]);
$check('an admin reset elsewhere signs out', $Stamp::adminRevoked($admin), true);
$check('the session keeps no password hash', str_contains((string) $admin->credentialStamp, 'admin-hash'), false);

// Admin sign-in lock: three failures lock; admins are never locked for good.
foreach (['enable_login_attempt_ban' => 'yes', 'temporary_login_ban_time' => '10', 'max_attempts_for_temp_ban' => '3', 'max_attempts_for_perm_ban' => '2'] as $name => $value) {
    $db->insert('global_config', ['name' => $name, 'value' => $value]);
}
$adminThrottle = new Application_Service_LoginThrottle('admin');
$participantThrottle = new Application_Service_LoginThrottle();
foreach ([1, 2, 3] as $n) {
    $adminThrottle->recordAttempt('boss@example.org');
}
$check('three admin failures lock', $adminThrottle->lockState('boss@example.org')['state'], 'temporary');
$check('admin failures do not lock the participant login ID', $participantThrottle->lockState('boss@example.org')['state'], 'open');
$check('admin rows carry the admin context', $db->fetchOne("SELECT COUNT(*) FROM user_login_history WHERE login_context = 'admin'"), '3');
foreach ([1, 2] as $n) {
    $participantThrottle->recordAttempt('lab@example.org');
}
$check('the same limits lock a participant for good', $participantThrottle->lockState('lab@example.org')['state'], 'permanent');

if ($failures > 0) {
    echo "$failures check(s) failed\n";
    exit(1);
}
echo "account-sign-out: all checks passed\n";
