<?php

/**
 * Hides secret values (passwords, tokens, keys) before data is written to a log.
 *
 * A key is secret when its name contains a secret word, in any case and at any
 * depth: "password", "newPassword" and "smtp_password" all match. Settings,
 * flags and dates about a secret, such as "password_length",
 * "force_password_reset" or "password_reset_expires_at", are not secret and
 * stay readable.
 *
 * Every method fails closed: when text cannot be checked, the whole value is
 * replaced by the mask.
 */
final class Pt_Commons_Redact
{
    public const string MASK = '(hidden)';

    /** Matched against the key in snake case: "authToken" is checked as "auth_token". */
    private const string SECRET_PATTERN = '/password|passwd|passphrase|secret|token|hash|api_?key|private_?key|server_?key|authorization|cookie|dsn|download_?link|(^|_)(otp|pin|key)(_|$)/';

    /** Names that describe a secret without holding it. */
    private const string NOT_SECRET_PATTERN = '/^(force|is|has|must)_|^session_hash$|_(id|at|on|date|datetime|time|expires|count|length|min|max|enabled|required|reset|days|attempts|policy|strength)$/';

    /** Keys whose value runs to the end of the line, such as a Cookie header. */
    private const string WHOLE_LINE_PATTERN = '/cookie|authorization/';

    /**
     * A key followed by "=" or ":" (not "::"). The key may be quoted with ",
     * ' or a backtick, may hold \uXXXX escapes, and may close a "[...]" name.
     * The lookbehind and possessive runs keep the scan linear on long text.
     */
    private const string KEY_PATTERN = '/(?<![A-Za-z0-9_%\\\\-])(?<!\.(?![\"\'`\\\\]))(["\'`]?)((?:[A-Za-z0-9_.%-]|\\\\u[0-9A-Fa-f]{4}){1,256}+)\1\]?\s*+(?:=|:(?!:))\s*+/';

    private const int MAX_DEPTH = 32;

    /** Most key-value pairs one text scan looks at before it masks the rest. */
    private const int MAX_TEXT_KEYS = 20000;

    /** Longest text scanned. Anything past it is hidden. */
    private const int MAX_TEXT_BYTES = 1048576;

    /** Longest key name checked. A longer one counts as secret. */
    private const int MAX_KEY_BYTES = 256;

    /** How far into a secret value the end of it is looked for. */
    private const int VALUE_WINDOW_BYTES = 4096;

    /** Longest URL checked. A longer one is hidden whole. */
    private const int MAX_URL_BYTES = 8192;

    /** Largest embedded JSON document decoded. A larger one is scanned as text. */
    private const int MAX_JSON_BYTES = 65536;

    /** Most array entries one call visits before it masks the rest. */
    private const int MAX_NODES = 50000;

    public static function isSecretKey(string $key): bool
    {
        if (strlen($key) > self::MAX_KEY_BYTES) {
            return true;
        }
        $snake = strtolower((string) preg_replace(['/([a-z0-9])([A-Z])/', '/[^A-Za-z0-9]+/'], ['$1_$2', '_'], $key));
        return preg_match(self::SECRET_PATTERN, $snake) === 1
            && preg_match(self::NOT_SECRET_PATTERN, $snake) !== 1;
    }

    /**
     * A copy of $data with every secret value replaced by the mask. Objects
     * become arrays. A string that holds a JSON object or list is redacted
     * inside and returned as JSON. A string that is a URL has its credentials
     * hidden.
     */
    public static function value(mixed $data): mixed
    {
        $budget = self::MAX_NODES;
        if (is_string($data)) {
            return self::stringValue($data, $budget);
        }
        if (is_object($data)) {
            $data = self::objectToArray($data);
        }
        return is_array($data) ? self::walk($data, 0, $budget) : $data;
    }

