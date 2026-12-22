<?php

declare(strict_types=1);

// Checks the Apache steps in bin/upgrade.sh, run through bash with stand-in
// systemctl, apache2ctl and curl commands: reload_apache, apache_site_for
// and check_site.
//
// The upgrade used to report success after a reload killed Apache, and it
// started Apache outside systemd, which left the service marked as failed.
// Run: php tests/upgrade-apache-check.php

$failures = 0;
function check(string $expected, string $actual, string $message): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n  expected: $expected\n  actual:   $actual\n");
    }
}

$script = dirname(__DIR__) . '/bin/upgrade.sh';
$functions = '';
foreach (['apache_is_stale', 'apache_stays_up', 'reload_apache', 'apache_site_for', 'check_site'] as $name) {
    $function = (string) shell_exec('awk ' . escapeshellarg('/^' . $name . '\(\) \{/,/^}/') . ' ' . escapeshellarg($script));
    if ($function === '') {
        fwrite(STDERR, "FAIL: $script has no $name\n");
        exit(1);
    }
    $functions .= $function . "\n";
}

$dir = sys_get_temp_dir() . '/ept-apache-check-' . bin2hex(random_bytes(6));
mkdir("$dir/sites", 0700, true);
register_shutdown_function(static function () use ($dir): void {
    shell_exec('rm -rf ' . escapeshellarg($dir));
});

function bash(string $calls): string
{
    global $functions;
    return trim((string) shell_exec('bash -c ' . escapeshellarg($functions . $calls) . ' 2>&1'));
}

// STATE holds "up" or "down". Each systemctl or apache2ctl action is recorded.
$stubs = 'STATE=' . escapeshellarg("$dir/state") . '; CALLS=' . escapeshellarg("$dir/calls") . '
    : >"$CALLS"
    print() { :; }
    log_action() { :; }
    sleep() { :; }
    apache_is_stale() { [ "$STALE" = 1 ]; }
    apache2ctl() {
        case "$1" in
            -t) [ "$BAD_CONFIG" != 1 ] ;;
            *) echo "ctl-$2" >>"$CALLS"; [ "$STRAY" = 1 ] ;;
        esac
    }
    systemctl() {
        case "$1" in
            is-active) [ "$(cat "$STATE")" = up ] ;;
            reload) echo reload >>"$CALLS"; [ "$DIES_ON_RELOAD" = 1 ] && echo down >"$STATE"; return "${RELOAD_RC:-0}" ;;
            restart) echo restart >>"$CALLS"; [ "$WONT_START" = 1 ] && { echo down >"$STATE"; return 1; }; echo up >"$STATE" ;;
        esac
    }
    result() { reload_apache; echo "rc=$? $(cat "$STATE") $(tr "\n" " " <"$CALLS")"; }
    ';
$cases = [
    ['echo up >"$STATE"', 'rc=0 up reload', 'a healthy Apache is reloaded, not restarted'],
    ['echo up >"$STATE"; DIES_ON_RELOAD=1', 'rc=0 up reload ctl-stop restart', 'an Apache killed by the reload is started again'],
    ['echo up >"$STATE"; RELOAD_RC=1', 'rc=0 up reload restart', 'a failed reload leads to a restart'],
    ['echo up >"$STATE"; STALE=1', 'rc=0 up restart', 'an Apache whose package was replaced is restarted, never reloaded'],
    ['echo down >"$STATE"', 'rc=0 up ctl-stop restart', 'a stopped service is started through systemd'],
    ['echo down >"$STATE"; WONT_START=1', 'rc=1 down ctl-stop restart', 'an Apache that cannot start is reported'],
    ['echo down >"$STATE"; STRAY=1', 'rc=0 up ctl-stop restart', 'an Apache outside systemd gives way to the service'],
    ['echo down >"$STATE"; STRAY=1; WONT_START=1', 'rc=1 down ctl-stop restart ctl-start', 'an Apache outside systemd is put back when the service cannot start'],
    ['echo up >"$STATE"; BAD_CONFIG=1', 'rc=1 up', 'a broken config leaves the running Apache alone'],
];
foreach ($cases as [$setup, $expected, $message]) {
    check($expected, bash($stubs . $setup . '; result'), $message);
}

