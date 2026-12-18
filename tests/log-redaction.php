<?php

declare(strict_types=1);

// Checks that passwords, tokens and keys never reach the logs: the API request
// copies, the audit log details and the app log context.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/log-redaction.php

require_once __DIR__ . '/lib/sqlite-app.php';

$failures = 0;
$check = function (string $label, $actual, $expected) use (&$failures): void {
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
};
$R = Pt_Commons_Redact::class;
$hidden = Pt_Commons_Redact::MASK;

// Which keys are secret.
foreach (['password', 'newPassword', 'oldPassword', 'smtp_password', 'authToken', 'auth_token', 'api-key', 'apiKey',
    'client_secret', 'otp', 'email_change_token_hash', 'password_reset_token', 'key', 'Authorization', 'download_link'] as $key) {
    $check("$key is secret", $R::isSecretKey($key), true);
}
foreach (['force_password_reset', 'forcePasswordReset', 'password_reset_expires_at', 'api_token_generated_datetime',
    'tokenGeneratedOn', 'username', 'primary_email', 'keyword', 'monkey', 'shipment_id', 'session'] as $key) {
    $check("$key is not secret", $R::isSecretKey($key), false);
}

// Values at any depth, in arrays, objects and JSON strings.
$in = [
    'userId' => 'lab@example.org',
    'key' => 'hunter2',
    'appVersion' => '2.1',
    'data' => ['profile' => ['newPassword' => 'n3w', 'name' => 'Lab'], 'rows' => [['authToken' => 'abc', 'x' => 1]]],
    'empty' => ['password' => ''],
    'flag' => ['otp' => false],
    'json' => '{"token":"t0k","ok":1}',
];
$out = $R::value($in);
$check('top-level key hidden', $out['key'], $hidden);
$check('other values kept', [$out['userId'], $out['appVersion']], ['lab@example.org', '2.1']);
$check('nested password hidden', $out['data']['profile']['newPassword'], $hidden);
$check('nested name kept', $out['data']['profile']['name'], 'Lab');
$check('token in a list row hidden', $out['data']['rows'][0], ['authToken' => $hidden, 'x' => 1]);
$check('empty secret stays empty', $out['empty']['password'], '');
$check('boolean secret flag kept', $out['flag']['otp'], false);
$check('JSON string redacted inside', $out['json'], '{"token":"' . $hidden . '","ok":1}');
$check('object redacted', $R::value((object) ['password' => 'p', 'a' => 'b']), ['password' => $hidden, 'a' => 'b']);
$check('JSON document redacted', $R::value('{"auth":{"authToken":"z"}}'), '{"auth":{"authToken":"' . $hidden . '"}}');
$check('plain text with a secret pair', $R::value('password: plain'), 'password: ' . $hidden);
$check('plain text untouched', $R::value('Lab 12: result positive'), 'Lab 12: result positive');

// Text that may not be valid JSON, such as a cut-off preview or a URL.
$check('JSON text', $R::text('{"userId":"a","key":"s3cr\"et","n":2'), '{"userId":"a","key":"' . $hidden . '","n":2');
$check('cut-off value', $R::text('{"password":"abc'), '{"password":"' . $hidden . '"');
$check('query string', $R::text('/reset?token=abc123&lang=fr'), '/reset?token=' . $hidden . '&lang=fr');
$check('unquoted JSON value', $R::text('{"otp": 123456}'), '{"otp": ' . $hidden . '}');

