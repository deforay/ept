<?php

declare(strict_types=1);

// Checks who may download an export from public/temporary: an admin any file,
// anyone else only a file one of their own responses named, and nobody a file
// outside the folder, a hidden file or a PHP file. Also checks that Apache
// sends /temporary/ to index.php and that the old /d/ route is gone.
// Works in a scratch folder, never the install's own.
// Run: php tests/temporary-files.php

// The session starts first: the app setup below may print notices, and a
// session cannot start once output has begun.
$scratch = sys_get_temp_dir() . '/ept-temporary-' . bin2hex(random_bytes(6));
$folder = "$scratch/temporary";
mkdir("$folder/sub", 0777, true);
ini_set('session.use_cookies', '0');
ini_set('session.save_path', $scratch);
session_start();

require_once __DIR__ . '/lib/sqlite-app.php';

$failures = 0;
$check = function (string $label, $actual, $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
};
$T = Pt_Commons_TemporaryFiles::class;

foreach (['export.xlsx', 'a+b c.pdf', 'sub/form.pdf', '.htaccess', 'index.php', 'sub/.hidden/x.pdf'] as $name) {
    @mkdir(dirname("$folder/$name"), 0777, true);
    file_put_contents("$folder/$name", 'x');
}
file_put_contents("$scratch/outside.xlsx", 'x');
symlink("$scratch/outside.xlsx", "$folder/link.xlsx");
$T::$folder = $folder;

// resolve()
$check('a plain name', $T::resolve('export.xlsx'), 'export.xlsx');
$check('an address', $T::resolve('/temporary/export.xlsx'), 'export.xlsx');
$check('a sub-folder', $T::resolve('sub/form.pdf'), 'sub/form.pdf');
$check('spaces and plus', $T::resolve('a+b c.pdf'), 'a+b c.pdf');
$check('surrounding space', $T::resolve(" export.xlsx\n"), 'export.xlsx');
$check('missing', $T::resolve('nope.xlsx'), null);
$check('a folder', $T::resolve('sub'), null);
$check('up and out', $T::resolve('../outside.xlsx'), null);
$check('up and back in', $T::resolve('sub/../export.xlsx'), 'export.xlsx');
$check('a link out', $T::resolve('link.xlsx'), null);
$check('a hidden file', $T::resolve('.htaccess'), null);
$check('a hidden folder', $T::resolve('sub/.hidden/x.pdf'), null);
$check('a PHP file', $T::resolve('index.php'), null);
$check('a NUL byte', $T::resolve("export.xlsx\0.pdf"), null);
$check('empty', $T::resolve(''), null);

// namesIn()
$check('a bare name', $T::namesIn("export.xlsx\n"), ['export.xlsx']);
$check('JSON file', $T::namesIn('{"file":"export.xlsx"}'), ['export.xlsx']);
$check('JSON fileName', $T::namesIn('{"status":"ok","fileName":"sub\/form.pdf"}'), ['sub/form.pdf']);
$check('JSON with neither', $T::namesIn('{"status":"ok"}'), []);
$check('JSON file not a string', $T::namesIn('{"file":["export.xlsx"]}'), []);
$check('broken JSON', $T::namesIn('{"file":'), []);
$check('empty body', $T::namesIn("  \n"), []);

// grant() and isGranted() in a session
$check('nothing granted yet', $T::isGranted('export.xlsx'), false);
$T::grantFromBody('{"file":"export.xlsx"}');
$check('granted by a JSON body', $T::isGranted('export.xlsx'), true);
$check('another file stays refused', $T::isGranted('a+b c.pdf'), false);
$T::grantFromBody('a+b c.pdf');
$check('granted by a bare body', $T::isGranted('a+b c.pdf'), true);
$T::grantFromBody(str_repeat(' ', Pt_Commons_TemporaryFiles::MAX_BODY_BYTES) . 'sub/form.pdf');
$check('a long body grants nothing', $T::isGranted('sub/form.pdf'), false);
$T::grantFromBody('index.php');
$check('a refused name is not granted', isset($_SESSION[$T]['index.php']), false);
$T::grant('/temporary/sub/form.pdf');
$check('granted by address', $T::isGranted('sub/form.pdf'), true);
$_SESSION[$T] = [];
for ($i = 0; $i <= Pt_Commons_TemporaryFiles::MAX_FILES; $i++) {
    $_SESSION[$T]["old-$i.xlsx"] = ['at' => time()];
}
$T::grant('export.xlsx');
$check('the list stays capped', count($_SESSION[$T]), Pt_Commons_TemporaryFiles::MAX_FILES);
$check('the newest grant is kept', $T::isGranted('export.xlsx'), true);
$check('the oldest grant goes first', isset($_SESSION[$T]['old-0.xlsx']), false);

