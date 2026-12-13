<?php

declare(strict_types=1);

// Checks the one-phrase "why not tested" text used by the results exports and the
// participant report, and the timezone label on the export date headers.
// Needs no database.
// Run: php tests/not-tested-reason.php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../application/models/DbTable/ResponseNotTestedReasons.php';
require_once __DIR__ . '/../library/Pt/Commons/DateUtility.php';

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
check(!str_contains(Pt_Commons_DateUtility::appTimezoneLabel(), '+'), 'UTC label carries no offset');
date_default_timezone_set('Asia/Kolkata');
check(str_contains(Pt_Commons_DateUtility::appTimezoneLabel(), 'UTC+05:30'), 'a fixed-offset zone shows its offset');
date_default_timezone_set('America/New_York');
check(!str_contains(Pt_Commons_DateUtility::appTimezoneLabel(), 'UTC'), 'a daylight-saving zone shows no single offset');
date_default_timezone_set($timezone);

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "not-tested-reason: all checks passed\n";