// URLs: query values, Zend path pairs, signed links and DSN credentials.
$check('query token', $R::url('/api/init/get?authToken=abc&x=2'), '/api/init/get?authToken=' . $hidden . '&x=2');
$check('path token', $R::url('/auth/verify/token/ABC'), '/auth/verify/token/' . $hidden);
$check('path token after a secret action', str_contains($R::url('/auth/new-password/token/ABC'), 'ABC'), false);
$check('signed download', $R::url('/dl/XYZ'), '/dl/' . $hidden);
$check('API report link', $R::url('/api/participant/download-report/LINK/MTI='), '/api/participant/download-report/' . $hidden . '/MTI=');
$check('full URL', $R::url('https://ept.example.org/auth/verify/token/ABC'), 'https://ept.example.org/auth/verify/token/' . $hidden);
$check('DSN credentials', $R::url('smtps://user:pw@host:465'), 'smtps://' . $hidden . '@host:465');
$check('ordinary path kept', $R::url('/admin/participants/edit/id/5'), '/admin/participants/edit/id/5');

// Review findings.
$check('nested JSON preview', $R::text('{"data":{"password":"abc"},'), '{"data":{"password":"' . $hidden . '"},');
$check('JSON text after spaces', $R::value(['data' => '  {"password":"abc"}']), ['data' => '{"password":"' . $hidden . '"}']);
$secret = 'kept';
$withReference = ['key' => &$secret];
$R::value($withReference);
$check('caller variable unchanged', $secret, 'kept');
$throwing = new class () implements JsonSerializable {
    public function jsonSerialize(): mixed
    {
        throw new RuntimeException('no');
    }
};
$check('object that cannot be encoded', $R::value(['x' => $throwing]), ['x' => $hidden]);
$check('password length setting readable', $R::isSecretKey('participant_login_password_length'), false);
$check('isPtTestNotPerformed readable', $R::isSecretKey('isPtTestNotPerformed'), false);

// Review pass 2.
$check('individual report link', $R::url('/api/participant/download/AbC123/MTI='), '/api/participant/download/' . $hidden . '/MTI=');
$check('report credential as a parameter name', $R::params(['module' => 'api', 'controller' => 'participant', 'action' => 'download', 'AbC123' => 'MTI=']),
    ['module' => 'api', 'controller' => 'participant', 'action' => 'download', $hidden => $hidden]);
$check('other params kept', $R::params(['module' => 'admin', 'id' => '5', 'password' => 'x']), ['module' => 'admin', 'id' => '5', 'password' => $hidden]);
$check('encoded query name', str_contains($R::url('/api/init/get?auth%54oken=ABC'), 'ABC'), false);
$check('URL inside a stack trace', str_contains($R::logText('Error at https://ept.org/auth/new-password/token/ABC:12:3'), 'ABC'), false);
$check('path inside a message', str_contains($R::logText('failed for /auth/verify/token/ABC'), 'ABC'), false);
$check('SQL value in a message', str_contains($R::logText("UPDATE data_manager SET auth_token = 'ABC' WHERE dm_id = 3"), 'ABC'), false);
$check('fcm_serverkey is secret', $R::isSecretKey('fcm_serverkey'), true);
$check('BOM before JSON', str_contains((string) json_encode($R::value(['data' => "\xEF\xBB\xBF{\"password\":\"ABC\"}"])), 'ABC'), false);
$check('malformed embedded JSON', str_contains((string) json_encode($R::value(['data' => '{"password":"ABC"'])), 'ABC'), false);
$check('bearer header', $R::text('Authorization: Bearer ABC'), 'Authorization: ' . $hidden);
$check('escaped JSON inside a preview', str_contains($R::text('{"data":"{\\"password\\":\\"ABC\\"}"},'), 'ABC'), false);
$check('action names are not parameter names', $R::url('/admin/data-managers/reset-password/id/5'), '/admin/data-managers/reset-password/id/5');
$check('token_identify_id readable', $R::isSecretKey('token_identify_id'), false);
$check('session_hash readable', $R::isSecretKey('session_hash'), false);
$check('must-change flag readable', $R::isSecretKey('Must change password at next login'), false);
$check('integer secret hidden', $R::value(['OTP' => 123456]), ['OTP' => $hidden]);

