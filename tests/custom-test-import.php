<?php

declare(strict_types=1);

// Checks Pt_Commons_CustomTestImport: the size cap, the export format and the
// row limits, and that both custom test import actions read files through it.
// Run: php tests/custom-test-import.php

require_once __DIR__ . '/../library/Pt/Commons/CustomTestImport.php';

$failures = 0;
function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ept-custom-test-import-' . getmypid();
mkdir($dir, 0700, true);

/** Writes $content to a file in the test folder and returns its path. */
function file_with(string $content): string
{
    global $dir;
    $file = $dir . DIRECTORY_SEPARATOR . hash('sha256', $content) . '.json';
    file_put_contents($file, $content);
    return $file;
}

/** The error read() gives for $content, or 'ok'. */
function read_error(string $content): string
{
    $payload = Pt_Commons_CustomTestImport::read(file_with($content), $error);
    return $payload === null ? (string) $error : 'ok';
}

/** A minimal export, as exportGenericTests() writes it, with $test merged into its one test. */
function export(array $test = [], array $top = []): array
{
    $base = [
        'scheme' => [
            'scheme_id' => 'mytest',
            'scheme_name' => 'My test',
            'test_format' => null,
            'user_test_config' => ['numberOfTests' => 1],
            'status' => 'active',
        ],
        'possibleResults' => [
            ['scheme_sub_group' => 'TEST', 'sub_scheme' => 'Test 1', 'result_type' => 'qualitative', 'response' => 'Positive', 'result_code' => 'P', 'sort_order' => 1],
        ],
        'config' => null,
        'recommendedTestkits' => ['Kit A'],
    ];
    return array_merge(['format' => 'ept-custom-test', 'version' => 1, 'tests' => [array_merge($base, $test)]], $top);
}

function json(array $value): string
{
    return (string) json_encode($value);
}

$max = Pt_Commons_CustomTestImport::MAX_BYTES;

// The size cap, at the limit and one byte over it.
$valid = json(export());
$atLimit = $valid . str_repeat(' ', $max - strlen($valid));
check(strlen($atLimit) === $max, 'the at-limit file is exactly MAX_BYTES');
check(read_error($atLimit) === 'ok', 'a valid export of exactly MAX_BYTES is read');
// One byte over, with content that is not JSON: refused for its size means the
// file was never decoded.
check(
    read_error(str_repeat('x', $max + 1)) === Pt_Commons_CustomTestImport::ERROR_TOO_LARGE,
    'a file one byte over MAX_BYTES is refused for its size, before it is decoded'
);
check(
    Pt_Commons_CustomTestImport::read($dir . DIRECTORY_SEPARATOR . 'missing.json', $error) === null
        && $error === Pt_Commons_CustomTestImport::ERROR_TOO_LARGE,
    'a missing file is refused'
);

check(read_error('{"format":') === Pt_Commons_CustomTestImport::ERROR_NOT_JSON, 'broken JSON is refused');
check(read_error('"text"') === Pt_Commons_CustomTestImport::ERROR_NOT_JSON, 'JSON that is not an object is refused');

