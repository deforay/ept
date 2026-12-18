<?php

// Checks the security headers the app sends with every page.

require_once __DIR__ . '/../library/Pt/Commons/SecurityHeaders.php';

$failures = 0;
$check = function (bool $ok, string $what) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
};

$plain = Pt_Commons_SecurityHeaders::forRequest([]);
$check(($plain['X-Content-Type-Options'] ?? '') === 'nosniff', 'nosniff on every page');
$check(($plain['X-Frame-Options'] ?? '') === 'SAMEORIGIN', 'frames from this site only');
$check(($plain['Referrer-Policy'] ?? '') === 'strict-origin-when-cross-origin', 'referrer policy');
$check(!isset($plain['Content-Security-Policy']), 'CSP is report-only, so it blocks nothing');
$check(str_contains($plain['Content-Security-Policy-Report-Only'] ?? '', "frame-ancestors 'self'"), 'CSP limits framing');
$check(!isset($plain['Strict-Transport-Security']), 'no HSTS over plain HTTP');
$check(!isset(Pt_Commons_SecurityHeaders::forRequest(['HTTPS' => 'off'])['Strict-Transport-Security']), 'no HSTS when HTTPS is off');

$secure = Pt_Commons_SecurityHeaders::forRequest(['HTTPS' => 'on']);
$check(($secure['Strict-Transport-Security'] ?? '') === 'max-age=31536000', 'HSTS over HTTPS, this host only');

// Every external host a page loads from must be allowed, or the report-only
// CSP logs a warning on each page view.
$csp = Pt_Commons_SecurityHeaders::contentSecurityPolicy();
$hosts = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../application', FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (!str_ends_with($file->getFilename(), '.phtml')) {
        continue;
    }
    preg_match_all('#<(?:script|link)\b[^>]*\b(?:src|href)=["\'](https://[^/"\']+)#i', (string) file_get_contents($file->getPathname()), $m);
    foreach ($m[1] as $host) {
        $hosts[$host] = true;
    }
}
foreach (array_keys($hosts) as $host) {
    $check(str_contains($csp, $host), "CSP allows $host");
}

if ($failures > 0) {
    echo "$failures check(s) failed" . PHP_EOL;
    exit(1);
}
echo 'All security header checks passed' . PHP_EOL;