// A grant holds for one account, one version of the file, and one hour
$_SESSION[$T] = [];
$_SESSION['datamanagers'] = ['dm_id' => 5];
$T::grant('export.xlsx');
$check('the data manager who made it', $T::isGranted('export.xlsx'), true);
$_SESSION['datamanagers'] = ['dm_id' => 6];
$check('another data manager in the same browser', $T::isGranted('export.xlsx'), false);
unset($_SESSION['datamanagers']);
$check('the same browser once signed out', $T::isGranted('export.xlsx'), false);
$_SESSION['datamanagers'] = ['dm_id' => 5];
file_put_contents("$folder/export.xlsx", 'y');
$check('the same name written again with other content', $T::isGranted('export.xlsx'), false);
$T::grant('export.xlsx');
$check('the new version, once granted', $T::isGranted('export.xlsx'), true);
$_SESSION[$T]['export.xlsx']['at'] = time() - Pt_Commons_TemporaryFiles::GRANT_SECONDS - 1;
$check('an old grant', $T::isGranted('export.xlsx'), false);
$_SESSION[$T]['export.xlsx'] = time();
$check('a grant in the old form', $T::isGranted('export.xlsx'), false);
unset($_SESSION['datamanagers']);

$_SESSION[$T] = [];
$_SESSION['administrators'] = ['admin_id' => 7];
$check('an admin may have any file', $T::isGranted('sub/form.pdf'), true);
$T::grant('export.xlsx');
$check('an admin needs no grants', $_SESSION[$T], []);
unset($_SESSION['administrators']);
session_write_close();
$check('no session, no file', $T::isGranted('export.xlsx'), false);

// The web server sends /temporary/ to index.php before it serves files that exist
$root = dirname(__DIR__);
$htaccess = (string) file_get_contents("$root/public/.htaccess");
$rule = strpos($htaccess, 'RewriteRule ^temporary/. index.php [NC,L]');
$fileRule = strpos($htaccess, 'RewriteCond %{REQUEST_FILENAME} -s');
$check('the temporary rule exists', $rule !== false, true);
$check('the temporary rule comes first', $rule !== false && $fileRule !== false && $rule < $fileRule, true);
$temporaryHtaccess = (string) file_get_contents("$root/public/temporary/.htaccess");
// A rewrite rule there would replace the root one for this folder
$check('public/temporary/.htaccess has no rewrite rules', preg_match('/^\s*Rewrite/mi', $temporaryHtaccess), 0);

// The old /d/ route served any file to anyone
$bootstrap = (string) file_get_contents("$root/application/Bootstrap.php");
$check('no /d/ route', str_contains($bootstrap, "'d/:"), false);
$check('no DownloadController', is_file("$root/application/controllers/DownloadController.php"), false);
$check('the response hook is set', str_contains($bootstrap, 'setResponse(new Pt_Commons_HttpResponse())'), true);

// Headers come from the extension, and only PDFs and images open in the browser
$headers = implode("\n", Pt_Commons_FileDownload::headers("$folder/sub/form.pdf"));
$check('a PDF opens inline', str_contains($headers, 'Content-Disposition: inline'), true);
$check('a PDF is not sandboxed', str_contains($headers, 'sandbox'), false);
file_put_contents("$folder/page.html", '<script>');
$headers = implode("\n", Pt_Commons_FileDownload::headers("$folder/page.html"));
$check('HTML is saved, not shown', str_contains($headers, 'Content-Disposition: attachment'), true);
$check('HTML is not served as HTML', str_contains($headers, 'Content-Type: application/octet-stream'), true);
$check('nosniff', str_contains($headers, 'X-Content-Type-Options: nosniff'), true);

exec('rm -rf ' . escapeshellarg($scratch));

if ($failures > 0) {
    echo "$failures check(s) failed.\n";
    exit(1);
}
echo "temporary-files: all checks passed.\n";