// Files that are JSON but not an export.
$notExport = [
    'no format' => export([], ['format' => null]),
    'another format' => export([], ['format' => 'something-else']),
    'no tests' => export([], ['tests' => []]),
    'tests not a list' => export([], ['tests' => ['a' => []]]),
    'a test that is not an object' => export([], ['tests' => ['text']]),
    'no scheme' => export(['scheme' => null]),
    'scheme not an object' => export(['scheme' => 'text']),
    'no code' => export(['scheme' => ['scheme_name' => 'My test']]),
    'blank name' => export(['scheme' => ['scheme_id' => 'mytest', 'scheme_name' => '  ']]),
    'name not text' => export(['scheme' => ['scheme_id' => 'mytest', 'scheme_name' => ['a']]]),
    'status not text' => export(['scheme' => ['scheme_id' => 'mytest', 'scheme_name' => 'My test', 'status' => ['a']]]),
    'settings not an object' => export(['scheme' => ['scheme_id' => 'mytest', 'scheme_name' => 'My test', 'user_test_config' => 'text']]),
    'config not an object' => export(['config' => 'text']),
    'results not a list' => export(['possibleResults' => 'invalid']),
    'results keyed by name' => export(['possibleResults' => ['a' => ['sub_scheme' => 'Test 1']]]),
    'a result that is not an object' => export(['possibleResults' => ['text']]),
    'a result field that is not text' => export(['possibleResults' => [['sub_scheme' => ['Test 1']]]]),
    'test kits not a list' => export(['recommendedTestkits' => 'Kit A']),
    'a test kit that is not text' => export(['recommendedTestkits' => [['Kit A']]]),
    'a setting that is a list' => export(['scheme' => ['scheme_id' => 'mytest', 'scheme_name' => 'My test', 'user_test_config' => ['passingScore' => [90]]]]),
    'a sort order that is not a number' => export(['possibleResults' => [['sub_scheme' => 'Test 1', 'sort_order' => 'first']]]),
    'a blank sort order' => export(['possibleResults' => [['sub_scheme' => 'Test 1', 'sort_order' => '']]]),
    'a test name that is a number with a fraction' => export(['possibleResults' => [['sub_scheme' => 1.5]]]),
    'a test name that is true' => export(['possibleResults' => [['sub_scheme' => true]]]),
    'a result group that is false' => export(['possibleResults' => [['scheme_sub_group' => false]]]),
];
foreach ($notExport as $label => $payload) {
    $got = read_error(json($payload));
    check($got === Pt_Commons_CustomTestImport::ERROR_NOT_EXPORT, "$label: refused as not an export, got \"$got\"");
}

// Sort orders as the export writes them: a number, a number in text, or none.
foreach (['a number' => 3, 'a number in text' => '3', 'a decimal' => 1.5, 'none' => null] as $label => $order) {
    $got = read_error(json(export(['possibleResults' => [['sub_scheme' => 'Test 1', 'sort_order' => $order]]])));
    check($got === 'ok', "a sort order that is $label is read, got \"$got\"");
}

// A test with no results or settings is still an export.
check(read_error(json(export(['possibleResults' => [], 'config' => null, 'recommendedTestkits' => []]))) === 'ok', 'a test with no results is read');

// The row limits, at each limit and one over it.
$rows = static fn(int $count, int $names): array => array_map(
    static fn(int $i): array => ['sub_scheme' => 'Test ' . ($i % $names), 'response' => "R$i", 'result_code' => "C$i"],
    range(0, $count - 1)
);
$tooMany = Pt_Commons_CustomTestImport::ERROR_TOO_MANY;
$maxResults = Pt_Commons_CustomTestImport::MAX_RESULTS;
$maxNames = Pt_Commons_CustomTestImport::MAX_TEST_NAMES;
$maxTests = Pt_Commons_CustomTestImport::MAX_TESTS;
check(read_error(json(export(['possibleResults' => $rows($maxResults, 1)]))) === 'ok', 'MAX_RESULTS results are read');
check(read_error(json(export(['possibleResults' => $rows($maxResults + 1, 1)]))) === $tooMany, 'one result over MAX_RESULTS is refused');
check(read_error(json(export(['possibleResults' => $rows($maxNames, $maxNames)]))) === 'ok', 'MAX_TEST_NAMES test names are read');
check(read_error(json(export(['possibleResults' => $rows($maxNames + 1, $maxNames + 1)]))) === $tooMany, 'one test name over MAX_TEST_NAMES is refused');
$one = export()['tests'][0];
check(read_error(json(export([], ['tests' => array_fill(0, $maxTests, $one)]))) === 'ok', 'MAX_TESTS tests are read');
check(read_error(json(export([], ['tests' => array_fill(0, $maxTests + 1, $one)]))) === $tooMany, 'one test over MAX_TESTS is refused');

/** Runs tests/lib/render-import-details.php on $content in its own PHP process with $memory. */
function render(string $content, string $memory = '256M'): string
{
    $script = __DIR__ . '/lib/render-import-details.php';
    $command = escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . $memory . ' ' . escapeshellarg($script) . ' ' . escapeshellarg(file_with($content));
    return trim((string) shell_exec($command . ' 2>&1'));
}