// Review pass 3.
$check('long malformed JSON value', str_contains((string) json_encode($R::value(['data' => '{"password":"ABC' . str_repeat('x', 16000)])), 'ABC'), false);
$check('nested URL in an array', $R::value(['params' => ['url' => '/dl/XYZ']]), ['params' => ['url' => '/dl/' . $hidden]]);
$check('URL in a JSON list row', str_contains((string) $R::value('{"url":"/dl/ABC"}'), 'ABC'), false);
$check('NUL-cut query name', str_contains($R::url('/api/init/get?authToken%00_id=ABC'), 'ABC'), false);
$check('bracket query name', str_contains($R::url('/x?emailConfig[password]=ABC'), 'ABC'), false);
$check('report link, other case', str_contains((string) json_encode($R::params(['module' => 'api', 'controller' => 'participant', 'action' => 'Download', 'AbC123' => 'MTI='])), 'AbC123'), false);
$check('report link in the query', str_contains($R::url('/api/participant/download?AbC123=MTI='), 'AbC123'), false);
$check('zero-width space before JSON', str_contains((string) json_encode($R::value(['data' => "\u{200B}" . '{"password":"ABC"}'])), 'ABC'), false);
$check('backtick SQL identifier', str_contains($R::text('UPDATE t SET `auth_token` = "ABC"'), 'ABC'), false);
$check('single-quoted value with a space', $R::text("password = 'my password'"), "password = '" . $hidden . "'");
$check('cookie header', $R::text('Cookie: foo=abc; PHPSESSID=ABC'), 'Cookie: ' . $hidden);
$check('escaped JSON key', str_contains($R::text('{"pass\\u0077ord":"ABC",'), 'ABC'), false);
$check('login redirect', str_contains($R::url('/auth/index/next/L2RsL0FCQw=='), 'L2RsL0FCQw'), false);
$check('static method call kept', $R::text('PHP Warning: resetToken::issue()'), 'PHP Warning: resetToken::issue()');
$traceException = (static fn (string $password) => new RuntimeException('x'))('arg-secret');
$check('trace has no arguments', str_contains($R::trace($traceException), 'arg-secret'), false);
// Review pass 4.
$check('login redirect parameter', $R::params(['controller' => 'auth', 'action' => 'index', 'next' => 'L2RsL0FCQw==']), ['controller' => 'auth', 'action' => 'index', 'next' => $hidden]);
$check('signed link under a base path', $R::url('/ept/dl/ABC'), '/ept/dl/' . $hidden);
$check('space before a URL', str_contains((string) json_encode($R::value(['u' => ' /dl/ABC'])), 'ABC'), false);
$check('URL inside a sentence', str_contains((string) json_encode($R::value(['note' => 'See /dl/ABC'])), 'ABC'), false);
$check('URL in malformed JSON', str_contains((string) $R::value('{"url":"/dl/ABC",'), 'ABC'), false);
$check('NUL before JSON', str_contains((string) json_encode($R::value(['data' => "\0" . '{"password":"ABC"}'])), 'ABC'), false);
$check('escaped JSON after 2000 bytes', str_contains($R::text('{"data":"' . str_repeat('x', 3000) . '{\\"password\\":\\"ABC\\"}"},'), 'ABC'), false);
$check('password with a semicolon', str_contains($R::text('password=ab;cd&x=1'), 'cd'), false);
$check('password with a comma', str_contains($R::text('password: ab,cd'), 'cd'), false);
$check('too many keys fails closed', str_contains($R::text(str_repeat('a=b ', 25000) . 'password=LATE'), 'LATE'), false);
// Peak memory, so short-lived allocations count too.
$peakOf = function (callable $work): int {
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $work();
    return memory_get_peak_usage() - $before;
};
$check('long text uses little memory', $peakOf(fn () => $R::text(str_repeat('a=b ', 40000))) < 4 * 1024 * 1024, true);
$check('slash-heavy text uses little memory', $peakOf(fn () => $R::value(['x' => str_repeat('/a', 400000)])) < 8 * 1024 * 1024, true);
$check('large embedded JSON uses little memory', $peakOf(fn () => $R::value(['x' => '[' . str_repeat('{"a":1},', 100000) . '{"a":1}]'])) < 8 * 1024 * 1024, true);

