<?php

declare(strict_types=1);

// Checks that no report layout divides by a count that can be zero without first
// checking the count is above zero. A shipment with no responses, or with every
// response excluded, has zero counts, and PHP stops the report with a division
// error. A participation rate with nothing to divide by prints '-'. A summary
// with no sample results leaves out its sample table. The counts themselves print
// as they are.
// The mtbept layouts are left out: they change only when the mtbept team asks.
// Run: php tests/report-rate-guards.php

$failures = 0;
$checked = 0;

/** Report a failure. */
function fail(string $message): void
{
    global $failures;
    $failures++;
    echo "FAIL: $message\n";
}

/**
 * The [start, end] offsets of each block that opens with $opening, matched by
 * braces.
 *
 * @return list<array{0: int, 1: int}>
 */
function guardedBlocks(string $source, string $opening): array
{
    $blocks = [];
    $offset = 0;
    while (($start = strpos($source, $opening, $offset)) !== false) {
        $depth = 0;
        for ($i = $start + strlen($opening) - 1, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                break;
            }
        }
        $blocks[] = [$start, $i];
        $offset = $start + 1;
    }
    return $blocks;
}

$participation = "\\\$participantPerformance\[(?<q>['\"])(?<count>valid_responses|total_shipped|total_responses)\k<q>\]";
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../scheduled-jobs/report-layouts', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = $file->getPathname();
    if (!str_ends_with($path, '.phtml') || str_contains($path, '/mtbept/')) {
        continue;
    }
    $name = substr($path, strlen(__DIR__) + 4);
    $source = (string) file_get_contents($path);
    $lineAt = static fn (int $offset): int => substr_count($source, "\n", 0, $offset) + 1;
    $isComment = static function (int $offset) use ($source): bool {
        $lineStart = strrpos(substr($source, 0, $offset), "\n");
        $from = $lineStart === false ? 0 : $lineStart + 1;
        return str_starts_with(ltrim(substr($source, $from, $offset - $from)), '//');
    };

    // A participation rate: guarded on its own line, before the division.
    preg_match_all("/\/\s*\(?$participation/", $source, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as $index => [$division, $offset]) {
        if ($isComment($offset)) {
            continue;
        }
        $checked++;
        $count = $matches['count'][$index][0];
        $lineStart = (int) strrpos(substr($source, 0, $offset), "\n");
        $before = substr($source, $lineStart, $offset - $lineStart);
        $lineEnd = strpos($source, "\n", $offset);
        $line = substr($source, $lineStart, ($lineEnd === false ? strlen($source) : $lineEnd) - $lineStart);
        if (!preg_match("/\\\$participantPerformance\[['\"]{$count}['\"]\] > 0 \?/", $before)) {
            fail("$name:" . $lineAt($offset) . " divides by $count without checking it is above zero first");
        } elseif (str_contains($line, '<td') && !str_contains($line, ": '-')")) {
            fail("$name:" . $lineAt($offset) . " does not print '-' for a rate with nothing to divide by");
        }
    }

    // A summary's participant count and a sample's responder count: guarded on
    // their own line before the division, or inside a block that runs only when
    // the count is above zero. A cell prints '-'.
    preg_match_all('/\/\s*(?<divisor>\$partCount\b|\$sample\["number_responded"\]|\$denom\b)/', $source, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches['divisor'] as [$divisor, $offset]) {
        if ($isComment($offset)) {
            continue;
        }
        $checked++;
        $inBlock = false;
        foreach (guardedBlocks($source, "if ($divisor > 0) {") as [$start, $end]) {
            $inBlock = $inBlock || ($offset > $start && $offset < $end);
        }
        $lineStart = (int) strrpos(substr($source, 0, $offset), "\n");
        $before = substr($source, $lineStart, $offset - $lineStart);
        $lineEnd = strpos($source, "\n", $offset);
        $line = substr($source, $lineStart, ($lineEnd === false ? strlen($source) : $lineEnd) - $lineStart);
        if (!$inBlock && !str_contains($before, "($divisor > 0 ?") && !str_contains($before, "= $divisor > 0 ?")) {
            fail("$name:" . $lineAt($offset) . " divides by $divisor without checking it is above zero first");
        } elseif (str_contains($line, '<td') && !str_contains($line, ": '-')")) {
            fail("$name:" . $lineAt($offset) . " does not print '-' for a rate with nothing to divide by");
        }
    }

    // A sample table's average rate: the mean of the samples that had responses,
    // or '-' when none had.
    preg_match_all('/\$sampPerAvg\s*\/\s*\(?(?<divisor>\$\w+)/', $source, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches['divisor'] as [$divisor, $offset]) {
        $checked++;
        $lineStart = (int) strrpos(substr($source, 0, $offset), "\n");
        $before = substr($source, $lineStart, $offset - $lineStart);
        if ($divisor !== '$sampPerCount' || !str_contains($before, '($sampPerCount > 0 ?')) {
            fail("$name:" . $lineAt($offset) . " averages the sample rates over $divisor, not over the samples that had responses");
        }
    }
    // Each average needs its counter started at 0 and counted up, once per sample
    // with responses, in a block that also adds that sample's rate.
    $averages = preg_match_all('/\$sampPerAvg\s*\/\s*\(?\$sampPerCount\b/', $source);
    $counted = preg_match_all('/if \((\$partCount|\$sample\["number_responded"\]|\$denom) > 0\) \{\s*(?:\$rowPct = [^;]+;\s*)?\$sampPerAvg \+= [^;]+;\s*\$sampPerCount\+\+;\s*\}/', $source);
    $started = preg_match_all('/\$sampPerCount = 0;/', $source);
    if ($averages !== $counted || $averages !== $started) {
        fail("$name: $averages sample average(s), but $counted counted up and $started started at 0");
    }

    // A summary's sample count: every division inside a block that runs only when
    // there are sample results, or guarded inline on its own line.
    $blocks = guardedBlocks($source, 'if ($sampleCount > 0) {');
    // The block still draws the table it builds.
    foreach ($blocks as [$start, $end]) {
        if (!str_contains(substr($source, $start, $end - $start), '$pdf->writeHTML($sampleCode')) {
            fail("$name:" . $lineAt($start) . ' builds the sample table but never writes it to the PDF');
        }
    }
    preg_match_all('/\/\s*\(?\$sampleCount\b/', $source, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as [$division, $offset]) {
        if ($isComment($offset)) {
            continue;
        }
        $checked++;
        $inBlock = false;
        foreach ($blocks as [$start, $end]) {
            $inBlock = $inBlock || ($offset > $start && $offset < $end);
        }
        $lineStart = (int) strrpos(substr($source, 0, $offset), "\n");
        $inline = str_contains(substr($source, $lineStart, $offset - $lineStart), '($sampleCount > 0) ?');
        if (!$inBlock && !$inline) {
            fail("$name:" . $lineAt($offset) . ' divides by $sampleCount outside a check that there are sample results');
        }
    }

    // A rate kept in a variable carries its own '%' or '-', so it never prints a
    // made-up 0% for a rate with nothing to divide by.
    if (preg_match_all('/\$(\w+) = \(?\$\w+ > 0 \? round\([^;]*\* 100[^;]*: 0\)?;/', $source, $zeroRates)) {
        foreach (array_unique($zeroRates[1]) as $rate) {
            if (preg_match('/\$' . $rate . " \\. '/", $source)) {
                fail("$name prints \$$rate but falls back to 0 when there is nothing to divide by");
            }
        }
    }
    if (preg_match("/(?<!\\\$partCount > 0 \? )round\(\(\\\$avg \/ \\\$n\), 2\) \. '%/", $source)) {
        fail("$name prints an average percentage without checking there were participants to divide by");
    }
    if (preg_match("/round\(\(\\\$avg \/ \\\$n\), 2\) \. '%' : '(?!-')/", $source)) {
        fail("$name prints something other than '-' for an average with no participants");
    }

    // A summary's reference row lines up with its sample columns, so each
    // reference result prints under its own sample.
    if (str_contains($source, "['referenceResult'] as \$refRes") && !preg_match('/referenceResultsForSamples\(\$result\[\'correctCount\'\], \$resultArray\[\'shipment\'\]\[\'referenceResult\'\]\) as \$sampleReference\) \{\s*\$sampleCode \.= \'<td[^\']*\' \. ucfirst\(strtolower\(\$sampleReference\)\) \. \'<\/td>\';\s*\}/', $source)) {
        fail("$name prints the reference row in reference order instead of sample-column order");
    }
    if (str_contains($source, "ucfirst(strtolower(\$refRes['referenceResult']))")) {
        fail("$name still prints a reference cell per reference row, so the row has more cells than sample columns");
    }

    // A rate that already carries its '%' or '-' prints as it is, never with a second '%'.
    if (preg_match_all("/\\\$(\w+) = \(?\\\$\w+ > 0 \? round\([^;]*\* 100[^;]*\. '%' : '-'\)?;/", $source, $doneRates)) {
        foreach (array_unique($doneRates[1]) as $rate) {
            if (preg_match('/\$' . $rate . " \\. '%/", $source)) {
                fail("$name prints \$$rate, which already ends in '%' or '-', with another '%'");
            }
        }
    }

    // A layout runs in its own scope, so an HTML buffer must be set before it is
    // appended to, or PHP warns once per report.
    $code = (string) preg_replace('~//[^\n]*~', '', $source);
    foreach (['html', 'htmlBottom'] as $buffer) {
        $firstAppend = strpos($code, '$' . $buffer . ' .=');
        if ($firstAppend !== false && !preg_match('/\$' . $buffer . ' = /', substr($code, 0, $firstAppend))) {
            fail("$name appends to \$$buffer before setting it");
        }
    }

    // The COVID-19 and Recency summaries print the shared participation counts, so a
    // non-responder never counts as a response.
    if (preg_match('~/summary-layouts/[^/]+/(covid19|recency)\.phtml$~', $path)) {
        if (!str_contains($source, "' . \$participantPerformance['total_responses'] . '</td>';") || !str_contains($source, "\$participantPerformance['number_passed'] . ' ('") || !str_contains($source, "\$participantPerformance['number_failed'] . ' ('")) {
            fail("$name does not print the shared response, pass and fail counts");
        }
        $passedAt = strpos($source, "\$participantPerformance['number_passed'] . ' ('");
        $failedAt = strpos($source, "\$participantPerformance['number_failed'] . ' ('");
        if ($passedAt !== false && $failedAt !== false && $passedAt > $failedAt) {
            fail("$name prints the fail count under the passing column");
        }
        if (!str_contains($code, 'if ($totalScore >= 0 && $totalScore < 60) {')) {
            fail("$name leaves a lab scoring 0 out of the score chart");
        }
        if (!str_contains($code, "empty(\$result[\$i]['scored_response'])")) {
            fail("$name draws labs that did not respond or are not scored in the score chart");
        }
        if (preg_match('/\$overview \.= [^\n]*\$partCount \. \'<\/td>\'/', $code)) {
            fail("$name prints its own row count as the number of responses");
        }
        if (preg_match('/\$(maxScore|belowScore)\b/', $code)) {
            fail("$name still counts its own pass and fail from the score rows");
        }
    }

    if (preg_match("/\\\$participantPerformance\[['\"](valid_responses|total_shipped|total_responses)['\"]\]\s*=\s*\([^;]*\?[^;]*:\s*1;/", $source, $match)) {
        fail("$name replaces a zero {$match[1]} with 1");
    }
}

// Every rate found when this test was written. A rate that disappears, rather
// than one that gains a guard, fails here.
if ($checked < 85) {
    fail("found $checked rates, expected at least 85");
}
echo $failures === 0 ? "report-rate-guards: all checks passed ($checked rates)\n" : "report-rate-guards: $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