// The size is checked before the file is read. A sparse file far over the cap
// is refused under a memory limit too small to read it.
$sparse = $dir . DIRECTORY_SEPARATOR . 'sparse.json';
$handle = fopen($sparse, 'w');
ftruncate($handle, 512 * 1024 * 1024);
fclose($handle);
$probe = 'require ' . var_export(__DIR__ . '/../library/Pt/Commons/CustomTestImport.php', true) . ';'
    . ' Pt_Commons_CustomTestImport::read(' . var_export($sparse, true) . ', $error); echo $error;';
$result = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=64M -r ' . escapeshellarg($probe) . ' 2>&1'));
check($result === Pt_Commons_CustomTestImport::ERROR_TOO_LARGE, "a 512 MB file is refused under memory_limit 64M without being read: $result");
unlink($sparse);

// The form the import details page draws, from the largest first test the
// limits allow: every result row, spread over every test name, with each
// field filled. It must render under the smallest memory_limit.
$fullRow = static fn(int $i): array => [
    'scheme_sub_group' => $i % 2 === 0 ? 'TEST' : 'FINAL', 'sub_scheme' => 'Test ' . ($i % $maxNames),
    'result_type' => 'qualitative', 'response' => "Response $i", 'result_code' => "C$i",
    'display_context' => 'all', 'sort_order' => (string) $i,
];
$settings = ['numberOfTests' => 3, 'passingScore' => '90', 'disableOtherTestkit' => 'no', 'reportVersion' => '2',
    'effectiveDate' => '2026-01-01', 'captureAdditionalDetails' => 'yes', 'additionalDetailLabel' => 'Lot'];
$bigTest = array_merge($one, [
    'scheme' => array_merge($one['scheme'], ['user_test_config' => $settings]),
    'possibleResults' => array_map($fullRow, range(0, $maxResults - 1)),
]);
$largestForm = json(export([], ['tests' => [$bigTest]]));
$result = render($largestForm);
check(str_starts_with($result, 'rendered '), 'the form for the largest test the limits allow (' . strlen($largestForm) . " bytes) renders under memory_limit 256M: $result");

// The largest file the limits let through, every test at its result limit,
// is read and drawn under the same limit.
$tests = [];
for ($i = 0, $size = 0; $i < $maxTests && $size < $max; $i++) {
    $tests[] = $bigTest;
    $size += strlen(json($bigTest));
}
$largest = json(export([], ['tests' => $tests]));
while (strlen($largest) > $max) {
    array_pop($tests);
    $largest = json(export([], ['tests' => $tests]));
}
$result = render($largest);
check(str_starts_with($result, 'rendered '), 'the largest export the limits allow (' . strlen($largest) . " bytes) reads and renders under memory_limit 256M: $result");

// Files that reached the form before and broke it are refused before it.
foreach ([
    'a sort order that is not a number' => export(['possibleResults' => [['sub_scheme' => 'A', 'sort_order' => 'first'], ['sub_scheme' => 'A', 'sort_order' => 2]]]),
    'a setting that is a list' => export(['scheme' => ['scheme_id' => 'mytest', 'scheme_name' => 'My test', 'user_test_config' => ['passingScore' => [90]]]]),
] as $label => $payload) {
    $result = render(json($payload));
    check($result === 'refused: ' . Pt_Commons_CustomTestImport::ERROR_NOT_EXPORT, "$label is refused before the form: $result");
}

// Both import actions read the upload through the shared check and nothing else.
$controller = (string) file_get_contents(__DIR__ . '/../application/modules/admin/controllers/CustomTestController.php');
foreach (['importAction', 'importDetailsAction'] as $action) {
    $body = preg_match('/function ' . $action . '\(\).*?\n    }\n/s', str_replace("\r\n", "\n", $controller), $m) === 1 ? $m[0] : '';
    check($body !== '', "CustomTestController has $action");
    check(str_contains($body, '$this->readImportFile()'), "$action reads the upload with readImportFile()");
    check(!str_contains($body, '$_FILES'), "$action does not read the upload itself");
}
check(
    substr_count($controller, "\$_FILES['importFile']['tmp_name']") === 1
        && str_contains($controller, "Pt_Commons_CustomTestImport::read(\$_FILES['importFile']['tmp_name']"),
    'the uploaded file is opened in one place, Pt_Commons_CustomTestImport::read()'
);

foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    unlink($file);
}
rmdir($dir);

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed.\n");
    exit(1);
}
echo "Custom test import checks passed.\n";
