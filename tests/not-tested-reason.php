<?php

declare(strict_types=1);

// Checks the one-phrase "why not tested" text used by the results exports and the
// participant report, the server check on a "could not test" response, and the
// timezone label on the export date headers.
// Needs no database.
// Run: php tests/not-tested-reason.php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../application/models/DbTable/ResponseNotTestedReasons.php';
require_once __DIR__ . '/../library/Pt/Commons/DateUtility.php';
require_once __DIR__ . '/../library/Pt/Commons/TranslateUtility.php';
require_once __DIR__ . '/../application/services/Shipments.php';

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

$reasons = Application_Model_DbTable_ResponseNotTestedReasons::class;

// "Other" shows what the site typed, not the word "Other".
check($reasons::reasonText(9999, 'Other', 'Power cut all week') === 'Power cut all week', 'Other shows the comment');
check($reasons::reasonText('9999', 'Other', ' Power cut ') === 'Power cut', 'Other with a string id shows the trimmed comment');
check($reasons::reasonText(9999, 'Other', '') === 'Other', 'Other with no comment falls back to the reason');

// A listed reason shows the reason, even when a comment was also typed.
check($reasons::reasonText(3, 'Reagent Stock Out', '') === 'Reagent Stock Out', 'listed reason shows the reason');
check($reasons::reasonText(3, 'Reagent Stock Out', 'Laptop stolen') === 'Reagent Stock Out', 'listed reason ignores a stray comment');

// Old rows with no reason still show their comment.
check($reasons::reasonText(null, null, 'Kits expired') === 'Kits expired', 'no reason falls back to the comment');
check($reasons::reasonText(null, null, null) === '', 'nothing gives an empty string');

$timezone = date_default_timezone_get();
date_default_timezone_set('UTC');
check(Pt_Commons_DateUtility::appTimezoneLabel() !== '', 'UTC has a label');
// The server refuses a "could not test" response the form would refuse.
$problem = Application_Service_Shipments::notTestedReasonProblem(...);
$notTested = ['isPtTestNotPerformed' => 'yes'];
check($problem(['isPtTestNotPerformed' => 'no']) === null, 'a tested response needs no reason');
check($problem([]) === null, 'a response without the not-tested flag needs no reason');
check($problem($notTested) !== null, 'a not-tested response needs a reason');
check($problem($notTested + ['ptNotTestedReason' => '']) !== null, 'an empty reason is refused');
check($problem($notTested + ['ptNotTestedReason' => 'abc']) !== null, 'a reason that is not an id is refused');
check($problem($notTested + ['ptNotTestedReason' => '0']) !== null, 'reason id 0 is refused');
check($problem($notTested + ['ptNotTestedReason' => '3']) === null, 'a listed reason is enough');
check($problem($notTested + ['ptNotTestedReason' => '3', 'ptNotTestedComments' => '']) === null, 'a listed reason needs no comment');
check($problem($notTested + ['ptNotTestedReason' => '9999']) !== null, 'Other needs a comment');
check($problem($notTested + ['ptNotTestedReason' => '9999', 'ptNotTestedComments' => '   ']) !== null, 'Other with a blank comment is refused');
check($problem($notTested + ['ptNotTestedReason' => '9999', 'ptNotTestedComments' => 'Power cut']) === null, 'Other with a comment is accepted');
check($problem($notTested + ['isDraft' => 'yes'], true) === null, 'a TB draft is not checked');
check($problem($notTested + ['isDraft' => 'no'], true) !== null, 'a TB submission is checked');
check($problem($notTested + ['isDraft' => 'yes']) !== null, 'a scheme without drafts ignores isDraft');