    /**
     * Request parameters with secrets hidden. The API report download takes
     * its credential as a parameter name, so on that route every parameter
     * other than module, controller and action is hidden.
     *
     * @param array<mixed> $params
     * @return array<mixed>
     */
    public static function params(array $params): array
    {
        $budget = self::MAX_NODES;
        $params = self::walk($params, 0, $budget);
        // "next" holds a login redirect, which can be a signed download link.
        if (isset($params['next']) && is_string($params['next']) && $params['next'] !== '') {
            $params['next'] = self::MASK;
        }
        $route = array_map(static fn ($part) => is_string($part) ? strtolower($part) : '', [$params['module'] ?? '', $params['controller'] ?? '', $params['action'] ?? '']);
        $isReportDownload = $route[0] === 'api' && $route[1] === 'participant' && str_starts_with($route[2], 'download');
        if (!$isReportDownload) {
            return $params;
        }
        $out = [];
        foreach ($params as $key => $value) {
            if (in_array($key, ['module', 'controller', 'action'], true)) {
                $out[$key] = $value;
            } else {
                $out[self::MASK] = self::MASK;
            }
        }
        return $out;
    }

    /**
     * Free text for a log line, such as an error message: secret key-value
     * pairs and credentials in URLs are hidden.
     */
    public static function logText(string $text): string
    {
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            return self::logText(substr($text, 0, self::MAX_TEXT_BYTES)) . self::MASK;
        }
        // JSON writes "/" as "\/". Undo that, so an escaped URL is seen too.
        $text = str_replace('\\/', '/', $text);
        $text = preg_replace_callback(
            '#(?<![A-Za-z0-9+.-])[A-Za-z][A-Za-z0-9+.-]*+://[^\s"\'<>()]++|(?<![\w.~/-])/[A-Za-z0-9_.~%/=+-]++(?:\?[^\s"\'<>()]*+)?#',
            static fn (array $m): string => self::url($m[0]),
            $text
        );
        return $text === null ? self::MASK : self::text($text);
    }

    /**
     * A stack trace with no argument values: one line per frame with the
     * file, line and function. Arguments can hold passwords.
     */
    public static function trace(Throwable $exception, int $maxLength = 8000): string
    {
        $lines = [];
        foreach ($exception->getTrace() as $i => $frame) {
            $where = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? '?') . ')' : '[internal function]';
            $lines[] = '#' . $i . ' ' . $where . ': ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '') . '()';
        }
        $lines[] = '#' . count($lines) . ' {main}';
        return substr(implode("\n", $lines), 0, $maxLength);
    }

    /**
     * Hide the values of secret keys in text that may not be valid JSON, such
     * as a cut-off preview, a query string, a header or SQL. Each key is
     * checked on its own, so in "SQL: auth_token = 'x'" the value of
     * auth_token is hidden even though "SQL" is not secret.
     */
    public static function text(string $text): string
    {
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            return self::text(substr($text, 0, self::MAX_TEXT_BYTES)) . self::MASK;
        }
        $out = '';
        $pos = 0;
        $offset = 0;
        $seen = 0;
        while (true) {
            $found = preg_match(self::KEY_PATTERN, $text, $key, PREG_OFFSET_CAPTURE, $offset);
            if ($found === false || ++$seen > self::MAX_TEXT_KEYS) {
                // Cannot check the rest: hide it.
                return $out . substr($text, $pos, max(0, $offset - $pos)) . self::MASK;
            }
            if ($found === 0) {
                break;
            }
            $start = $key[0][1];
            $end = $start + strlen($key[0][0]);
            $offset = max($end, $start + 1);
            $name = self::keyName($key[2][0]);
            if (self::isSecretKey($name)) {
                $length = self::valueLength($text, $end, preg_match(self::WHOLE_LINE_PATTERN, strtolower($name)) === 1, true);
                $quote = $length > 0 && in_array($text[$end], ['"', "'", '`'], true) ? $text[$end] : '';
                $replacement = $quote . self::MASK . $quote;
            } elseif (($text[$end] ?? '') === '"') {
                // A quoted value can hold escaped JSON with secrets of its own.
                $length = self::valueLength($text, $end, false, false);
                $value = substr($text, $end, $length);
                if (!str_contains($value, '\\"')) {
                    continue;
                }
                $closed = $length > 1 && str_ends_with($value, '"');
                $inner = stripcslashes(substr($value, 1, $closed ? -1 : null));
                $replacement = '"' . addcslashes(self::text($inner), '"\\') . ($closed ? '"' : '');
            } else {
                continue;
            }
            $out .= substr($text, $pos, $end - $pos) . $replacement;
            $pos = $end + $length;
            $offset = max($offset, $pos);
        }
        return $out . substr($text, $pos);
    }

    /**
     * A URL or request path with its credentials hidden: secret query values,
     * Zend "/token/<value>" path pairs, signed download links, login
     * redirects, and the user and password of a DSN such as
     * smtp://user:password@host.
     */
    public static function url(string $url): string
    {
        if (strlen($url) > self::MAX_URL_BYTES) {
            return self::MASK;
        }
        $url = (string) preg_replace('#^([a-z][a-z0-9+.-]*+://)[^/\s]*@#i', '$1' . self::MASK . '@', $url);
        $query = '';
        $cut = strcspn($url, '?#');
        if ($cut < strlen($url)) {
            $query = substr($url, $cut);
            $url = substr($url, 0, $cut);
        }
        $prefix = '';
        if (preg_match('#^([a-z][a-z0-9+.-]*+://[^/]*)(.*)$#is', $url, $m)) {
            [$prefix, $url] = [$m[1], $m[2]];
        }
        $original = explode('/', $url);
        $segments = $original;
        $credentialRoute = false;
        for ($i = 1, $n = count($segments); $i < $n; $i++) {
            // A Zend parameter name such as "token" holds the next segment.
            // An action name such as "reset-password" has a hyphen and does not.
            // "next" holds a login redirect, which can be a signed download link.
            $before = self::keyName($original[$i - 1]);
            $isParamName = !str_contains($before, '-') && (self::isSecretKey($before) || strtolower($before) === 'next');
            $isCredential = self::isCredentialRoute($original, $i);
            $credentialRoute = $credentialRoute || $isCredential;
            if ($segments[$i] !== '' && ($isParamName || $isCredential)) {
                $segments[$i] = self::MASK;
            }
        }
        if ($query !== '') {
            // The report download also reads its credential from the query.
            // A credential route anywhere in the path, or ending it, hides the whole query.
            $credentialRoute = $credentialRoute || self::isCredentialRoute($original, count($original))
                || self::isCredentialRoute($original, count($original) - 1);
            $query = $query[0] === '?' && $credentialRoute ? '?' . self::MASK : self::text($query);
            $query = (string) preg_replace('/([?&]next=)[^&#]*/i', '$1' . self::MASK, $query);
        }
        return $prefix . implode('/', $segments) . $query;
    }

    /**
     * Whether the segments before $i end in a route whose next segment is a
     * credential: a signed download (/dl/) or an API report link
     * (/api/participant/download.../). An install prefix such as /ept may
     * come first.
     *
     * @param list<string> $segments
     */
    private static function isCredentialRoute(array $segments, int $i): bool
    {
        $last = strtolower($segments[$i - 1] ?? '');
        if ($last === 'dl') {
            return true;
        }
        return $i >= 3
            && preg_match('/^download(-[a-z-]+)?$/', $last) === 1
            && strtolower($segments[$i - 2]) === 'participant'
            && strtolower($segments[$i - 3]) === 'api';
    }

    /** A key as PHP and JSON read it: escapes decoded, cut at a NUL byte. */
    private static function keyName(string $key): string
    {
        if (str_contains($key, '\\u')) {
            $decoded = json_decode('"' . $key . '"');
            $key = is_string($decoded) ? $decoded : $key;
        }
        $key = rawurldecode($key);
        $nul = strpos($key, "\0");
        return $nul === false ? $key : substr($key, 0, $nul);
    }

    /**
     * Length of the value that starts at $offset. A quoted value runs to its
     * closing quote, or to the end of the line when there is none. An
     * unquoted value runs to a space or a separator, and a "Bearer" or
     * "Basic" scheme takes its credential along.
     */
    private static function valueLength(string $text, int $offset, bool $wholeLine, bool $secret): int
    {
        if ($wholeLine) {
            return strcspn($text, "\r\n", $offset);
        }
        $length = strlen($text);
        $first = $text[$offset] ?? '';
        if ($first === '"' || $first === "'" || $first === '`') {
            for ($i = $offset + 1; $i < $length; $i++) {
                if ($text[$i] === '\\') {
                    $i++;
                    continue;
                }
                if ($text[$i] === $first) {
                    if ($first === "'" && ($text[$i + 1] ?? '') === "'") {
                        $i++;
                        continue;
                    }
                    return $i - $offset + 1;
                }
            }
            return strcspn($text, "\r\n", $offset);
        }
        // A secret runs to a space, "&" or a closing bracket, so a password
        // with a comma, semicolon or quote in it is hidden whole.
        if ($secret && ($first === '[' || $first === '{')) {
            // A list or object: hide it up to its closing bracket.
            // Brackets inside quoted strings do not count. With no closing
            // bracket, the rest of the line is hidden.
            $depth = 0;
            $quote = '';
            for ($i = $offset; $i < $length && $text[$i] !== "\n"; $i++) {
                $char = $text[$i];
                if ($quote !== '') {
                    if ($char === '\\') {
                        $i++;
                    } elseif ($char === $quote) {
                        $quote = '';
                    }
                    continue;
                }
                if ($char === '"' || $char === "'") {
                    $quote = $char;
                    continue;
                }
                $depth += match ($char) {
                    '[', '{' => 1,
                    ']', '}' => -1,
                    default => 0,
                };
                if ($depth === 0) {
                    return $i - $offset + 1;
                }
            }
            return $i - $offset;
        }
        $stops = $secret ? " \t\r\n&}]" : " \t\r\n,&;{}[]\"'`";
        // Look at a window first, so a secret that ends early costs little.
        $run = strcspn($text, $stops, $offset, self::VALUE_WINDOW_BYTES);
        // A secret ends where the next JSON key starts: a comma, then a
        // quoted name and a colon. Anything else stays part of the secret.
        if ($secret && preg_match('/,\s*"[^"\\\\]{1,100}"\s*:/', substr($text, $offset, $run), $next, PREG_OFFSET_CAPTURE)) {
            return $next[0][1];
        }
        if ($run === self::VALUE_WINDOW_BYTES) {
            // A long run: all of it is the value. The scan moves past it, so
            // the text is still read once.
            $run = strcspn($text, $stops, $offset);
        }
        if (preg_match('/^(?:Bearer|Basic|Token|Digest)$/i', substr($text, $offset, $run))) {
            $spaces = strspn($text, " \t", $offset + $run);
            $run += $spaces + strcspn($text, $stops, $offset + $run + $spaces);
        }
        return $run;
    }

    /** A string with secrets hidden: JSON inside, credentials in a URL. */
    private static function stringValue(string $data, int &$budget): string
    {
        // Strip what the tracking encoder strips too: spaces, BOM, zero-width
        // and control characters.
        $trimmed = preg_replace('/^[\s\p{Z}\p{C}]+/u', '', $data) ?? ltrim($data, " \t\n\r\0\x0B\xEF\xBB\xBF");
        if ($trimmed === '') {
            return $data;
        }
        if (($trimmed[0] === '{' || $trimmed[0] === '[') && strlen($trimmed) <= self::MAX_JSON_BYTES) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return (string) json_encode(self::walk($decoded, 0, $budget), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }
        // Plain text, a URL, or JSON that does not parse.
        return self::logText($trimmed === $data ? $data : $trimmed);
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function walk(array $data, int $depth, int &$budget): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [self::MASK];
        }
        // Build a new array, so a reference inside $data never carries the
        // mask back into the caller's variables.
        $out = [];
        foreach ($data as $key => $item) {
            if (--$budget < 0) {
                $out[self::MASK] = self::MASK;
                break;
            }
            if (is_string($key) && self::isSecretKey(self::keyName($key))) {
                $out[$key] = ($item === null || $item === '' || is_bool($item)) ? $item : self::MASK;
                continue;
            }
            if (is_object($item)) {
                $item = self::objectToArray($item);
            }
            if (is_array($item)) {
                $out[$key] = self::walk($item, $depth + 1, $budget);
            } elseif (is_string($item)) {
                $out[$key] = self::stringValue($item, $budget);
            } else {
                $out[$key] = $item;
            }
        }
        return $out;
    }

    /** @return array<mixed>|string */
    private static function objectToArray(object $item): array|string
    {
        // A decoded JSON object: take its fields one level at a time, so the
        // node budget applies before anything nested is copied.
        if ($item instanceof stdClass) {
            return get_object_vars($item);
        }
        try {
            $array = json_decode((string) json_encode($item, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true);
        } catch (Throwable) {
            return self::MASK;
        }
        return is_array($array) ? $array : self::MASK;
    }
}
