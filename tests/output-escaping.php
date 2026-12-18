<?php

/**
 * Values go into page HTML escaped. A lab name such as
 * `<img src=x onerror=...>` must show as text, not run as a script.
 *
 * The test reads the source, with no browser and no database. It finds two
 * kinds of unescaped output:
 *
 * - PHP output in .phtml views and .js.php scripts (`<?= ... ?>`, `echo`,
 *   `print`) that does not go through an escape helper.
 * - HTML sinks in page scripts (.phtml, .js.php and first-party public/js):
 *   jQuery .html(...), innerHTML, outerHTML, insertAdjacentHTML and
 *   document.write with anything other than fixed text or an escaped value.
 *
 * A value counts as escaped only when a helper call covers the whole value:
 * - PHP: $this->escape(), htmlspecialchars(), htmlentities(),
 *   $this->htmlTranslate(), Pt_Commons_MiscUtility::escapeHtml(), a number
 *   function or cast, json_encode() with JSON_HEX_TAG, JSON_HEX_AMP,
 *   JSON_HEX_APOS and JSON_HEX_QUOT, or a translate helper given a fixed key.
 * - JS: a helper that the same file defines and that escapes & < > " and '.
 *
 * Inside a single-quoted attribute and inside a JS string that a sink parses,
 * ' must be escaped too, so $this->escape() (ENT_COMPAT) and json_encode()
 * do not count there.
 *
 * Limits: it reads source, not a parse of the page. The PDF report templates
 * in scheduled-jobs/report-layouts are not scanned (they feed TCPDF, not a
 * browser). jQuery .append() and similar are not checked. A sink named in a
 * comment counts as a sink. The baseline counts each expression per file,
 * so removing one and adding the same expression elsewhere in that file
 * goes unnoticed. Markup inside an earlier attribute value
 * (title="<b>x</b>") and a template literal longer than 2,000 characters
 * can hide the context of a later value. A tag picked by a ternary with
 * different markup in each branch is read as the first branch. An escape
 * helper is judged by its returned replacement chain, not every return path.
 * Markup that builds a <script> element inside a sink string is read as HTML.
 *
 * The decade-old views hold many unescaped outputs. They are listed in
 * tests/baselines/output-escaping.json, counted per file and expression.
 * A new one fails the test: escape it, or check that it is safe and run
 *   php tests/output-escaping.php --update
 * An escaped or removed one also fails until the baseline is updated, so
 * a fix cannot leave a stale entry for a later regression to hide behind.
 */

declare(strict_types=1);

final class OutputEscapingScan
{
    /** Calls that are safe only when every argument is fixed text. */
    private const FIXED_ARG_CALLS = [
        '$this->translate->_', '$this->translate->translate', '$this->jsTranslate', '$this->safeTranslate',
        'Pt_Commons_TranslateUtility::jsTranslate', '\Pt_Commons_TranslateUtility::jsTranslate',
        '$this->baseUrl', '$this->assetUrl', 'date',
        // With arguments these write the given content into the page.
        '$this->headTitle', '$this->headMeta', '$this->headLink', '$this->headScript', '$this->headStyle',
        '$this->inlineScript', '$this->doctype',
    ];

