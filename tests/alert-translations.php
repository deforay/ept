<?php

declare(strict_types=1);

// Checks the alerts shown after a save or a sign-in. The layouts print the
// session alert as it is, so the message must be translated where it is set.
// Each alert set from a literal goes through the translator, and every such
// literal has a French and a Vietnamese translation.
// Run: php tests/alert-translations.php

$root = dirname(__DIR__);
$failures = 0;

/** Read the msgid => msgstr pairs of a catalog, skipping fuzzy entries. */
function catalog(string $path): array
{
    $entries = [];
    $text = (string) file_get_contents($path);
    foreach (preg_split('/\n\s*\n/', $text) as $block) {
        if (str_contains($block, '#, fuzzy')) {
            continue;
        }
        // A long msgid or msgstr continues on the lines below it, one quoted part each.
        if (preg_match('/^msgid ((?:"(?:[^"\\\\]|\\\\.)*"\s*)+)msgstr ((?:"(?:[^"\\\\]|\\\\.)*"\s*)+)/m', $block, $m)) {
            $join = static fn (string $parts): string => stripcslashes(implode('', array_map(
                static fn (string $part): string => substr($part, 1, -1),
                preg_split('/\s*\n\s*/', trim($parts))
            )));
            $entries[$join($m[1])] = $join($m[2]);
        }
    }

    return $entries;
}

$catalogs = [
    'fr_FR' => catalog("$root/application/languages/fr_FR/fr_FR.po"),
    'vi_VN' => catalog("$root/application/languages/vi_VN/vi_VN.po"),
];

/**
 * Yields [line, tokens] for each statement that sets an alert message: from
 * `$alertMsg->message =` (or `.=`) to the semicolon that ends it.
 */
function alertStatements(string $source): Generator
{
    $tokens = array_values(array_filter(
        token_get_all($source),
        fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
    ));
    $count = count($tokens);
    for ($i = 0; $i + 3 < $count; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || $t[0] !== T_VARIABLE || !in_array($t[1], ['$alertMsg', '$alertMsgInit', '$sessionAlert', '$alert'], true)) {
            continue;
        }
        $arrow = $tokens[$i + 1];
        $name = $tokens[$i + 2];
        $op = $tokens[$i + 3];
        if (!is_array($arrow) || $arrow[0] !== T_OBJECT_OPERATOR || !is_array($name) || $name[1] !== 'message'
            || !($op === '=' || is_array($op) && $op[0] === T_CONCAT_EQUAL)) {
            continue;
        }
        $statement = [];
        for ($j = $i + 4; $j < $count && $tokens[$j] !== ';'; $j++) {
            $statement[] = $tokens[$j];
        }
        yield [$t[2], $statement];
    }
}

/**
 * Numbered placeholders (%1$s) may move in a translation, so they compare as a set.
 * Unnumbered ones (%s, %d) fill in order, so their order has to stay.
 */
function placeholderOrder(array $placeholders): array
{
    $numbered = array_filter($placeholders, fn($p) => str_contains($p, '$'));
    if (count($numbered) === count($placeholders)) {
        sort($placeholders);
    }
    return $placeholders;
}

/** True when the literal at $i is the argument of a translator call */
function isTranslatorArgument(array $tokens, int $i): bool
{
    $before = $tokens[$i - 1] ?? '';
    $call = $tokens[$i - 2] ?? '';
    return $before === '(' && is_array($call) && in_array($call[1], ['_', 'safeTranslate', 'htmlTranslate', 'jsTranslate'], true);
}

/** The literals of a statement passed to a translator, unquoted */
function translatedLiterals(array $tokens): array
{
    $found = [];
    foreach ($tokens as $i => $token) {
        if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && isTranslatorArgument($tokens, $i) && $token[1][0] === "'") {
            $found[] = str_replace(["\\'", '\\\\'], ["'", '\\'], substr($token[1], 1, -1));
        }
    }
    return $found;
}

/**
 * Returns the first string literal in an alert statement that is shown as English,
 * or null. A literal is not shown when it is the argument of a translator call or of
 * Zend_Registry::get(), an array key, a match or array arm key, or one side of a
 * comparison. A literal with no letters, such as '. ', carries no words.
 */
function untranslatedEnglish(array $tokens): ?string
{
    $text = fn($t) => is_array($t) ? $t[1] : $t;
    foreach ($tokens as $i => $token) {
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING && $token[0] !== T_ENCAPSED_AND_WHITESPACE) {
            continue;
        }
        if (!preg_match('/[A-Za-z]/', $token[1]) || isTranslatorArgument($tokens, $i)) {
            continue;
        }
        $before = $text($tokens[$i - 1] ?? '');
        $after = $text($tokens[$i + 1] ?? '');
        if ($before === '(' && $text($tokens[$i - 2] ?? '') === 'get') {
            continue;
        }
        if ($before === '[' || $after === '=>' || in_array($before, ['===', '!==', '==', '!='], true) || in_array($after, ['===', '!==', '==', '!='], true)) {
            continue;
        }
        return $token[1];
    }
    return null;
}

$literals = 0;
foreach (['application', 'library/Pt'] as $dir) {
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = $file->getPathname();
    if (!str_ends_with($path, '.php') || str_contains($path, '/cache/')) {
        continue;
    }
    $source = (string) file_get_contents($path);
    $short = substr($path, strlen($root) + 1);
    foreach (alertStatements($source) as [$line, $tokens]) {
        // An alert is shown as it is set. Any English text in the assignment, a
        // ternary or match arm included, must go through the translator.
        $english = untranslatedEnglish($tokens);
        if ($english !== null) {
            $failures++;
            echo "FAIL: $short:$line sets an alert with untranslated text $english\n";
        }
        // Every translated literal has a translation in each catalog, with the
        // same placeholders.
        foreach (translatedLiterals($tokens) as $msgid) {
            $literals++;
            preg_match_all('/%(?:\d+\$)?[sd]/', $msgid, $want);
            $want[0] = placeholderOrder($want[0]);
            foreach ($catalogs as $locale => $entries) {
                $msgstr = $entries[$msgid] ?? '';
                if ($msgstr === '') {
                    $failures++;
                    echo "FAIL: $short:$line has no $locale translation for \"$msgid\"\n";
                    continue;
                }
                preg_match_all('/%(?:\d+\$)?[sd]/', $msgstr, $got);
                $got[0] = placeholderOrder($got[0]);
                if ($got[0] !== $want[0]) {
                    $failures++;
                    echo "FAIL: $short:$line $locale translation of \"$msgid\" has other placeholders\n";
                }
            }
        }
    }
}
}

if ($literals < 80) {
    $failures++;
    echo "FAIL: found only $literals translated alert literals, expected at least 80\n";
}

if ($failures > 0) {
    echo "$failures check(s) failed\n";
    exit(1);
}
echo "alert-translations: all checks passed ($literals alert literals)\n";
