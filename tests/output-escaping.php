<?php

/**
 * Values go into page HTML escaped. A lab name such as
 * `<img src=x onerror=...>` must show as text, not run as a script.
 *
 * The test reads the source, with no browser and no database. It finds two
 * kinds of unescaped output:
 *
 * - PHP output in .phtml views (`<?= ... ?>`, `echo`, `print`) that does not
 *   go through an escape helper ($this->escape(), htmlspecialchars(), the
 *   translate helpers, json_encode(), a number cast).
 * - HTML sinks in page scripts (.phtml and first-party public/js):
 *   jQuery .html(...), innerHTML, outerHTML, insertAdjacentHTML and
 *   document.write with anything other than fixed text.
 *
 * The decade-old views hold many such outputs. They are frozen in
 * tests/baselines/output-escaping.json, counted per file and expression.
 * A new one fails the test: escape it, or check that it is safe and run
 *   php tests/output-escaping.php --update
 * to list it. An escaped or removed one also fails until the baseline is
 * updated, so the list only shrinks.
 */

declare(strict_types=1);

final class OutputEscapingScan
{
    /** PHP output that is escaped, or cannot hold markup. */
    private const SAFE_PHP = '/^(?:'
        . '\$this->(?:escape|htmlTranslate|jsTranslate|safeTranslate|translate->_|translate->translate|url|baseUrl|assetUrl|partial|partialLoop|render|headTitle|headMeta|headLink|headScript|headStyle|inlineScript|doctype|placeholder|formatDate|dateFormat|humanDate|layout\(\)->content)\b'
        . '|(?:htmlspecialchars|htmlentities|json_encode|base64_encode|intval|floatval|count|number_format|round|floor|ceil|abs|max|min|urlencode|rawurlencode|http_build_query|date|strlen|mb_strlen|array_sum|sizeof)\s*\('
        . '|\\\\?Pt_Commons_(?:MiscUtility::escapeHtml|TranslateUtility::(?:htmlTranslate|jsTranslate|safeTranslate))\s*\('
        . '|\((?:int|float|bool)\)'
        . '|[0-9]'
        . '|[A-Z][A-Z0-9_]*$'
        . '|(?:true|false|null)$'
        . ')/i';

    /** Page-script sink arguments that are escaped or hold no data. */
    private const SAFE_JS = '/^(?:this\.)?(?:escapeHtml|escapeText|esc|escapeReportText|vsaEscape|vadEscape|tkEscape|tbcEscape|prrEscape|caEscape|encodeURIComponent|DOMPurify\.sanitize)\s*\(/';

    /** Third-party files in public/js: not page code. */
    private const THIRD_PARTY_JS = [
        'DT_bootstrap.js', 'Myriad_Pro_400.font.js', 'Myriad_Pro_600.font.js', 'Myriad_Pro_700.font.js',
        'additional-methods.js', 'bootstrap-fileupload.js', 'bootstrap-modal.js', 'bootstrap-modalmanager.js',
        'bootstrap-multiselect.js', 'bootstrap-typeahead.js', 'bootstrap-v3.js', 'bootswatch.js', 'cookie.js',
        'cufon-replace.js', 'cufon-yui.js', 'data.js', 'daterangepicker.js', 'export-data.js', 'exporting.js',
        'highchart-3d.js', 'highchart.js', 'highcharts-more.js', 'highstock.js', 'hoverIntent.js', 'html5.js',
        'html5shiv.js', 'ie10-viewport-bug-workaround.js', 'imagepreloader.js', 'jasny-bootstrap.js',
        'jquery-1.4.2.js', 'jquery-1.6.4.js', 'jquery.blockUI.js', 'jquery.multi-select.js', 'jquery.quicksearch.js',
        'jquery.validate.js', 'jquery_10.2.js', 'jquery_10.3.js', 'loopedcarousel.js', 'loopedslider.js',
        'morris_0.4.3.js', 'respond_1.3.js', 'superfish.js', 'supersubs.js', 'toastify-js.js',
    ];

    public function __construct(private string $root)
    {
    }