// Each response save runs the check before it writes anything, and only the TB
// save, the one scheme with drafts, lets a draft through.
foreach (['updateDtsResults', 'updateVlResults', 'updateEidResults', 'updateRecencyResults', 'updateCovid19Results', 'updateGenericTestResults', 'updateTbResults'] as $method) {
    $reflection = new ReflectionMethod(Application_Service_Shipments::class, $method);
    $lines = file($reflection->getFileName());
    $body = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    // The whole rejection block must be there: a call whose result is ignored, or
    // a block that sets the message but does not return, would still save.
    $block = '/\$notTestedProblem = self::notTestedReasonProblem\(\$params(?:, allowDraft: true)?\);\s*'
        . 'if \(\$notTestedProblem !== null\) \{\s*'
        . '\$alertMsg->message = \$this->translator->_\(\$notTestedProblem\);\s*'
        . 'return false;\s*\}/';
    $call = preg_match($block, $body, $found, PREG_OFFSET_CAPTURE) ? strpos($body, 'self::notTestedReasonProblem($params', $found[0][1]) : false;
    check(substr_count($body, 'notTestedReasonProblem(') === 1, "$method checks the not-tested reason more than once or in another form");
    $write = preg_match('/->(update|insert|delete)\s*\(|->query\s*\(/', $body, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : PHP_INT_MAX;
    check($call !== false, "$method does not refuse a response that fails the not-tested check");
    check($call !== false && $call < $write, "$method writes before it checks the not-tested reason");
    $allowsDraft = $call !== false && str_starts_with(substr($body, $call), 'self::notTestedReasonProblem($params, allowDraft: true)');
    check($allowsDraft === ($method === 'updateTbResults'), "$method: only the TB save lets a draft through");
}

// The app's save checks the reason the same way, reading it from notTestedReason,
// the field the app sends and the save stores, and refuses before it writes.
$apiFile = __DIR__ . '/../application/services/ApiServices.php';
$apiSource = (string) file_get_contents($apiFile);
$apiStart = strpos($apiSource, 'function saveShipmentDetailsFromAPI(');
$apiEnd = $apiStart === false ? false : strpos($apiSource, "\n    public function ", $apiStart + 1);
$apiBody = $apiStart === false ? '' : substr($apiSource, $apiStart, $apiEnd === false ? null : $apiEnd - $apiStart);
$apiBlock = '/\$notTestedProblem = Application_Service_Shipments::notTestedReasonProblem\(\s*'
    . '\[\'ptNotTestedReason\' => \$param\[\'notTestedReason\'\] \?\? null\] \+ \$param\s*\);\s*'
    . 'if \(\$notTestedProblem !== null\) \{\s*'
    . '\$this->db->rollBack\(\);\s*'
    . 'return \[\'status\' => \'fail\', \'message\' => \$notTestedProblem\];\s*\}/';
$apiCall = preg_match($apiBlock, $apiBody, $apiFound, PREG_OFFSET_CAPTURE) ? $apiFound[0][1] : false;
$apiWrite = preg_match('/->(update|insert|delete)\s*\(/', $apiBody, $apiMatch, PREG_OFFSET_CAPTURE) ? $apiMatch[0][1] : PHP_INT_MAX;
check($apiCall !== false, 'the app save does not refuse a response that fails the not-tested check');
check($apiCall !== false && $apiCall < $apiWrite, 'the app save writes before it checks the not-tested reason');
check(str_contains($apiBody, "\$data['pt_not_tested_reason'] = \$param['notTestedReason']"), 'the app save stores the reason from a field other than the one it checks');

check(!str_contains(Pt_Commons_DateUtility::appTimezoneLabel(), '+'), 'UTC label carries no offset');
date_default_timezone_set('Asia/Kolkata');
check(str_contains(Pt_Commons_DateUtility::appTimezoneLabel(), 'UTC+05:30'), 'a fixed-offset zone shows its offset');
date_default_timezone_set('America/New_York');
check(!str_contains(Pt_Commons_DateUtility::appTimezoneLabel(), 'UTC'), 'a daylight-saving zone shows no single offset');
date_default_timezone_set($timezone);

// The TB All Sites' Results export picks its reason in SQL. Run that exact expression
// on SQLite: the form saves an empty comment for a listed reason, so the listed reason
// must show, and "Other" must show the lab's comment.
$allSitesSql = (string) file_get_contents(__DIR__ . '/../application/models/Reports/getTbAllSitesResultsSheet.sql');
$reasonExpr = preg_match('/(CASE\s+WHEN shipment_participant_map\.pt_not_tested_reason = 9999.*?END) AS `Reason for No Submission`/s', $allSitesSql, $m) ? $m[1] : null;
check($reasonExpr !== null, 'All Sites SQL picks the reason with the 9999 CASE');
if ($reasonExpr !== null) {
    $lite = new PDO('sqlite::memory:');
    $lite->exec('CREATE TABLE shipment_participant_map (pt_not_tested_reason INT, pt_test_not_performed_comments TEXT)');
    $lite->exec('CREATE TABLE r_response_not_tested_reasons (ntr_reason TEXT)');
    $allSitesReason = static function ($reasonId, $reasonName, $comment) use ($lite, $reasonExpr) {
        $lite->exec('DELETE FROM shipment_participant_map');
        $lite->exec('DELETE FROM r_response_not_tested_reasons');
        $lite->prepare('INSERT INTO shipment_participant_map VALUES (?, ?)')->execute([$reasonId, $comment]);
        $lite->prepare('INSERT INTO r_response_not_tested_reasons VALUES (?)')->execute([$reasonName]);
        return $lite->query("SELECT $reasonExpr FROM shipment_participant_map, r_response_not_tested_reasons")->fetchColumn();
    };
    check($allSitesReason(3, ' Reagent Stock Out', '') === 'Reagent Stock Out', 'All Sites: a listed reason with an empty comment shows the reason');
    check($allSitesReason(3, 'Reagent Stock Out', 'Ran out in May') === 'Reagent Stock Out', 'All Sites: a listed reason shows the reason, not the comment');
    check($allSitesReason(9999, 'Other', 'Power cut') === 'Power cut', 'All Sites: Other shows the comment');
    check($allSitesReason(9999, 'Other', '  ') === 'Other', 'All Sites: Other with a blank comment falls back to Other');
    check($allSitesReason(null, null, null) === null, 'All Sites: a lab that tested has no reason');
}

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "not-tested-reason: all checks passed\n";