// The site each instance is served from.
foreach (['one', 'two', 'three', 'four', 'five', 'www', 'none'] as $name) {
    mkdir("$dir/$name/public", 0700, true);
}
file_put_contents("$dir/sites/one.conf", "<VirtualHost *:80>\n    ServerName one.example\n    DocumentRoot \"$dir/one/public\"\n</VirtualHost>\n");
file_put_contents("$dir/sites/two.conf", "<VirtualHost *:80>\nServerName two.example\nDocumentRoot $dir/two/public\n</VirtualHost>\n");
file_put_contents("$dir/sites/two-le-ssl.conf", "<IfModule mod_ssl.c>\n<VirtualHost *:443>\nServerName two.example\nDocumentRoot $dir/two/public/\nSSLEngine on\n</VirtualHost>\n</IfModule>\n");
file_put_contents("$dir/sites/www.conf", "<VirtualHost *:80>\nServerName www.example\nDocumentRoot $dir/www/public\n</VirtualHost>\n<VirtualHost *:443>\nServerName www.example\nDocumentRoot $dir/www/public\n</VirtualHost>\n");
file_put_contents("$dir/sites/three.conf", "<virtualhost 10.0.0.5:8080>\r\n  servername http://three.example:8080\r\n  documentroot $dir/three/public\r\n</virtualhost>\r\n");
file_put_contents("$dir/sites/four.conf", "# DocumentRoot $dir/none/public\n<VirtualHost _default_:80>\nDocumentRoot $dir/four/public\n</VirtualHost>\n");
file_put_contents("$dir/sites/five.conf", "<VirtualHost [::1]:8080>\nServerAlias *.five.example five.example\nDocumentRoot $dir/five/public\n</VirtualHost>\n");
$sites = [
    'one' => 'http one.example 80 127.0.0.1',
    'two' => 'https two.example 443 127.0.0.1',
    'three' => 'http three.example 8080 10.0.0.5',
    'four' => 'http localhost 80 127.0.0.1',
    'five' => 'http five.example 8080 [::1]',
    'www' => 'https www.example 443 127.0.0.1',
    'none' => '',
];
foreach ($sites as $name => $expected) {
    check($expected, bash('apache_site_for ' . escapeshellarg("$dir/$name/public") . ' ' . escapeshellarg("$dir/sites")), "site of $name");
}

// Which answers count as a working site. curl exits 7 when nothing listens.
$curl = 'sleep() { :; }
    hostname() { echo "$ADDRS"; }
    apache_site_for() { echo "$SITE"; }
    curl() { echo x >>' . escapeshellarg("$dir/tries") . '; n=$(wc -l <' . escapeshellarg("$dir/tries") . '); set -- $CODES; [ "$n" -gt $# ] && n=$#; shift $((n - 1)); printf %s "$1"; [ "$1" != 000 ] || return 7; }
    rm -f ' . escapeshellarg("$dir/tries") . '
    SITE="http one.example 80 127.0.0.1"
    result() { out="$(check_site /x)"; echo "rc=$? $out"; }
    ';
$answers = [
    ['CODES=200', 'rc=0 200 http://one.example/', 'a page is an answer'],
    ['CODES=302', 'rc=0 302 http://one.example/', 'a redirect is an answer'],
    ['CODES=403', 'rc=0 403 http://one.example/', 'an access rule is an answer'],
    ['CODES="503 000 200"', 'rc=0 200 http://one.example/', 'a slow start gets another try'],
    ['CODES="000 200"; ADDRS="10.0.0.5 fe80::1"; sleep() { echo slept; }', 'rc=0 200 http://one.example/', 'Apache on another address of the server is found'],
    ['CODES=500', 'rc=1 500 http://one.example/', 'a server error is reported'],
    ['CODES=000', 'rc=1 000 http://one.example/', 'no answer is reported'],
    ['CODES=200; SITE="https a.example 8443 127.0.0.1"', 'rc=0 200 https://a.example:8443/', 'another port is part of the address'],
    ['CODES=000; SITE=""', 'rc=0', 'an instance with no site is not a failure'],
];
foreach ($answers as [$setup, $expected, $message]) {
    check($expected, bash($curl . $setup . '; result'), $message);
}

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo 'upgrade Apache checks: ' . (count($cases) + count($sites) + count($answers)) . " passed\n";