// Review pass 5.
$check('report link under a base path', $R::url('/ept/api/participant/download/ABC/MTI='), '/ept/api/participant/download/' . $hidden . '/MTI=');
$check('signed link under a deep path', $R::url('/one/two/three/four/dl/ABC'), '/one/two/three/four/dl/' . $hidden);
$check('numeric secret before a quoted one', str_contains($R::logText('{"otp":123,"password": "ABC"}'), 'ABC'), false);
$check('quoted secret with a space after another', str_contains($R::logText('{"otp":123,"password":"my secret"}'), 'secret"'), false);
$check('secret list hidden whole', str_contains($R::logText('{"password":["ABC", "DEF"]}'), 'DEF'), false);
$check('escaped URL in malformed JSON', str_contains($R::logText('{"url":"\\/dl\\/ABC",'), 'ABC'), false);
$check('query next hidden', str_contains($R::url('/auth/index?next=L2RsL0FCQw=='), 'L2RsL0FCQw'), false);
$check('array route values do not warn', $R::params(['module' => [], 'controller' => 'x']), ['module' => [], 'controller' => 'x']);
$check('qualified quoted SQL identifier', str_contains($R::text("WHERE `dm`.`auth_token` = 'ABC'"), 'ABC'), false);
$check('bracket inside a quoted list item', str_contains($R::logText('{"password":["A]BC", "DEF"]}'), 'DEF'), false);
$check('unclosed secret list hides the line', str_contains($R::logText('{"password":["ABC", "DEF"'), 'DEF'), false);
$check('comma-quote inside a secret', str_contains($R::text('password=ab,"cd'), 'cd'), false);
$check('query hidden after a report link', str_contains($R::url('/api/participant/download/ABC/MTI=?AbC=1'), 'AbC=1'), false);
$check('query hidden after a signed link', str_contains($R::url('/dl/ABC/?x=SECRET'), 'SECRET'), false);
$started = microtime(true);
$R::value(['x' => str_repeat('.', 64000)]);
$R::value(['x' => str_repeat('a.', 32000)]);
$check('long runs of dots scan quickly', microtime(true) - $started < 0.2, true);
$inputMemory = memory_get_usage();
$nested = json_decode('{"a":[' . str_repeat('{"b":{"c":1}},', 60000) . '{"b":{"c":1}}]}');
$inputMemory = memory_get_usage() - $inputMemory;
$check('nested objects use less memory than the input', $peakOf(fn () => $R::value(['d' => $nested])) < $inputMemory, true);
$check('nested object secret hidden', $R::value(['o' => json_decode('{"p":{"password":"ABC"}}')]), ['o' => ['p' => ['password' => $hidden]]]);
$check('escaped key after a dot', str_contains($R::text('a.\\u0070assword=SECRET'), 'SECRET'), false);
$started = microtime(true);
$R::value(['x' => str_repeat('"otp":1,', 80000) . str_repeat('x', 1000)]);
$check('consecutive numeric secrets scan quickly', microtime(true) - $started < 0.3, true);
$check('long camel-case key uses little memory', $peakOf(fn () => $R::value(['x' => str_repeat('aB', 1000000) . '=1'])) < 32 * 1024 * 1024, true);
$check('long key counts as secret', $R::isSecretKey(str_repeat('a', 300)), true);
$check('text past the size limit is hidden', str_ends_with($R::text(str_repeat('x ', 600000)), $hidden), true);
$check('dotted names still checked', $R::text('smtp.password=ABC'), 'smtp.password=' . $hidden);
$started = microtime(true);
$R::text(str_repeat('token=x ', 16000));
$R::logText(str_repeat('a', 32000));
$R::url(str_repeat('/ab', 11000));
$R::text(str_repeat('a=b ', 8000));
$check('long text redacts quickly', microtime(true) - $started < 0.5, true);