    /** View helpers that render a template or a page part, not a value. */
    private const RENDER_CALLS = ['$this->partial', '$this->partialLoop', '$this->render'];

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
        'bootstrap-wysihtml5/bootstrap3-wysihtml5.js',
    ];

    /** Longest sink argument read. A longer one is reported whole as unsafe. */
    private const MAX_ARG = 20000;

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
            if (str_ends_with($rel, '.phtml') || str_ends_with($rel, '.php')) {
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
        $paths = [];
        foreach (['application' => ['.phtml'], 'public/js' => ['.js', '.mjs', '.js.php']] as $dir => $suffixes) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $path = $file->getPathname();
                $rel = substr($path, strlen($this->root) + 1);
                $inJs = substr($rel, strlen('public/js/'));
                if (!$file->isFile()) {
                    continue;
                }
                if ($dir === 'public/js' && (in_array($inJs, self::THIRD_PARTY_JS, true) || str_contains($file->getFilename(), '.min.'))) {
                    continue;
                }
                foreach ($suffixes as $suffix) {
                    if (str_ends_with($rel, $suffix)) {
                        $paths[] = $path;
                        break;
                    }
                }
            }
        }
        sort($paths);
        foreach ($paths as $path) {
            yield substr($path, strlen($this->root) + 1) => (string) file_get_contents($path);
        }
    }

    // ---------------------------------------------------------------- PHP

    /**
     * The unescaped parts of each PHP output. Each value is checked against
     * where it lands (see contextOf()): each echo argument, each operand of
     * a `.` join (a fixed operand moves the context, as `"<a title='" . $x`
     * does), and each result of a ternary.
     *
     * @return list<string>
     */
    public static function phpOutputs(string $source, ?string $forced = null): array
    {
        $tokens = token_get_all($source);
        $out = [];
        $n = count($tokens);
        // The HTML written so far, each PHP block as ' X '.
        $tail = '';
        $inScript = false;
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t)) {
                continue;
            }
            if ($t[0] === T_INLINE_HTML) {
                $inScript = self::scriptState($t[1], $inScript);
                $tail = substr($tail . $t[1], -2000);
                continue;
            }
            if ($t[0] === T_CLOSE_TAG) {
                $tail .= ' X ';
                continue;
            }
            if (!in_array($t[0], [T_OPEN_TAG_WITH_ECHO, T_ECHO, T_PRINT], true)) {
                continue;
            }
            $depth = 0;
            $args = [''];
            $closed = false;
            for ($i++; $i < $n; $i++) {
                $tok = $tokens[$i];
                if (is_array($tok)) {
                    if ($tok[0] === T_CLOSE_TAG || in_array($tok[0], [T_ECHO, T_PRINT, T_OPEN_TAG_WITH_ECHO], true)) {
                        // A nested output starts its own scan.
                        if ($tok[0] !== T_CLOSE_TAG) {
                            $i--;
                        } else {
                            $closed = true;
                        }
                        break;
                    }
                    if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    if ($depth === 0 && in_array($tok[0], [T_LOGICAL_OR, T_LOGICAL_AND, T_LOGICAL_XOR], true)) {
                        // `print $x or ...`: the output ends before a low-precedence operator.
                        break;
                    }
                    if (in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                        $depth++;
                    }
                    $args[count($args) - 1] .= $tok[1];
                    continue;
                }
                if ($tok === '(' || $tok === '[' || $tok === '{') {
                    $depth++;
                } elseif ($tok === ')' || $tok === ']' || $tok === '}') {
                    $depth--;
                    if ($depth < 0) {
                        // `if (print $x)`: the output ended inside an expression.
                        break;
                    }
                } elseif ($depth === 0 && $tok === ';') {
                    break;
                } elseif ($depth === 0 && $tok === ',') {
                    $args[] = '';
                    continue;
                }
                $args[count($args) - 1] .= $tok;
            }
            foreach ($args as $arg) {
                foreach (self::unsafePhpParts(trim($arg), $tail, $inScript, $forced) as $p) {
                    $out[] = self::norm($p);
                }
            }
            if ($closed) {
                $tail .= ' X ';
            }
        }
        return $out;
    }

    /** Whether the page is inside a script block after this HTML. */
    private static function scriptState(string $html, bool $inScript): bool
    {
        $open = -1;
        $isCode = false;
        if (preg_match_all('/<script\b[^>]*>?/i', $html, $o, PREG_OFFSET_CAPTURE)) {
            [$tag, $open] = end($o[0]);
            // <script type="text/template"> holds HTML, not code.
            $isCode = !preg_match('/\btype\s*=\s*["\']?(?!text\/javascript|application\/javascript|module)[a-z]/i', $tag);
        }
        $close = preg_match_all('/<\/script\b/i', $html, $c, PREG_OFFSET_CAPTURE) ? end($c[0])[1] : -1;
        if ($open < 0 && $close < 0) {
            return $inScript;
        }
        return $open > $close && $isCode;
    }

    /**
     * Where an output lands, from the text written before it:
     * html (text), dq / sq / uq (a double-quoted, single-quoted or unquoted
     * attribute), ondq / onsq / onuq (an event-handler attribute), script
     * (script code) or js (a string inside script code).
     */
    private static function contextOf(string $before, bool $inScript): string
    {
        if ($inScript) {
            // Quotes on the current line, backticks since the script began
            // (a template literal can span lines).
            $nl = strrpos($before, "\n");
            $line = (string) preg_replace('/\\\\./', '', $nl === false ? $before : substr($before, $nl + 1));
            $open = strripos($before, '<script');
            $block = (string) preg_replace('/\\\\./', '', $open === false ? $before : substr($before, $open));
            if (substr_count($line, "'") % 2 === 1 || substr_count($line, '"') % 2 === 1 || substr_count($block, '`') % 2 === 1) {
                return 'js';
            }
            return 'script';
        }
        // The open tag: the last `<name` whose attributes parse up to here.
        if (!preg_match_all('/<[a-zA-Z]/', $before, $starts, PREG_OFFSET_CAPTURE)) {
            return 'html';
        }
        // Browsers accept an attribute right after a closing quote (name="a"id="b").
        $gap = '(?:\s+|(?<=["\']))';
        $attr = '(?:' . $gap . '[^\s"\'=<>\/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)';
        $m = null;
        foreach (array_slice(array_reverse($starts[0]), 0, 5) as [, $lt]) {
            $tag = substr($before, $lt);
            if (preg_match('/^<[a-zA-Z][^\s>\/]*' . $attr . '*' . $gap . '([^\s"\'=<>\/]+)\s*=\s*(?:"([^"]*)|\'([^\']*)|([^\s"\'=<>`]*))$/s', $tag, $m, PREG_UNMATCHED_AS_NULL)) {
                break;
            }
            $m = null;
            if (preg_match('/^<[a-zA-Z][^\s>\/]*' . $attr . '*\s*$/s', $tag)) {
                // Between attributes (or right after one): a value here can add its own attributes.
                return 'tag';
            }
            if (preg_match('/^<[a-zA-Z][^\s>\/]*' . $attr . '*\s*\/?>/s', $tag)) {
                // That tag is closed: the output is in text.
                return 'html';
            }
        }
        if ($m === null) {
            return 'html';
        }
        $quote = $m[2] !== null ? 'dq' : ($m[3] !== null ? 'sq' : 'uq');
        $value = (string) ($m[2] ?? $m[3] ?? $m[4]);
        $isHandler = str_starts_with(strtolower((string) $m[1]), 'on');
        $isJsUrl = !$isHandler && preg_match('/^\s*javascript:/i', html_entity_decode($value));
        if (!$isHandler && !$isJsUrl) {
            return $quote;
        }
        // Inside a JS string in the handler, even JSON is not enough.
        $code = (string) preg_replace('/\\\\./', '', html_entity_decode($value, ENT_QUOTES));
        if (substr_count($code, "'") % 2 === 1 || substr_count($code, '"') % 2 === 1 || substr_count($code, '`') % 2 === 1) {
            return $isJsUrl ? 'jsurl' : 'js';
        }
        // A javascript: URL is percent-decoded before it runs, so URL encoding does not count there.
        return ($isJsUrl ? 'url' : 'on') . $quote;
    }

    /** @return list<string> */
    /**
     * Checks one written value. $before and $inScript move on past it, so
     * the next argument or statement sees what this one wrote.
     *
     * @return list<string>
     */
    private static function unsafePhpParts(string $expr, string &$before, bool &$inScript, ?string $forced): array
    {
        if ($expr === '') {
            return [];
        }
        $expr = self::stripParens($expr);
        $split = self::splitPhp($expr);
        if ($split['kind'] === 'join') {
            $unsafe = [];
            foreach ($split['parts'] as $part) {
                foreach (self::unsafePhpParts($part, $before, $inScript, $forced) as $p) {
                    $unsafe[] = $p;
                }
            }
            return $unsafe;
        }
        $unsafe = [];
        if ($split['kind'] === 'ternary') {
            // The condition is not written. Each result is checked.
            foreach ($split['parts'] as $branch) {
                $b = $before;
                $s = $inScript;
                if (self::unsafePhpParts($branch, $b, $s, $forced) !== []) {
                    $unsafe = [$expr];
                    break;
                }
            }
        } else {
            $ctx = $forced ?? self::contextOf($before, $inScript);
            $unsafe = self::isSafePhpAtom($expr, $ctx) ? [] : [$expr];
        }
        $literal = self::phpLiteral($expr);
        if ($literal === null && $split['kind'] === 'ternary') {
            // A choice between fixed fragments: carry the first one's markup on.
            $literal = self::phpLiteral($split['parts'][0]) !== null && self::phpLiteral($split['parts'][1]) !== null
                ? self::phpLiteral($split['parts'][0]) : null;
        }
        $before = substr($before . ($literal ?? ' X '), -2000);
        if ($literal !== null) {
            $inScript = self::scriptState($literal, $inScript);
        }
        return $unsafe;
    }

    /** The text of a fixed PHP string, or null when the part is not one. */
    private static function phpLiteral(string $part): ?string
    {
        $tokens = self::phpTokens($part);
        if (count($tokens) !== 1 || !is_array($tokens[0]) || $tokens[0][0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        return stripslashes(substr($tokens[0][1], 1, -1));
    }

    private const NUMBER_CALLS = ['intval', 'floatval', 'count', 'sizeof', 'round', 'floor', 'ceil', 'abs', 'strlen', 'mb_strlen', 'array_sum'];

    /** Encodings whose alphabet holds no markup or quote character. */
    private const ENCODING_CALLS = ['base64_encode', 'md5', 'sha1', 'crc32', 'urlencode', 'rawurlencode'];

    private const HTML_ESCAPE_CALLS = [
        '$this->htmlTranslate', 'htmlspecialchars', 'htmlentities',
        'Pt_Commons_MiscUtility::escapeHtml', '\Pt_Commons_MiscUtility::escapeHtml',
        'Pt_Commons_TranslateUtility::htmlTranslate', '\Pt_Commons_TranslateUtility::htmlTranslate',
    ];

    private static function isSafePhpAtom(string $expr, string $ctx): bool
    {
        if ($expr === '$this->layout()->content') {
            return $ctx === 'html';
        }
        $tokens = self::phpTokens($expr);
        if ($tokens === []) {
            return true;
        }
        // One token: fixed text, a number, a constant or true/false/null.
        if (count($tokens) === 1) {
            $tok = $tokens[0];
            if (!is_array($tok)) {
                return false;
            }
            if (in_array($tok[0], [T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING], true)) {
                return true;
            }
            return $tok[0] === T_STRING && (preg_match('/^[A-Z][A-Z0-9_]*$/', $tok[1]) || in_array(strtolower($tok[1]), ['true', 'false', 'null'], true));
        }
        // A fixed heredoc or nowdoc.
        if (is_array($tokens[0]) && $tokens[0][0] === T_START_HEREDOC) {
            foreach ($tokens as $tok) {
                if (is_array($tok) && in_array($tok[0], [T_VARIABLE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    return false;
                }
            }
            return true;
        }
        // A number cast covers everything after it: `.` and ternaries were split off above.
        if (is_array($tokens[0]) && in_array($tokens[0][0], [T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST], true)) {
            return true;
        }
        $call = self::wholeCall($expr);
        if ($call === null) {
            return false;
        }
        [$name, $args] = $call;
        $argList = self::splitPhpArgs($args);
        foreach ($argList as $arg) {
            // Unpacked or named arguments cannot be checked by position.
            if (str_starts_with($arg, '...') || preg_match('/^[A-Za-z_]\w*\s*:(?!:)/', $arg)) {
                return false;
            }
        }
        if (in_array($name, self::FIXED_ARG_CALLS, true) || (($ctx === 'js' || $ctx === 'jsurl') && in_array($name, ['$this->htmlTranslate', 'Pt_Commons_TranslateUtility::htmlTranslate', '\Pt_Commons_TranslateUtility::htmlTranslate'], true))) {
            foreach ($argList as $arg) {
                if (!self::isFixedPhpText($arg)) {
                    return false;
                }
            }
            return true;
        }
        if (in_array($name, self::NUMBER_CALLS, true)) {
            return true;
        }
        if (in_array($name, self::ENCODING_CALLS, true)) {
            return !(str_starts_with($ctx, 'url') || $ctx === 'jsurl') || !in_array($name, ['urlencode', 'rawurlencode'], true);
        }
        if ($name === 'number_format') {
            // The separators are written as given.
            foreach (array_slice($argList, 1) as $arg) {
                if (!self::isFixedPhpText($arg)) {
                    return false;
                }
            }
            return true;
        }
        $htmlEscape = in_array($name, self::HTML_ESCAPE_CALLS, true)
            && (!in_array($name, ['htmlspecialchars', 'htmlentities'], true)
                || !isset($argList[1]) || in_array('ENT_QUOTES', self::constantFlags($argList[1]), true));
        if ($name === '$this->url') {
            // Encoded values hold no quote or markup, except in bare script code.
            // Zend encodes with urlencode(), which a javascript: URL decodes again.
            return !in_array($ctx, ['script', 'jsurl', 'urldq', 'urlsq'], true) && self::isSafeUrlCall($name, $argList);
        }
        $json = $name === 'json_encode'
            && array_diff(['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'], self::constantFlags($argList[1] ?? '')) === [];
        switch ($ctx) {
            case 'html':
                return $htmlEscape || $json || $name === '$this->escape' || in_array($name, self::RENDER_CALLS, true);
            case 'dq':
                // Zend's escape() uses ENT_COMPAT: " is escaped, ' is not.
                return $htmlEscape || $name === '$this->escape';
            case 'sq':
                return $htmlEscape;
            case 'urldq':
            case 'urlsq':
                // A javascript: URL is percent-decoded: %22 in JSON becomes a quote.
                return false;
            case 'ondq':
            case 'onsq':
                // A handler is JS inside an attribute: a JSON value, HTML-escaped
                // (escape() leaves ', so only inside a double-quoted handler).
                $jsonInside = isset($argList[0]) && (self::wholeCall($argList[0])[0] ?? '') === 'json_encode';
                // double_encode=false would let &quot; in the data decode to a quote.
                $doubleEncode = !isset($argList[3]) || strtolower($argList[3]) === 'true';
                return $jsonInside && (in_array($name, ['htmlspecialchars', 'htmlentities'], true) && $htmlEscape && $doubleEncode
                    || (str_ends_with($ctx, 'dq') && $name === '$this->escape'));
            case 'script':
                // Bare script code: only a JSON value; HTML escaping does nothing there.
                return $json;
            default:
                // uq (unquoted attribute), tag (between attributes) and js (a JS string): numbers, encodings and fixed text only.
                return false;
        }
    }

    /** $this->url() encodes its values unless the fourth argument turns that off. */
    private static function isSafeUrlCall(string $name, array $argList): bool
    {
        return $name === '$this->url' && (count($argList) < 4 || strtolower($argList[3]) === 'true');
    }

    /**
     * The constants of a flags argument made only of NAME | NAME | ...,
     * or [] when it is anything else.
     *
     * @return list<string>
     */
    private static function constantFlags(string $flags): array
    {
        if (!preg_match('/^[A-Z][A-Z0-9_]*(?:\s*\|\s*[A-Z][A-Z0-9_]*)*$/', trim($flags))) {
            return [];
        }
        return array_map('trim', explode('|', $flags));
    }

    private static function isFixedPhpText(string $arg): bool
    {
        $tokens = self::phpTokens($arg);
        return count($tokens) === 1 && is_array($tokens[0]) && in_array($tokens[0][0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER], true);
    }

    /**
     * `name(args)` where the call's closing parenthesis ends the expression.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function wholeCall(string $expr): ?array
    {
        if (!preg_match('/^(\\\\?[A-Za-z_][A-Za-z0-9_]*(?:::[A-Za-z_][A-Za-z0-9_]*)?|\$this(?:->[A-Za-z_][A-Za-z0-9_]*(?:\(\))?)+)\s*\(/', $expr, $m)) {
            return null;
        }
        $name = $m[1];
        // `$this->layout()->content` style chains end without a call.
        $open = strlen($m[0]) - 1;
        $tokens = self::phpTokens(substr($expr, $open));
        $depth = 0;
        $args = '';
        $closed = false;
        foreach ($tokens as $k => $tok) {
            if ($closed) {
                return null;
            }
            $text = is_array($tok) ? $tok[1] : $tok;
            if (!is_array($tok) && ($tok === '(' || $tok === '[' || $tok === '{')) {
                $depth++;
                if ($k === 0) {
                    continue;
                }
            } elseif (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif (!is_array($tok) && ($tok === ')' || $tok === ']' || $tok === '}')) {
                $depth--;
                if ($depth === 0) {
                    $closed = true;
                    continue;
                }
            }
            $args .= $text;
        }
        return $closed ? [$name, trim($args)] : null;
    }

    /** @return list<string> */
    private static function splitPhpArgs(string $args): array
    {
        if (trim($args) === '') {
            return [];
        }
        $parts = [''];
        $depth = 0;
        foreach (self::phpTokens($args) as $tok) {
            if (!is_array($tok)) {
                if ($tok === '(' || $tok === '[' || $tok === '{') {
                    $depth++;
                } elseif ($tok === ')' || $tok === ']' || $tok === '}') {
                    $depth--;
                } elseif ($depth === 0 && $tok === ',') {
                    $parts[] = '';
                    continue;
                }
            } elseif (in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            }
            $parts[count($parts) - 1] .= is_array($tok) ? $tok[1] : $tok;
        }
        return array_map('trim', $parts);
    }

    /**
     * Split on the loosest top-level operator: a ternary or `??` first
     * (results), then `.` (joined parts).
     *
     * @return array{kind: string, parts: list<string>}
     */
    private static function splitPhp(string $expr): array
    {
        $tokens = self::phpTokens($expr, true);
        $depth = 0;
        $q = null;
        $colon = null;
        $coalesce = null;
        $dots = [];
        foreach ($tokens as $k => $tok) {
            if (!is_array($tok)) {
                if ($tok === '(' || $tok === '[' || $tok === '{') {
                    $depth++;
                } elseif ($tok === ')' || $tok === ']' || $tok === '}') {
                    $depth--;
                } elseif ($depth === 0 && $tok === '?' && $q === null) {
                    $q = $k;
                } elseif ($depth === 0 && $tok === ':' && $q !== null && $colon === null) {
                    $colon = $k;
                } elseif ($depth === 0 && $tok === '.') {
                    $dots[] = $k;
                }
            } elseif (in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif ($depth === 0 && $tok[0] === T_COALESCE && $coalesce === null) {
                $coalesce = $k;
            }
        }
        $slice = static fn (int $from, int $to): string => trim(implode('', array_map(
            static fn ($t) => is_array($t) ? $t[1] : $t,
            array_slice($tokens, $from, $to - $from)
        )));
        if ($q !== null && $colon !== null) {
            $then = $slice($q + 1, $colon);
            $else = $slice($colon + 1, count($tokens));
            // `a ?: b` writes a itself.
            return ['kind' => 'ternary', 'parts' => [$then === '' ? $slice(0, $q) : $then, $else]];
        }
        if ($coalesce !== null) {
            return ['kind' => 'ternary', 'parts' => [$slice(0, $coalesce), $slice($coalesce + 1, count($tokens))]];
        }
        if ($dots !== []) {
            $parts = [];
            $from = 0;
            foreach ($dots as $d) {
                $parts[] = $slice($from, $d);
                $from = $d + 1;
            }
            $parts[] = $slice($from, count($tokens));
            return ['kind' => 'join', 'parts' => $parts];
        }
        return ['kind' => 'atom', 'parts' => [$expr]];
    }

    /** @return list<array{0: int, 1: string, 2: int}|string> */
    private static function phpTokens(string $expr, bool $keepSpace = false): array
    {
        $tokens = token_get_all('<?php ' . $expr . ';');
        array_shift($tokens);
        array_pop($tokens);
        return $keepSpace ? $tokens : array_values(array_filter($tokens, static fn ($t) => !is_array($t) || $t[0] !== T_WHITESPACE));
    }

    private static function stripParens(string $expr): string
    {
        while (str_starts_with($expr, '(') && str_ends_with($expr, ')')) {
            $tokens = self::phpTokens($expr);
            $depth = 0;
            $last = count($tokens) - 1;
            foreach ($tokens as $k => $tok) {
                if ($tok === '(') {
                    $depth++;
                } elseif ($tok === ')') {
                    $depth--;
                    if ($depth === 0 && $k < $last) {
                        return $expr;
                    }
                }
            }
            $expr = trim(substr($expr, 1, -1));
        }
        return $expr;
    }

    private static function norm(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    // ----------------------------------------------------------------- JS

    /**
     * HTML sinks in page scripts whose value is not fixed text or escaped.
     *
     * @return list<string>
     */
    public static function jsSinks(string $source): array
    {
        $out = [];
        $helpers = self::jsEscapeHelpers($source);
        $prop = static fn (string $names): string => '(?:\s*\??\.\s*(?:' . $names . ')\b|\s*(?:\?\.)?\s*\[\s*([\'"`])(?:' . $names . ')\1\s*\])';
        $re = '/' . $prop('html|insertAdjacentHTML') . '\s*(?:\?\.\s*)?\('
            . '|' . str_replace('\\1', '\\2', $prop('innerHTML|outerHTML')) . '\s*(?:\+|\|\||&&|\?\?)?=(?!=)'
            . '|\bdocument' . str_replace('\\1', '\\3', $prop('write|writeln')) . '\s*(?:\?\.\s*)?\(/';
        if (!preg_match_all($re, $source, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        foreach ($m[0] as [$hit, $offset]) {
            $start = $offset + strlen($hit);
            $isCall = str_ends_with($hit, '(');
            $value = $isCall ? self::callArgument($source, $start) : self::assignedValue($source, $start);
            $args = $isCall ? self::splitJsTop($value, [',']) : [$value];
            if ($args === null) {
                $args = [$value];
            }
            if (str_contains($hit, 'insertAdjacentHTML') && count($args) > 1 && preg_match('/^\s*([\'"])[a-z]+\1\s*$/i', $args[0])) {
                array_shift($args);
            }
            if (str_contains($hit, 'write')) {
                // document.write writes its arguments one after another.
                $args = [implode(' + ', array_map(static fn ($a) => '(' . $a . ')', $args))];
            }
            $unsafe = false;
            foreach ($args as $arg) {
                if (!self::isSafeJs(self::norm($arg), $helpers)) {
                    $unsafe = true;
                    break;
                }
            }
            $value = self::norm($value);
            if ($value === '' || !$unsafe) {
                continue;
            }
            $label = trim((string) preg_replace('/[\s\'"`\[\]]+|\?(?=\.)/', '', $hit), '(=+|&?.');
            $label = str_starts_with($label, 'document') ? 'document.' . ltrim(substr($label, 8), '.') : '.' . $label;
            $out[] = $label . ' ' . $value;
        }
        return $out;
    }

    /**
     * Functions this file defines that escape & < > " and '.
     *
     * @return list<string>
     */
    private static function jsEscapeHelpers(string $source): array
    {
        $helpers = [];
        $def = '/(?:function\s+([A-Za-z_$][\w$]*)\s*\(|([A-Za-z_$][\w$]*)\s*[:=]\s*function\s*\(|(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*(?:\([^)]*\)|[A-Za-z_$][\w$]*)\s*=>|^\s*([A-Za-z_$][\w$]*)\s*\([^)]*\)\s*\{)/m';
        if (!preg_match_all($def, $source, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return [];
        }
        foreach ($m as $k => $hit) {
            $name = '';
            foreach ([1, 2, 3, 4] as $g) {
                if (isset($hit[$g]) && $hit[$g][0] !== '' && $hit[$g][1] >= 0) {
                    $name = $hit[$g][0];
                    break;
                }
            }
            if ($name === '' || !preg_match('/esc/i', $name)) {
                continue;
            }
            // The body runs to the next function definition, so one helper
            // cannot borrow the entities of the helper after it.
            $from = $hit[0][1] + strlen($hit[0][0]);
            $to = isset($m[$k + 1]) ? $m[$k + 1][0][1] : strlen($source);
            $body = substr($source, $from, min($to - $from, 1500));
            // A braced body ends at the first line that closes it at the
            // declaration's indentation, or on the declaration's own line.
            $lineStart = strrpos(substr($source, 0, $hit[0][1]), "\n");
            $indent = '';
            if (preg_match('/^[ \t]*/', substr($source, $lineStart === false ? 0 : $lineStart + 1), $im)) {
                $indent = $im[0];
            }
            $close = strpos($body, "\n" . $indent . '}');
            $firstLine = strpos($body, "\n");
            $oneLine = $firstLine === false ? $body : substr($body, 0, $firstLine);
            if (str_contains($oneLine, '}') && substr_count($oneLine, '{') <= substr_count($oneLine, '}')) {
                $body = $oneLine;
            } elseif ($close !== false) {
                $body = substr($body, 0, $close);
            }
            // Only what the function returns counts: comments are dropped, and
            // the replacements must form one returned expression.
            $body = (string) preg_replace('~/\*.*?\*/|(?<![:\'"\\\\])//[^\n]*~s', '', $body);
            $returned = false;
            $subject = '(?:String\(\s*[\w$.]+\s*\)|[\w$.]+)';
            if (preg_match_all('/return\s+' . $subject . '\s*((?:\s*\.replace(?:All)?\((?:[^()]|\([^()]*\))*\))+)/', $body, $chains)) {
                foreach ($chains[1] as $chain) {
                    $returned = $returned || self::isFullHtmlEscape($chain);
                }
            }
            if (!$returned && preg_match('/return\s+' . $subject . '\s*\.replace\(\s*\/\[[^\]]+\]\/g\s*,/', $body, $mapStart, PREG_OFFSET_CAPTURE)) {
                $returned = self::isFullHtmlEscape(substr($body, $mapStart[0][1] + 6));
            }
            if ($returned) {
                $helpers[] = $name;
            }
        }
        return array_values(array_unique($helpers));
    }

    /**
     * One of the two escape styles this code base uses, written in full:
     * a chain of global replaces, one per character, or one global replace
     * of [&<>"'] through a map. Each character must map to its own entity.
     */
    private static function isFullHtmlEscape(string $body): bool
    {
        $entities = [
            '&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '(?:&#0*39;|&#x0*27;|&apos;)',
        ];
        $chain = true;
        foreach ($entities as $char => $entity) {
            $re = $char === '"' ? '(?:"|\\\\")' : ($char === "'" ? "(?:'|\\\\')" : preg_quote($char, '/'));
            $q = '[\'"]';
            $replace = '\.replace\(\s*\/' . $re . '\/g\s*,\s*' . $q . $entity . $q . '\s*\)'
                . '|\.replaceAll\(\s*' . $q . '\\\\?' . preg_quote($char, '/') . $q . '\s*,\s*' . $q . $entity . $q . '\s*\)';
            if (!preg_match('/' . $replace . '/', $body)) {
                $chain = false;
                break;
            }
        }
        if ($chain) {
            return true;
        }
        if (!preg_match('/\.replace\(\s*\/\[([^\]]+)\]\/g\s*,/', $body, $cls)) {
            return false;
        }
        foreach ($entities as $char => $entity) {
            if (!str_contains($cls[1], $char)) {
                return false;
            }
            $key = $char === '"' ? '(?:\'"\'|"\\\\"")' : ($char === "'" ? '(?:"\'"|\'\\\\\'\')' : '[\'"]' . preg_quote($char, '/') . '[\'"]');
            if (!preg_match('/' . $key . '\s*:\s*[\'"]' . $entity . '[\'"]/', $body)) {
                return false;
            }
        }
        return true;
    }

    /** @param list<string> $helpers */
    private static function isSafeJs(string $expr, array $helpers, string $before = ''): bool
    {
        if ($expr === '') {
            return true;
        }
        $expr = self::stripJsParens($expr);
        // A ternary writes one of its results, never the condition.
        $ternary = self::jsTernary($expr);
        if ($ternary !== null) {
            return self::isSafeJs($ternary[0], $helpers, $before) && self::isSafeJs($ternary[1], $helpers, $before);
        }
        $parts = self::splitJsTop($expr, ['+', '||', '&&', '??']);
        if ($parts === null) {
            return false;
        }
        if (count($parts) > 1) {
            // Fixed strings build the markup. A value that lands in an event
            // handler or an unquoted attribute needs more than HTML escaping.
            foreach (self::flattenJs($parts) as $part) {
                $literal = self::jsLiteral($part);
                if ($literal === null) {
                    $ctx = self::contextOf($before, false);
                    $strict = str_starts_with($ctx, 'on') || str_starts_with($ctx, 'url') || in_array($ctx, ['uq', 'tag', 'js', 'jsurl'], true);
                    // A choice between fixed fragments (on ? ' checked' : '') is fine anywhere.
                    $t = self::jsTernary($part);
                    $fixedChoice = $t !== null && self::jsLiteral($t[0]) !== null && self::jsLiteral($t[1]) !== null
                        && !str_contains($part, '<?');
                    if ($strict && !$fixedChoice && !preg_match('/^-?\d+(?:\.\d+)?$/', $part)) {
                        return false;
                    }
                    if (!self::isSafeJs($part, $helpers, $before)) {
                        return false;
                    }
                    // A choice between fixed fragments carries the first one's markup on.
                    $before .= $fixedChoice ? (string) self::jsLiteral($t[0] ?? '') : ' X ';
                    continue;
                }
                if (!self::isSafeJs($part, $helpers, $before)) {
                    return false;
                }
                $before .= $literal;
            }
            return true;
        }
        // Fixed text: one quoted string with no ${...}. PHP inside it must be HTML-safe output.
        if (preg_match('/^(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|`(?:[^`$\\\\]|\\\\.)*`)$/s', self::maskPhp($expr))) {
            return !str_contains($expr, '<?') || self::jsEmbeddedPhpIsHtmlSafe($expr, $before);
        }
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $expr)) {
            return true;
        }
        // A whole call of an escape helper defined in this file.
        if (preg_match('/^(?:this\.)?([A-Za-z_$][\w$]*)\s*\(/', $expr, $m) && in_array($m[1], $helpers, true)) {
            $inner = self::callArgument($expr, strlen($m[0]));
            return strlen($m[0]) + strlen($inner) + 1 === strlen($expr);
        }
        return false;
    }

    /** The text of a fixed JS string (no ${...}, no PHP), or null. */
    private static function jsLiteral(string $part): ?string
    {
        if (!preg_match('/^(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"|`((?:[^`$\\\\]|\\\\.)*)`)$/s', self::maskPhp($part), $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        // PHP inside is checked on its own (isSafeJs). Here it stands for text.
        return stripcslashes((string) ($m[1] ?? $m[2] ?? $m[3]));
    }

    /**
     * PHP inside a JS string that a sink parses as HTML. JS-string escaping
     * (jsTranslate) does not count unless its key is fixed text.
     */
    private static function jsEmbeddedPhpIsHtmlSafe(string $expr, string $before = ''): bool
    {
        if (!preg_match_all('/<\?(?:=|php\b)(.*?)\?>/s', $expr, $m, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        foreach ($m[0] as [$php, $offset]) {
            // In a javascript: link the URL is decoded too, so URL encoding does not count there.
            $markup = $before . stripcslashes(self::maskPhp(substr($expr, 1, max(0, $offset - 1))));
            $ctx = self::contextOf($markup, false);
            $forced = (str_starts_with($ctx, 'url') || $ctx === 'jsurl') ? 'jsurl' : 'js';
            if (self::phpOutputs($php, $forced) !== []) {
                return false;
            }
        }
        return true;
    }

    /**
     * The operands of a `+` join, with grouped joins opened up so the
     * markup they build carries on to the next operand.
     *
     * @param list<string> $parts
     * @return list<string>
     */
    private static function flattenJs(array $parts): array
    {
        $flat = [];
        foreach ($parts as $part) {
            $part = self::stripJsParens($part);
            $inner = self::jsTernary($part) === null ? self::splitJsTop($part, ['+']) : null;
            if ($inner !== null && count($inner) > 1) {
                foreach (self::flattenJs($inner) as $p) {
                    $flat[] = $p;
                }
                continue;
            }
            $flat[] = $part;
        }
        return $flat;
    }

    /** Replace PHP tags inside JS text with a neutral placeholder. */
    private static function maskPhp(string $s): string
    {
        // Spaced, so PHP that writes an attribute keeps the attribute boundaries.
        return (string) preg_replace('/<\?(?:=|php\b).*?\?>/s', ' PHP ', $s);
    }

    private static function stripJsParens(string $expr): string
    {
        while (str_starts_with($expr, '(') && str_ends_with($expr, ')')) {
            $inner = self::callArgument($expr, 1);
            if (strlen($inner) + 2 !== strlen($expr)) {
                return $expr;
            }
            $expr = self::norm($inner);
        }
        return $expr;
    }

    /**
     * The two results of a top-level `cond ? a : b`, or null.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function jsTernary(string $expr): ?array
    {
        $q = self::topLevelIndex($expr, '?');
        if ($q === null) {
            return null;
        }
        $rest = substr($expr, $q + 1);
        $c = self::topLevelIndex($rest, ':');
        if ($c === null) {
            return null;
        }
        return [self::norm(substr($rest, 0, $c)), self::norm(substr($rest, $c + 1))];
    }

    private static function topLevelIndex(string $s, string $char): ?int
    {
        $depth = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '<' && substr($s, $i, 2) === '<?') {
                $end = strpos($s, '?>', $i);
                if ($end === false) {
                    return null;
                }
                $i = $end + 1;
                continue;
            }
            if ($c === '"' || $c === "'" || $c === '`') {
                $i = self::skipString($s, $i, $len);
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($depth === 0 && $c === $char) {
                // `?.` and `??` are not a ternary.
                if ($char === '?' && (($s[$i + 1] ?? '') === '.' || ($s[$i + 1] ?? '') === '?' || ($i > 0 && $s[$i - 1] === '?'))) {
                    continue;
                }
                return $i;
            }
        }
        return null;
    }

    /**
     * Split on top-level operators. Null when brackets do not balance.
     *
     * @param list<string> $ops
     * @return list<string>|null
     */
    private static function splitJsTop(string $expr, array $ops): ?array
    {
        $parts = [''];
        $depth = 0;
        $len = strlen($expr);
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
            } elseif ($depth === 0) {
                foreach ($ops as $op) {
                    if (substr($expr, $i, strlen($op)) === $op && !($op === '+' && (($expr[$i + 1] ?? '') === '+' || ($expr[$i + 1] ?? '') === '='))) {
                        $parts[] = '';
                        $i += strlen($op) - 1;
                        continue 2;
                    }
                }
            }
            $parts[count($parts) - 1] .= $c;
        }
        if ($depth !== 0) {
            return null;
        }
        $parts = array_map([self::class, 'norm'], $parts);
        return in_array('', $parts, true) && count($parts) > 1 ? null : $parts;
    }

    /** Text up to the parenthesis that closes the call, skipping quoted text and PHP. */
    private static function callArgument(string $s, int $i): string
    {
        $depth = 1;
        $len = strlen($s);
        $start = $i;
        $limit = min($len, $i + self::MAX_ARG);
        for (; $i < $limit; $i++) {
            $c = $s[$i];
            if ($c === '<' && substr($s, $i, 2) === '<?') {
                $end = strpos($s, '?>', $i);
                $i = $end === false ? $limit : $end + 1;
                continue;
            }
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
        // Unterminated: report it whole so it cannot pass as safe.
        return substr($s, $start, $limit - $start) . ' (unterminated)';
    }

    /**
     * The assigned value: up to a top-level `;`, a closing bracket, or a line
     * end that does not continue the expression.
     */
    private static function assignedValue(string $s, int $i): string
    {
        $len = strlen($s);
        $start = $i;
        $depth = 0;
        $limit = min($len, $i + self::MAX_ARG);
        for (; $i < $limit; $i++) {
            $c = $s[$i];
            if ($c === '<' && substr($s, $i, 2) === '<?') {
                $end = strpos($s, '?>', $i);
                $i = $end === false ? $limit : $end + 1;
                continue;
            }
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
            } elseif ($depth === 0 && ($c === ';' || $c === ',')) {
                break;
            } elseif ($depth === 0 && $c === "\n") {
                $before = rtrim(substr($s, $start, $i - $start));
                $after = ltrim(substr($s, $i, 200));
                $continues = $before === ''
                    || preg_match('/(?:[+\-*\/%=,?:(\[{.]|\|\||&&|\?\?)$/', $before)
                    || preg_match('/^(?:[+\-*\/%?:.,\[]|\|\||&&|\?\?)/', $after);
                if (!$continues) {
                    break;
                }
            }
        }
        return substr($s, $start, $i - $start) . ($i >= $limit && $limit < $len ? ' (unterminated)' : '');
    }

    private static function skipString(string $s, int $i, int $limit): int
    {
        $q = $s[$i];
        for ($i++; $i < $limit; $i++) {
            if ($s[$i] === '\\') {
                $i++;
                continue;
            }
            if ($s[$i] === '<' && substr($s, $i, 2) === '<?') {
                // PHP inside a JS string may use the same quote.
                $end = strpos($s, '?>', $i);
                if ($end !== false && $end < $limit) {
                    $i = $end + 1;
                    continue;
                }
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
$php = [OutputEscapingScan::class, 'phpOutputs'];
$js = [OutputEscapingScan::class, 'jsSinks'];
$esc = "function escapeHtml(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\"/g, '&quot;').replace(/'/g, '&#39;'); }\n";

// PHP: found.
$check('raw echo', $php('<td><?= $row["name"] ?></td>'), ['$row["name"]']);
$check('joined echo', $php('<?php echo "<td>" . $name . "</td>"; ?>'), ['$name']);
$check('interpolated string', $php('<?php echo "<td>$name</td>"; ?>'), ['"<td>$name</td>"']);
$check('data ternary', $php("<?= \$on ? \$label : '' ?>"), ["\$on ? \$label : ''"]);
$check('sprintf with data', $php('<?= sprintf($this->translate->_("Hi %s"), $name) ?>'), ['sprintf($this->translate->_("Hi %s"), $name)']);
$check('escape then raw', $php('<?= ($this->escape($a) . $raw) ?>'), ['$raw']);
$check('count as condition', $php('<?= count($rows) ? $raw : "" ?>'), ['count($rows) ? $raw : ""']);
$check('escape in branch then raw', $php('<?= $ok ? htmlspecialchars($a) . $raw : "" ?>'), ['$ok ? htmlspecialchars($a) . $raw : ""']);
$check('escape property not a call', $php('<?= $this->escape ?>'), ['$this->escape']);
$check('translate with data', $php('<?= $this->translate->_($raw) ?>'), ['$this->translate->_($raw)']);
$check('safeTranslate with data', $php('<?= $this->safeTranslate($raw) ?>'), ['$this->safeTranslate($raw)']);
$check('assetUrl with data', $php('<?= $this->assetUrl($raw) ?>'), ['$this->assetUrl($raw)']);
$check('max with data', $php('<?= max([$raw]) ?>'), ['max([$raw])']);
$check('plain json_encode', $php('<?= json_encode($raw) ?>'), ['json_encode($raw)']);
$check('date with data', $php('<?= date($raw) ?>'), ['date($raw)']);
$check('comma after ternary', $php('<?php echo $ok ? "a" : 0, $raw; ?>'), ['$raw']);
$check('echo after print in if', $php('<?php if (print htmlspecialchars($x)) { echo $raw; } ?>'), ['$raw']);
$check('paren inside string', $php('<?php echo htmlspecialchars("$x("); echo $raw; ?>'), ['$raw']);
$check('escape in single-quoted attribute', $php("<input value='<?= \$this->escape(\$raw) ?>'>"), ['$this->escape($raw)']);
$check('htmlspecialchars without quotes', $php('<input value="<?= htmlspecialchars($raw, ENT_NOQUOTES) ?>">'), ['htmlspecialchars($raw, ENT_NOQUOTES)']);
$check('json flags conditional', $php("<?= json_encode(\$raw, \$safe ? JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT : 0) ?>"), ['json_encode($raw, $safe ? JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT : 0)']);
$check('number_format separator', $php('<?= number_format(1234, 0, ".", $raw) ?>'), ['number_format(1234, 0, ".", $raw)']);
$check('headScript with content', $php('<?= $this->headScript("SCRIPT", $raw) ?>'), ['$this->headScript("SCRIPT", $raw)']);
$check('echo in single-quoted attribute', $php("<input value='<?php echo \$this->escape(\$raw); ?>'>"), ['$this->escape($raw)']);
$check('second echo in single-quoted attribute', $php("<input value='<?= (int)\$id ?>-<?= \$this->escape(\$raw) ?>'>"), ['$this->escape($raw)']);
$check('json in double-quoted attribute', $php('<input value="<?= json_encode($raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>">'), ['json_encode($raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)']);
$check('flags with ||', $php('<?= htmlspecialchars($raw, ENT_QUOTES || ENT_SUBSTITUTE) ?>'), ['htmlspecialchars($raw, ENT_QUOTES || ENT_SUBSTITUTE)']);
$check('json flags with ||', $php('<?= json_encode($raw, JSON_HEX_TAG || JSON_HEX_AMP || JSON_HEX_APOS || JSON_HEX_QUOT) ?>'), ['json_encode($raw, JSON_HEX_TAG || JSON_HEX_AMP || JSON_HEX_APOS || JSON_HEX_QUOT)']);
$check('url without encoding', $php('<?= $this->url(["name" => $raw], "default", true, false) ?>'), ['$this->url(["name" => $raw], "default", true, false)']);
$check('unpacked arguments', $php('<?= number_format(...[1234, 0, ".", $raw]) ?>'), ['number_format(...[1234, 0, ".", $raw])']);
$check('print then or', $php('<?php print $raw or $ok ? "a" : "b"; ?>'), ['$raw']);
$check('attribute opened in PHP', $php("<?php echo \"<option value='\" . \$this->escape(\$raw) . \"'>Label</option>\"; ?>"), ['$this->escape($raw)']);
$check('handler with html escaping', $php("<button onclick=\"edit('<?= htmlspecialchars(\$raw) ?>')\">"), ['htmlspecialchars($raw)']);
$check('json after opposite quote', $php("<button onclick=\"edit('a', <?= json_encode(\$raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)\">"), ['json_encode($raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)']);
$check('unquoted attribute', $php('<input value=<?= htmlspecialchars($raw) ?>>'), ['htmlspecialchars($raw)']);
$check('unquoted attribute in PHP', $php("<?php echo '<option value=' . htmlspecialchars(\$raw) . '>Label</option>'; ?>"), ['htmlspecialchars($raw)']);
$check('escape in script string', $php("<script>\n    edit('<?= \$this->escape(\$raw) ?>');\n</script>"), ['$this->escape($raw)']);
$check('escape in bare script', $php("<script>\nvar n = <?= \$this->escape(\$raw) ?>;\n</script>"), ['$this->escape($raw)']);
$check('named url argument', $php('<?= $this->url(["name" => $raw], encode: false) ?>'), ['$this->url(["name" => $raw], encode: false)']);
$check('json inside handler string', $php("<button onclick=\"edit('<?= htmlspecialchars(json_encode(\$raw)) ?>')\">"), ['htmlspecialchars(json_encode($raw))']);
$check('javascript link', $php("<a href=\"javascript:edit('<?= htmlspecialchars(\$raw) ?>')\">"), ['htmlspecialchars($raw)']);
$check('comma args keep context', $php("<?php echo \"<option value='\", \$this->escape(\$raw), \"'>Label</option>\"; ?>"), ['$this->escape($raw)']);
$check('statements keep context', $php("<?php\necho \"<option value='\";\necho \$this->escape(\$raw);\necho \"'>Label</option>\";\n?>"), ['$this->escape($raw)']);
$check('less-than in handler', $php("<button onclick=\"if (i < 5) edit('<?= htmlspecialchars(\$raw) ?>')\">"), ['htmlspecialchars($raw)']);
$check('less-than in earlier attribute', $php("<a title=\"Count < 5\" onclick=\"edit('<?= htmlspecialchars(\$raw) ?>')\">"), ['htmlspecialchars($raw)']);
$check('json in multi-line template literal', $php("<script>\nconst msg = `Hello\n<?= json_encode(\$raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>`;\n</script>"), ['json_encode($raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)']);
$check('escaped value between attributes', $php('<input type="text" <?= $this->escape($attrs) ?>>'), ['$this->escape($attrs)']);
$check('url-encoded in javascript link', $php("<a href=\"javascript:edit('<?= rawurlencode(\$raw) ?>')\">"), ['rawurlencode($raw)']);
$check('handler after conditional attribute', $php("<input value=\"yes\"<?= \$on ? ' checked' : '' ?>\n    onchange=\"edit('<?= htmlspecialchars(\$raw) ?>')\">"), ['htmlspecialchars($raw)']);
$check('fragment right after attribute', $php('<input value="yes"<?= $this->escape($attrs) ?>>'), ['$this->escape($attrs)']);
$check('json in javascript link', $php('<a href="javascript:edit(<?= htmlspecialchars(json_encode($raw)) ?>)">'), ['htmlspecialchars(json_encode($raw))']);
$check('no space between attributes', $php("<input name=\"test\"id=\"foo\" onchange=\"edit('<?= htmlspecialchars(\$raw) ?>')\">"), ['htmlspecialchars($raw)']);
$check('conditional tag then handler', $php("<?= (\$ok ? '<button class=\"primary\"' : '<button class=\"secondary\"') . ' onclick=\"edit(' . htmlspecialchars(\$raw) . ')\">' ?>"), ['htmlspecialchars($raw)']);
$check('json without double encoding in handler', $php("<button onclick=\"edit(<?= htmlspecialchars(json_encode(\$raw), ENT_QUOTES, 'UTF-8', false) ?>)\">"), ["htmlspecialchars(json_encode(\$raw), ENT_QUOTES, 'UTF-8', false)"]);
$check('url helper in javascript link', $php("<a href=\"javascript:go('<?= \$this->url(['id' => \$raw]) ?>')\">"), ["\$this->url(['id' => \$raw])"]);
// PHP: passes.
$check('fixed attribute choice', $php("<input type=\"checkbox\" <?= \$on ? 'checked' : '' ?>>"), []);
$check('base64 in javascript link', $php("<a href=\"javascript:edit('<?= base64_encode(\$id) ?>')\">"), []);
$check('template script is HTML', $php("<script type=\"text/template\">\n<option value=\"<?= \$this->escape(\$x) ?>\">\n</script>"), []);
$check('escaped json in double-quoted handler', $php('<a onclick="go(<?= $this->escape(json_encode($x)) ?>);">'), []);
$check('handler with escaped json', $php("<a onclick=\"go(<?= htmlspecialchars(json_encode(\$x), ENT_QUOTES, 'UTF-8') ?>);\">"), []);
$check('escape in PHP-built double-quoted attribute', $php('<?php echo \'<option value="\' . $this->escape($raw) . \'">\'; ?>'), []);
$check('json in script code', $php("<script>\nvar d = <?= json_encode(\$x, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;\n</script>"), []);
$check('json in script block', $php('<script>var d = <?= json_encode($x, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>'), []);
$check('escape in double-quoted attribute', $php('<input value="<?= $this->escape($raw) ?>">'), []);
$check('htmlspecialchars ENT_QUOTES', $php("<input value='<?= htmlspecialchars(\$raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>'>"), []);
$check('layout content', $php('<?= $this->layout()->content ?>'), []);
$check('headScript render', $php('<?= $this->headScript() ?>'), []);
$check('escaped echo', $php('<td><?= $this->escape($row["name"]) ?></td>'), []);
$check('fixed ternary', $php("<?= \$on ? 'checked' : '' ?>"), []);
$check('escaped coalesce', $php('<?= $this->escape($a ?? "") ?>'), []);
$check('int cast', $php('<?= (int) $id ?>'), []);
$check('fixed translation', $php('<?= $this->translate->_("Save") ?>'), []);
$check('htmlTranslate with data', $php('<?= $this->htmlTranslate($label) ?>'), []);
$check('safe json_encode', $php('<?= json_encode($x, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>'), []);
$check('safe join in branch', $php("<?= \$x ? '<b>' . \$this->escape(\$y) . '</b>' : '' ?>"), []);
$check('join in condition', $php('<?= $x . $y ? "a" : "b" ?>'), []);
$check('nested fixed ternary', $php('<?= $a ? "x" : ($b ? "y" : "z") ?>'), []);
$check('fixed heredoc', $php("<?php echo <<<EOT\n<b>fixed</b>\nEOT;\n?>"), []);
// JS: found.
$check('html', $js('$("#x").html(row.name);'), ['.html row.name']);
$check('html joined', $js("\$('#x').html('<b>' + row.name + '</b>');"), [".html '<b>' + row.name + '</b>'"]);
$check('innerHTML', $js('el.innerHTML = msg;'), ['.innerHTML msg']);
$check('data ternary html', $js("\$('#x').html(on ? row.name : '');"), [".html on ? row.name : ''"]);
$check('php inside html', $js("\$('#x').html('<?= \$msg ?>');"), [".html '<?= \$msg ?>'"]);
$check('helper or raw', $js($esc . 'x.html(escapeHtml(a) || raw);'), ['.html escapeHtml(a) || raw']);
$check('write two args', $js($esc . 'document.write(escapeHtml(a), raw);'), ['document.write escapeHtml(a), raw']);
$check('write raw then ternary', $js('document.write(raw, ok ? "a" : "b");'), ['document.write raw, ok ? "a" : "b"']);
$check('text-only helper in attribute', $js("function vsaEscape(s) { return \$('<div/>').text(s).html(); }\nx.html('<a title=\"' + vsaEscape(raw) + '\">');"), ['.html \'<a title="\' + vsaEscape(raw) + \'">\'']);
$check('helper not defined here', $js('x.html(escapeHtml(raw));'), ['.html escapeHtml(raw)']);
$check('jsTranslate with data', $js("x.html(\"<?= \$this->jsTranslate(\$raw) ?>\");"), ['.html "<?= $this->jsTranslate($raw) ?>"']);
$check('innerHTML next line', $js("el.innerHTML =\n    raw;"), ['.innerHTML raw']);
$check('innerHTML continued', $js("el.innerHTML = \"prefix\"\n    + raw;"), ['.innerHTML "prefix" + raw']);
$check('innerHTML ||=', $js('el.innerHTML ||= raw;'), ['.innerHTML raw']);
$check('innerHTML bracket', $js('el["innerHTML"] = raw;'), ['.innerHTML raw']);
$check('helper borrows next helper', $js("function esc(s) { return s; }\n" . $esc . 'x.html(esc(raw));'), ['.html esc(raw)']);
$check('json inside sink string', $js("x.html('<?= json_encode(\$raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>');"), [".html '<?= json_encode(\$raw, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>'"]);
$check('escape inside sink string', $js("x.html('<b><?= \$this->escape(\$raw) ?></b>');"), [".html '<b><?= \$this->escape(\$raw) ?></b>'"]);
$check('comma then ternary', $js('el.innerHTML = raw, ok ? "a" : "b";'), ['.innerHTML raw']);
$check('bracket call', $js("x['html'](raw);"), ['.html raw']);
$check('optional call', $js('x.html?.(raw);'), ['.html raw']);
$check('bracket insertAdjacentHTML', $js("el['insertAdjacentHTML']('beforeend', raw);"), [".insertAdjacentHTML 'beforeend', raw"]);
$check('optional insertAdjacentHTML', $js("el.insertAdjacentHTML?.('beforeend', raw);"), [".insertAdjacentHTML 'beforeend', raw"]);
$check('bracket write', $js("document['write'](raw);"), ['document.write raw']);
$check('spaced innerHTML', $js('el . innerHTML = raw;'), ['.innerHTML raw']);
$check('unrelated entities after helper', $js("function esc(s) { return s; }\nconst entities = ['&amp;', '&lt;', '&gt;', '&quot;', '&#39;'];\nx.html(esc(raw));"), ['.html esc(raw)']);
$check('non-global replace', $js("function escapeHtml(s) {\n    return String(s).replace(/&/, '&amp;').replace(/</, '&lt;').replace(/>/, '&gt;').replace(/\"/, '&quot;').replace(/'/, '&#39;');\n}\nx.html(escapeHtml(raw));"), ['.html escapeHtml(raw)']);
$check('htmlspecialchars inside sink string', $js("x.html('<b><?= htmlspecialchars(\$raw) ?></b>');"), [".html '<b><?= htmlspecialchars(\$raw) ?></b>'"]);
$check('optional document', $js('document?.write(raw);'), ['document.write raw']);
$check('optional bracket document', $js("document?.['write'](raw);"), ['document.write raw']);
$check('template-literal name call', $js('x[`html`](raw);'), ['.html raw']);
$check('template-literal name assign', $js('el[`innerHTML`] = raw;'), ['.innerHTML raw']);
$check('continued with bracket', $js("el.innerHTML = \"\"\n    [0] || raw;"), ['.innerHTML "" [0] || raw']);
$check('string replace not global', $js("function escapeHtml(s) {\n    return String(s)\n        .replace(/&/g, '&amp;')\n        .replace('<', '&lt;')\n        .replace(/>/g, '&gt;')\n        .replace(/\"/g, '&quot;')\n        .replace(/'/g, '&#39;');\n}\nx.html(escapeHtml(raw));"), ['.html escapeHtml(raw)']);
$check('copy-paste entity', $js("function escapeHtml(s) {\n    return String(s)\n        .replace(/&/g, '&amp;')\n        .replace(/>/g, '&lt;')\n        .replace(/>/g, '&gt;')\n        .replace(/\"/g, '&quot;')\n        .replace(/'/g, '&#39;');\n}\nx.html(escapeHtml(raw));"), ['.html escapeHtml(raw)']);
$check('map missing a character', $js("function escapeHtml(s) {\n    return String(s).replace(/[&>\"']/g, function (c) {\n        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '\"': '&quot;', \"'\": '&#39;' })[c];\n    });\n}\nx.html(escapeHtml(raw));"), ['.html escapeHtml(raw)']);
$check('escaped value in sink handler', $js($esc . "x.html('<a onclick=\"edit(\\'' + escapeHtml(raw) + '\\')\">');"), [".html '<a onclick=\"edit(\\'' + escapeHtml(raw) + '\\')\">'"]);
$check('discarded replacements', $js("function escapeHtml(s) {\n    String(s)\n        .replace(/&/g, '&amp;')\n        .replace(/</g, '&lt;')\n        .replace(/>/g, '&gt;')\n        .replace(/\"/g, '&quot;')\n        .replace(/'/g, '&#39;');\n    return s;\n}\nx.html(escapeHtml(raw));"), ['.html escapeHtml(raw)']);
$check('commented-out replacement', $js("function escapeHtml(s) {\n    return String(s)\n        .replace(/&/g, '&amp;')\n        // .replace(/</g, '&lt;')\n        .replace(/>/g, '&gt;')\n        .replace(/\"/g, '&quot;')\n        .replace(/'/g, '&#39;');\n}\nx.html(escapeHtml(raw));"), ['.html escapeHtml(raw)']);
$check('translated title before handler', $js($esc . "x.html('<button title=\"<?= \$this->jsTranslate(\"Edit\") ?>\" onclick=\"edit(\\'' + escapeHtml(raw) + '\\')\">');"), [".html '<button title=\"<?= \$this->jsTranslate(\"Edit\") ?>\" onclick=\"edit(\\'' + escapeHtml(raw) + '\\')\">'"]);
$check('early return then discarded chain', $js("function escapeHtml(s) {\n    if (!s) return '';\n    String(s)\n        .replace(/&/g, '&amp;')\n        .replace(/</g, '&lt;')\n        .replace(/>/g, '&gt;')\n        .replace(/\"/g, '&quot;')\n        .replace(/'/g, '&#39;');\n    return s;\n}\nx.html(escapeHtml(raw));"), ['.html escapeHtml(raw)']);
$check('escaped value between attributes in sink', $js($esc . "x.html('<input ' + escapeHtml(raw) + '>');"), [".html '<input ' + escapeHtml(raw) + '>'"]);
$check('write args keep context', $js($esc . "document.write('<a onclick=\"edit(\\'', escapeHtml(raw), '\\')\">');"), ["document.write '<a onclick=\"edit(\\'', escapeHtml(raw), '\\')\">'"]);
$check('sink handler after conditional attribute', $js($esc . "x.html('<input value=\"yes\"' + (on ? ' checked' : '')\n    + ' onchange=\"edit(\\'' + escapeHtml(raw) + '\\')\">');"), [".html '<input value=\"yes\"' + (on ? ' checked' : '') + ' onchange=\"edit(\\'' + escapeHtml(raw) + '\\')\">'"]);
$check('sink fragment right after attribute', $js($esc . "x.html('<input value=\"yes\"' + escapeHtml(attrs) + '>');"), [".html '<input value=\"yes\"' + escapeHtml(attrs) + '>'"]);
$check('url-encoded php in sink link', $js("x.html('<a href=\"javascript:edit(\\'<?= rawurlencode(\$raw) ?>\\')\">Edit</a>');"), [".html '<a href=\"javascript:edit(\\'<?= rawurlencode(\$raw) ?>\\')\">Edit</a>'"]);
$check('php conditional attribute in sink', $js($esc . "x.html('<input value=\"yes\"<?= \$on ? \" checked\" : \"\" ?> onchange=\"edit(\\'' + escapeHtml(raw) + '\\')\">');"), [".html '<input value=\"yes\"<?= \$on ? \" checked\" : \"\" ?> onchange=\"edit(\\'' + escapeHtml(raw) + '\\')\">'"]);
$check('php conditional then fragment in sink', $js($esc . "x.html('<input value=\"yes\"<?= \$on ? \" checked\" : \"\" ?>' + escapeHtml(attrs) + '>');"), [".html '<input value=\"yes\"<?= \$on ? \" checked\" : \"\" ?>' + escapeHtml(attrs) + '>'"]);
$check('grouped join keeps context', $js($esc . "x.html(('<button title=\"' + escapeHtml(title) + '\" onclick=\"edit(\\'')\n    + escapeHtml(raw) + '\\')\">');"), [".html ('<button title=\"' + escapeHtml(title) + '\" onclick=\"edit(\\'') + escapeHtml(raw) + '\\')\">'"]);
$check('escaped newline before handler', $js($esc . "x.html('<input value=\"yes\"\\n onchange=\"edit(\\'' + escapeHtml(raw) + '\\')\">');"), [".html '<input value=\"yes\"\\n onchange=\"edit(\\'' + escapeHtml(raw) + '\\')\">'"]);
$check('no space between attributes in sink', $js($esc . "x.html('<select name=\"t[]\"id=\"t\" onchange=\"set(this.value, ' + escapeHtml(raw) + ')\">');"), [".html '<select name=\"t[]\"id=\"t\" onchange=\"set(this.value, ' + escapeHtml(raw) + ')\">'"]);
$check('conditional tag then handler in sink', $js($esc . "x.html((ok ? '<button class=\"primary\"' : '<button class=\"secondary\"') + ' onclick=\"edit(\\'' + escapeHtml(raw) + '\\')\">');"), [".html (ok ? '<button class=\"primary\"' : '<button class=\"secondary\"') + ' onclick=\"edit(\\'' + escapeHtml(raw) + '\\')\">'"]);
// JS: passes.
$check('fixed conditional attribute in sink', $js("x.html('<input value=\"yes\"' + (on ? ' checked' : '') + '>');"), []);
$check('url-encoded php in plain sink link', $js("x.html('<a href=\"/edit?id=<?= rawurlencode(\$id) ?>\">Edit</a>');"), []);
$check('helper with early return', $js("function escapeHtml(s) {\n    if (!s) return '';\n    return String(s)\n        .replace(/&/g, '&amp;')\n        .replace(/</g, '&lt;')\n        .replace(/>/g, '&gt;')\n        .replace(/\"/g, '&quot;')\n        .replace(/'/g, '&#39;');\n}\nx.html(escapeHtml(raw));"), []);
$check('chain helper', $js("function esc(text) {\n    return String(text)\n        .replace(/&/g, '&amp;')\n        .replace(/</g, '&lt;')\n        .replace(/>/g, '&gt;')\n        .replace(/\"/g, '&quot;')\n        .replace(/'/g, '&#039;');\n}\nx.html(esc(raw));"), []);
$check('map helper', $js("function escapeHtml(s) {\n    return String(s).replace(/[&<>\"']/g, function (c) {\n        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '\"': '&quot;', \"'\": '&#39;' })[c];\n    });\n}\nx.html(escapeHtml(raw));"), []);
$check('fixed htmlTranslate inside sink string', $js("x.html('<b><?= \$this->htmlTranslate(\"Save\") ?></b>');"), []);
$check('getter', $js('var h = $("#x").html();'), []);
$check('fixed html', $js("\$('#x').html('<i>loading</i>');"), []);
$check('innerHTML compare', $js('if (el.innerHTML == "") {}'), []);
$check('escaped html', $js($esc . '$("#x").html(escapeHtml(row.name));'), []);
$check('escaped join', $js($esc . "\$('#x').html('<b>' + escapeHtml(n) + '</b>');"), []);
$check('fixed translation', $js("\$('#x').html('<i></i> <?= \$this->jsTranslate(\"Wait\") ?>');"), []);
$check('fixed ternary html', $js("\$('#x').html(on ? '<b>a</b>' : '<i>b</i>');"), []);
$check('same-quote php in string', $js("\$('#x').html('<b><?= \$this->translate->_('Save') ?></b>');"), []);

$found = (new OutputEscapingScan($root))->scan();

if (in_array('--update', $argv ?? [], true)) {
    if ($failures > 0) {
        fwrite(STDERR, "Self-checks failed: baseline not written.\n");
        exit(1);
    }
    $json = json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (!is_dir(dirname($baselineFile)) && !mkdir(dirname($baselineFile), 0775, true)) {
        fwrite(STDERR, "Cannot create " . dirname($baselineFile) . "\n");
        exit(1);
    }
    if (file_put_contents($baselineFile, $json . "\n") === false) {
        fwrite(STDERR, "Cannot write $baselineFile\n");
        exit(1);
    }
    $total = 0;
    foreach ($found as $kind) {
        foreach ($kind as $exprs) {
            $total += array_sum($exprs);
        }
    }
    echo "output-escaping: baseline written ($total entries)\n";
    exit(0);
}

$baseline = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true) : null;
if (!is_array($baseline)) {
    fwrite(STDERR, "FAIL: baseline missing or unreadable. Run: php tests/output-escaping.php --update\n");
    exit(1);
}

$short = static fn (string $s): string => mb_strlen($s) > 160 ? mb_substr($s, 0, 160) . '…' : $s;
$new = [];
$gone = [];
foreach (['php', 'js'] as $kind) {
    foreach ($found[$kind] as $file => $exprs) {
        foreach ($exprs as $expr => $count) {
            $was = $baseline[$kind][$file][$expr] ?? 0;
            if ($count > $was) {
                $new[] = "$file: " . $short((string) $expr) . ($count - $was > 1 ? ' (x' . ($count - $was) . ')' : '');
            }
        }
    }
    foreach ($baseline[$kind] ?? [] as $file => $exprs) {
        foreach ($exprs as $expr => $count) {
            if (($found[$kind][$file][$expr] ?? 0) < $count) {
                $gone[] = "$file: " . $short((string) $expr);
            }
        }
    }
}

if ($new !== []) {
    $failures++;
    fwrite(STDERR, "FAIL: unescaped output not in the baseline. Escape it (\$this->escape(), htmlspecialchars(), or a JS helper that escapes & < > \" '),\n"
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