    /**
     * @return array{php: array<string, array<string, int>>, js: array<string, array<string, int>>}
     */
    public function scan(): array
    {
        $found = ['php' => [], 'js' => []];
        foreach ($this->files() as $rel => $source) {
            if (str_ends_with($rel, '.phtml')) {
                foreach (self::phpOutputs($source) as $expr) {
                    $found['php'][$rel][$expr] = ($found['php'][$rel][$expr] ?? 0) + 1;
                }
            }
            foreach (self::jsSinks($source) as $expr) {
                $found['js'][$rel][$expr] = ($found['js'][$rel][$expr] ?? 0) + 1;
            }
        }
        foreach ($found as &$kind) {
            ksort($kind);
            foreach ($kind as &$exprs) {
                ksort($exprs);
            }
            unset($exprs);
        }
        unset($kind);
        return $found;
    }

    /** @return iterable<string, string> repo-relative path => source */
    private function files(): iterable
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/application', FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.phtml')) {
                $paths[] = $file->getPathname();
            }
        }
        foreach (new DirectoryIterator($this->root . '/public/js') as $file) {
            $name = $file->getFilename();
            if (!$file->isFile() || in_array($name, self::THIRD_PARTY_JS, true) || str_contains($name, '.min.')) {
                continue;
            }
            if (str_ends_with($name, '.js') || str_ends_with($name, '.js.php')) {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths);
        foreach ($paths as $path) {
            yield substr($path, strlen($this->root) + 1) => (string) file_get_contents($path);
        }
    }

    /**
     * The parts of each PHP output that are not escaped. `echo '<td>' . $x`
     * gives `$x`: each operand of a top-level `.` or `,` is checked alone.
     *
     * @return list<string>
     */
    public static function phpOutputs(string $source): array
    {
        $tokens = token_get_all($source);
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || !in_array($t[0], [T_OPEN_TAG_WITH_ECHO, T_ECHO, T_PRINT], true)) {
                continue;
            }
            $depth = 0;
            $parts = [];
            $part = '';
            $ternary = false;
            for ($i++; $i < $n; $i++) {
                $tok = $tokens[$i];
                $text = is_array($tok) ? $tok[1] : $tok;
                if (is_array($tok) && $tok[0] === T_CLOSE_TAG) {
                    break;
                }
                if ($depth === 0 && $text === ';') {
                    break;
                }
                if (in_array($text, ['(', '[', '{'], true) || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif (in_array($text, [')', ']', '}'], true)) {
                    $depth--;
                } elseif ($depth === 0 && $text === '?') {
                    $ternary = true;
                } elseif ($depth === 0 && !$ternary && ($text === '.' || $text === ',')) {
                    $parts[] = $part;
                    $part = '';
                    continue;
                }
                if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $part .= $text;
            }
            $parts[] = $part;
            foreach ($parts as $p) {
                $p = trim((string) preg_replace('/\s+/', ' ', $p));
                if ($p !== '' && !self::isSafePhp($p)) {
                    $out[] = $p;
                }
            }
        }
        return $out;
    }

    private static function isSafePhp(string $expr): bool
    {
        // Strip wrapping parentheses that hold the whole expression.
        while (str_starts_with($expr, '(') && str_ends_with($expr, ')') && self::closesAtEnd($expr)) {
            $expr = trim(substr($expr, 1, -1));
        }
        if (preg_match(self::SAFE_PHP, $expr)) {
            return true;
        }
        // A join is safe when every part is.
        $joined = self::splitTopLevel('<?php ' . $expr . ';', ['.']);
        if (count($joined) > 1) {
            foreach ($joined as $part) {
                if (!self::isSafePhp($part)) {
                    return false;
                }
            }
            return true;
        }
        // Fixed text: a single-quoted string, or a double-quoted one with no $.
        if (preg_match("/^'(?:[^'\\\\]|\\\\.)*'$/s", $expr) || preg_match('/^"[^"$\\\\]*"$/', $expr)) {
            return true;
        }
        // A ternary or ?? whose results are all safe.
        $branches = self::ternaryBranches($expr);
        if ($branches !== null) {
            foreach ($branches as $b) {
                if (!self::isSafePhp($b)) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Split PHP source on top-level operator tokens (outside brackets and any ternary).
     *
     * @param list<string> $ops
     * @return list<string>
     */
    private static function splitTopLevel(string $php, array $ops): array
    {
        $tokens = token_get_all($php);
        array_shift($tokens);
        array_pop($tokens);
        $depth = 0;
        $parts = [''];
        foreach ($tokens as $tok) {
            $text = is_array($tok) ? $tok[1] : $tok;
            if (in_array($text, ['(', '[', '{'], true) || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && ($text === '?' || (is_array($tok) && $tok[0] === T_COALESCE))) {
                return [trim(substr($php, 6, -1))];
            } elseif ($depth === 0 && in_array($text, $ops, true)) {
                $parts[] = '';
                continue;
            }
            $parts[count($parts) - 1] .= $text;
        }
        return array_map('trim', $parts);
    }

    private static function closesAtEnd(string $expr): bool
    {
        $depth = 0;
        $len = strlen($expr);
        for ($k = 0; $k < $len; $k++) {
            if ($expr[$k] === '(') {
                $depth++;
            } elseif ($expr[$k] === ')') {
                $depth--;
                if ($depth === 0 && $k < $len - 1) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * The result branches of a top-level `a ? b : c`, `a ?: c` or `a ?? c`.
     * For `??` and `?:` the left side is a result too.
     *
     * @return list<string>|null
     */
    private static function ternaryBranches(string $expr): ?array
    {
        $tokens = token_get_all('<?php ' . $expr . ';');
        array_shift($tokens);
        array_pop($tokens);
        $depth = 0;
        $seg = [''];
        $kind = null;
        foreach ($tokens as $tok) {
            $text = is_array($tok) ? $tok[1] : $tok;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && $kind === null && (is_array($tok) && $tok[0] === T_COALESCE)) {
                $kind = '??';
                $seg[] = '';
                continue;
            } elseif ($depth === 0 && $kind === null && $text === '?') {
                $kind = '?';
                $seg[] = '';
                continue;
            } elseif ($depth === 0 && $kind === '?' && $text === ':') {
                $seg[] = '';
                continue;
            }
            $seg[count($seg) - 1] .= $text;
        }
        if ($kind === null) {
            return null;
        }
        $seg = array_map('trim', $seg);
        if ($kind === '??') {
            return [$seg[0], $seg[1]];
        }
        // a ?: c has an empty middle: a itself is the result.
        if (count($seg) === 3) {
            return $seg[1] === '' ? [$seg[0], $seg[2]] : [$seg[1], $seg[2]];
        }
        return null;
    }

    /**
     * HTML sinks in page scripts whose argument is not fixed text or escaped.
     *
     * @return list<string>
     */
    public static function jsSinks(string $source): array
    {
        $out = [];
        $re = '/\.(?:html|insertAdjacentHTML)\s*\(|\.(?:innerHTML|outerHTML)\s*\+?=(?!=)|\bdocument\.write(?:ln)?\s*\(/';
        if (!preg_match_all($re, $source, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        foreach ($m[0] as [$hit, $offset]) {
            $start = $offset + strlen($hit);
            $isCall = str_ends_with($hit, '(');
            $arg = $isCall ? self::callArgument($source, $start) : self::assignedValue($source, $start);
            if (str_contains($hit, 'insertAdjacentHTML')) {
                // Skip the position argument.
                $arg = trim((string) preg_replace('/^\s*([\'"])[a-z]+\1\s*,/i', '', $arg));
            }
            $arg = trim((string) preg_replace('/\s+/', ' ', $arg));
            if ($arg === '' || self::isSafeJs($arg)) {
                continue;
            }
            $label = trim((string) preg_replace('/\s+/', '', $hit), '(=+');
            $out[] = $label . ' ' . (strlen($arg) > 160 ? substr($arg, 0, 160) . '…' : $arg);
        }
        return $out;
    }

    private static function isSafeJs(string $arg): bool
    {
        // `cond ? a : b`: only the results are written.
        $parts = self::splitJs($arg);
        if ($parts === null) {
            return false;
        }
        foreach ($parts as $part) {
            if (preg_match(self::SAFE_JS, $part)) {
                continue;
            }
            // Fixed text: a quoted string with no ${...}. PHP inside it must be safe output.
            if (!preg_match('/^(?:\'[^\'\\\\]*\'|"[^"\\\\]*"|`[^`$\\\\]*`)$/s', $part)) {
                return false;
            }
            if (str_contains($part, '<?') && self::phpOutputs(substr($part, 1, -1)) !== []) {
                return false;
            }
        }
        return true;
    }

    /**
     * The written parts of a JS expression: top-level `+` operands, and the
     * results of a top-level ternary. Null when the text cannot be split.
     *
     * @return list<string>|null
     */
    private static function splitJs(string $expr): ?array
    {
        $parts = [''];
        $depth = 0;
        $len = strlen($expr);
        $sawTernary = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $expr[$i];
            if ($c === '<' && substr($expr, $i, 2) === '<?') {
                $end = strpos($expr, '?>', $i);
                if ($end === false) {
                    return null;
                }
                $parts[count($parts) - 1] .= substr($expr, $i, $end + 2 - $i);
                $i = $end + 1;
                continue;
            }
            if ($c === '"' || $c === "'" || $c === '`') {
                $j = self::skipString($expr, $i, $len);
                $parts[count($parts) - 1] .= substr($expr, $i, $j - $i + 1);
                $i = $j;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($depth === 0 && $c === '+') {
                $parts[] = '';
                continue;
            } elseif ($depth === 0 && $c === '?' && !$sawTernary) {
                // Drop the condition: it is not written.
                $sawTernary = true;
                $parts = [''];
                continue;
            } elseif ($depth === 0 && $c === ':' && $sawTernary) {
                $parts[] = '';
                continue;
            }
            $parts[count($parts) - 1] .= $c;
        }
        $parts = array_map('trim', $parts);
        return in_array('', $parts, true) ? null : $parts;
    }

    /** Text up to the parenthesis that closes the call, skipping quoted text. */
    private static function callArgument(string $s, int $i): string
    {
        $depth = 1;
        $len = strlen($s);
        $start = $i;
        $limit = min($len, $i + 4000);
        for (; $i < $limit; $i++) {
            $c = $s[$i];
            if ($c === '"' || $c === "'" || $c === '`') {
                $i = self::skipString($s, $i, $limit);
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($s, $start, $i - $start);
                }
            }
        }
        return substr($s, $start, $limit - $start);
    }

    /** Text up to the semicolon or line end that ends an assignment. */
    private static function assignedValue(string $s, int $i): string
    {
        $len = strlen($s);
        $start = $i;
        $depth = 0;
        $limit = min($len, $i + 4000);
        for (; $i < $limit; $i++) {
            $c = $s[$i];
            if ($c === '"' || $c === "'" || $c === '`') {
                $i = self::skipString($s, $i, $limit);
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && ($c === ';' || $c === "\n")) {
                break;
            }
        }
        return substr($s, $start, $i - $start);
    }

    private static function skipString(string $s, int $i, int $limit): int
    {
        $q = $s[$i];
        for ($i++; $i < $limit; $i++) {
            if ($s[$i] === '\\') {
                $i++;
                continue;
            }
            if ($s[$i] === $q || ($q !== '`' && $s[$i] === "\n")) {
                return $i;
            }
        }
        return $limit;
    }
}

$root = dirname(__DIR__);
$baselineFile = __DIR__ . '/baselines/output-escaping.json';
$failures = 0;
$check = function (string $name, $got, $want) use (&$failures): void {
    if ($got !== $want) {
        $failures++;
        fwrite(STDERR, "FAIL: $name\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n");
    }
};

// The scanner itself.
$check('raw echo found', OutputEscapingScan::phpOutputs('<td><?= $row["name"] ?></td>'), ['$row["name"]']);
$check('escaped echo passes', OutputEscapingScan::phpOutputs('<td><?= $this->escape($row["name"]) ?></td>'), []);
$check('joined echo splits', OutputEscapingScan::phpOutputs('<?php echo "<td>" . $name . "</td>"; ?>'), ['$name']);
$check('interpolated string flagged', OutputEscapingScan::phpOutputs('<?php echo "<td>$name</td>"; ?>'), ['"<td>$name</td>"']);
$check('fixed ternary passes', OutputEscapingScan::phpOutputs("<?= \$on ? 'checked' : '' ?>"), []);
$check('data ternary flagged', OutputEscapingScan::phpOutputs("<?= \$on ? \$label : '' ?>"), ["\$on ? \$label : ''"]);
$check('escaped coalesce passes', OutputEscapingScan::phpOutputs('<?= $this->escape($a ?? "") ?>'), []);
$check('int cast passes', OutputEscapingScan::phpOutputs('<?= (int) $id ?>'), []);
$check('translation passes', OutputEscapingScan::phpOutputs('<?= $this->translate->_("Save") ?>'), []);
$check('sprintf with data flagged', OutputEscapingScan::phpOutputs('<?= sprintf($this->translate->_("Hi %s"), $name) ?>'), ['sprintf($this->translate->_("Hi %s"), $name)']);
$check('jquery html found', OutputEscapingScan::jsSinks('$("#x").html(row.name);'), ['.html row.name']);
$check('jquery html joined found', OutputEscapingScan::jsSinks("\$('#x').html('<b>' + row.name + '</b>');"), [".html '<b>' + row.name + '</b>'"]);
$check('jquery getter passes', OutputEscapingScan::jsSinks('var h = $("#x").html();'), []);
$check('fixed html passes', OutputEscapingScan::jsSinks("\$('#x').html('<i>loading</i>');"), []);
$check('innerHTML found', OutputEscapingScan::jsSinks('el.innerHTML = msg;'), ['.innerHTML msg']);
$check('innerHTML compare passes', OutputEscapingScan::jsSinks('if (el.innerHTML == "") {}'), []);
$check('escaped html passes', OutputEscapingScan::jsSinks('$("#x").html(escapeHtml(row.name));'), []);
$check('escaped join passes', OutputEscapingScan::jsSinks("\$('#x').html('<b>' + escapeHtml(n) + '</b>');"), []);
$check('translated text passes', OutputEscapingScan::jsSinks("\$('#x').html('<i></i> <?= \$this->jsTranslate(\"Wait\") ?>');"), []);
$check('fixed ternary html passes', OutputEscapingScan::jsSinks("\$('#x').html(on ? '<b>a</b>' : '<i>b</i>');"), []);
$check('data ternary html flagged', OutputEscapingScan::jsSinks("\$('#x').html(on ? row.name : '');"), [".html on ? row.name : ''"]);
$check('safe php join passes', OutputEscapingScan::phpOutputs("<?= \$x ? '<b>' . \$this->escape(\$y) . '</b>' : '' ?>"), []);
$check('php inside html flagged', OutputEscapingScan::jsSinks("\$('#x').html('<?= \$msg ?>');"), [".html '<?= \$msg ?>'"]);

$found = (new OutputEscapingScan($root))->scan();

if (in_array('--update', $argv ?? [], true)) {
    if (!is_dir(dirname($baselineFile))) {
        mkdir(dirname($baselineFile), 0775, true);
    }
    file_put_contents($baselineFile, json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    $total = 0;
    foreach ($found as $kind) {
        foreach ($kind as $exprs) {
            $total += array_sum($exprs);
        }
    }
    echo "output-escaping: baseline written ($total entries)\n";
    exit($failures === 0 ? 0 : 1);
}

$baseline = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true) : null;
if (!is_array($baseline)) {
    fwrite(STDERR, "FAIL: baseline missing. Run: php tests/output-escaping.php --update\n");
    exit(1);
}

$new = [];
$gone = [];
foreach (['php', 'js'] as $kind) {
    foreach ($found[$kind] as $file => $exprs) {
        foreach ($exprs as $expr => $count) {
            $was = $baseline[$kind][$file][$expr] ?? 0;
            if ($count > $was) {
                $new[] = "$file: $expr" . ($count - $was > 1 ? ' (x' . ($count - $was) . ')' : '');
            }
        }
    }
    foreach ($baseline[$kind] ?? [] as $file => $exprs) {
        foreach ($exprs as $expr => $count) {
            if (($found[$kind][$file][$expr] ?? 0) < $count) {
                $gone[] = "$file: $expr";
            }
        }
    }
}

if ($new !== []) {
    $failures++;
    fwrite(STDERR, "FAIL: unescaped output not in the baseline. Escape it (\$this->escape(), htmlspecialchars(), escapeHtml() in JS),\n"
        . "or check it is safe and run: php tests/output-escaping.php --update\n  " . implode("\n  ", array_slice($new, 0, 50)) . "\n");
}
if ($gone !== []) {
    $failures++;
    fwrite(STDERR, "FAIL: baseline entries no longer found (escaped or removed). Run: php tests/output-escaping.php --update\n  "
        . implode("\n  ", array_slice($gone, 0, 50)) . "\n");
}

if ($failures > 0) {
    exit(1);
}
echo "output-escaping: all checks passed\n";