// Audit log changes: secret fields record only that they changed.
$changes = Application_Model_DbTable_AuditLog::changes(
    ['password' => 'old', 'smtp' => ['password' => 'a'], 'auth_token' => 'x', 'force_password_reset' => '0', 'name' => 'A'],
    ['password' => 'new', 'smtp' => ['password' => 'b'], 'auth_token' => 'y', 'force_password_reset' => '1', 'name' => 'B']
);
$byField = array_column($changes, null, 'field');
$check('password change hidden', [$byField['password']['from'], $byField['password']['to']], [$hidden, $hidden]);
$check('nested password hidden', $byField['smtp.password']['to'], $hidden);
$check('token change hidden', $byField['auth_token']['to'], $hidden);
$check('reset flag readable', $byField['force_password_reset']['to'], '1');
$check('name readable', $byField['name']['to'], 'B');
$changes = Application_Model_DbTable_AuditLog::changes(['list' => []], ['list' => [['authToken' => 'abc']]]);
$check('secret inside a list value hidden', str_contains($changes[0]['to'], 'abc'), false);

$changes = Application_Model_DbTable_AuditLog::changes(['list' => [['token' => 'old']]], ['list' => [['token' => 'new']]]);
$check('hidden change inside a list still recorded', count($changes), 1);
$changes = Application_Model_DbTable_AuditLog::changes(['customTest' => ['token' => $hidden], 'pass' => '80'], ['customTest' => ['token' => 'real'], 'pass' => '80'], [], [], true);
$check('masked snapshot secret is not a change', $changes, []);
$changes = Application_Model_DbTable_AuditLog::changes(['mail' => ['password' => 'old']], ['mail' => ['password' => $hidden]]);
$check('change to the literal mask still recorded', count($changes), 1);
$changes = Application_Model_DbTable_AuditLog::changes(['mail' => ['password' => $hidden]], ['mail' => ['password' => 'new']]);
$check('change from the literal mask still recorded', count($changes), 1);

// Audit details: facts, snapshot and list rows.
$audit = new Application_Model_DbTable_AuditLog();
$build = new ReflectionMethod($audit, 'buildDetails');
$details = json_decode((string) $build->invoke($audit, [
    'facts' => ['Password' => 'p4ss', 'OTP' => 123456, 'Payload' => "\xEF\xBB\xBF" . '{"password":"bom-secret"}', 'Passwords reset' => 3, 'Page' => '/auth/verify/token/ABC'],
    'snapshot' => ['customTest' => ['token' => 'snap-secret'], 'pass' => '80'],
    'list' => ['title' => 'Rows', 'rows' => ['{"authToken":"row-secret"}']],
], [], ''), true);
$facts = array_column($details['facts'], 'value', 'label');
$check('secret fact hidden', $facts['Password'], $hidden);
$check('count fact readable', $facts['Passwords reset'], '3');
$check('integer secret fact hidden', $facts['OTP'], $hidden);
$check('BOM JSON fact redacted', str_contains($facts['Payload'], 'bom-secret'), false);
$check('page fact URL redacted', $facts['Page'], '/auth/verify/token/' . $hidden);
$check('snapshot secret hidden', str_contains(json_encode($details['snapshot']), 'snap-secret'), false);
$check('snapshot value kept', $details['snapshot']['pass'], '80');
$check('list row JSON redacted', str_contains($details['list']['rows'][0], 'row-secret'), false);

// API request copies: the sign-in password and the new token never reach disk.
$pdo->exec('CREATE TABLE track_api_requests (api_track_id INTEGER PRIMARY KEY AUTOINCREMENT, transaction_id TEXT, requested_by TEXT,
    requested_on TEXT, number_of_records INTEGER, request_type TEXT, test_type TEXT, api_url TEXT, data_format TEXT)');
$transactionId = 'redaction-test-' . bin2hex(random_bytes(6));
(new Application_Service_ApiServices())->addApiTracking($transactionId, 1, 1, 'login', 'common', '/api/login?authToken=url-secret',
    ['userId' => 'lab@example.org', 'key' => 'hunter2', 'appVersion' => '2.1'],
    ['status' => 'success', 'data' => ['authToken' => 'tok-123', 'name' => 'Lab']], 'json');
$folder = realpath(UPLOAD_PATH) . '/track-api';
$read = function (string $kind) use ($folder, $transactionId): string {
    $zip = new ZipArchive();
    $path = "$folder/$kind/$transactionId.json.zip";
    if ($zip->open($path) !== true) {
        return '';
    }
    $text = (string) $zip->getFromIndex(0);
    $zip->close();
    unlink($path);
    return $text;
};
$request = $read('requests');
$response = $read('responses');
$check('request copy written', str_contains($request, 'lab@example.org'), true);
$check('request copy has no password', str_contains($request, 'hunter2'), false);
$check('response copy written', str_contains($response, 'Lab'), true);
$check('response copy has no token', str_contains($response, 'tok-123'), false);
$check('stored API URL has no token', $db->fetchOne('SELECT api_url FROM track_api_requests WHERE transaction_id = ?', [$transactionId]), '/api/login?authToken=' . $hidden);

// App log context.
$logged = [];
$handler = new class ($logged) extends Monolog\Handler\AbstractProcessingHandler {
    public function __construct(private array &$records)
    {
        parent::__construct();
    }

    protected function write(Monolog\LogRecord $record): void
    {
        $this->records[] = $record->context;
    }
};
$property = new ReflectionProperty(Pt_Commons_LoggerUtility::class, 'loggers');
$loggers = $property->getValue();
$logger = new Monolog\Logger('test');
$logger->pushHandler($handler);
$property->setValue(null, ['app' => $logger] + (is_array($loggers) ? $loggers : []));
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/auth/reset-password?token=abc123';
$exception = new RuntimeException('boom');
$callerPassword = 'mine';
$referenced = ['password' => &$callerPassword];
Pt_Commons_LoggerUtility::log('info', 'test', $referenced);
$check('caller password variable unchanged', $callerPassword, 'mine');
$logged = [];
Pt_Commons_LoggerUtility::log('info', 'test', ['password' => 'p', 'params' => ['authToken' => 't', 'id' => 4], 'exception' => $exception,
    'url' => '/auth/new-password/token/ABC', 'referrer' => 'https://x.org/dl/XYZ',
    'stack' => 'at https://x.org/auth/verify/token/STACK:1:2', 'sql' => new RuntimeException("SQL: auth_token = 'MSG'")]);
$context = $logged[0] ?? [];
$check('context password hidden', $context['password'] ?? null, $hidden);
$check('nested context token hidden', $context['params'] ?? null, ['authToken' => $hidden, 'id' => 4]);
$check('exception kept as class and message', [$context['exception']['class'] ?? null, $context['exception']['message'] ?? null], ['RuntimeException', 'boom']);
$check('context url token hidden', str_contains((string) ($context['url'] ?? 'ABC'), 'ABC'), false);
$check('stack URL hidden', str_contains((string) ($context['stack'] ?? 'STACK'), 'STACK'), false);
$check('exception message redacted', str_contains((string) json_encode($context['sql'] ?? 'MSG'), 'MSG'), false);
$check('context referrer link hidden', $context['referrer'] ?? null, 'https://x.org/dl/' . $hidden);
$check('request token hidden', $context['request'] ?? null, 'GET /auth/reset-password?token=' . $hidden);

if ($failures > 0) {
    echo "$failures check(s) failed\n";
    exit(1);
}
echo "All log redaction checks passed\n";
