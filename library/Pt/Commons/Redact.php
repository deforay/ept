<?php

/**
 * Hides secret values (passwords, tokens, keys) before data is written to a log.
 *
 * A key is secret when its name contains a secret word, in any case and at any
 * depth: "password", "newPassword" and "smtp_password" all match. Settings,
 * flags and dates about a secret, such as "password_length",
 * "force_password_reset" or "password_reset_expires_at", are not secret and
 * stay readable.
 */
final class Pt_Commons_Redact
{
    public const string MASK = '(hidden)';

    /** Matched against the key in snake case: "authToken" is checked as "auth_token". */
    private const string SECRET_PATTERN = '/password|passwd|passphrase|secret|token|hash|api_?key|private_?key|server_?key|authorization|cookie|dsn|download_?link|(^|_)(otp|pin|key)(_|$)/';

    /** Names that describe a secret without holding it. */
    private const string NOT_SECRET_PATTERN = '/^(force|is|has|must)_|^session_hash$|_(id|at|on|date|datetime|time|expires|count|length|min|max|enabled|required|reset|days|attempts|policy|strength)$/';

    /** URL paths whose next segment is a credential: signed downloads and API report links. */
    private const string CREDENTIAL_PATH_PATTERN = '#^/(dl|api/participant/download(-[a-z-]+)?)$#i';

    /** Characters that may come before a JSON document in a string. */
    private const string LEADING_SPACE = " \t\n\r\0\x0B\xEF\xBB\xBF";

    private const int MAX_DEPTH = 32;

    public static function isSecretKey(string $key): bool
    {
        $snake = strtolower((string) preg_replace(['/([a-z0-9])([A-Z])/', '/[^A-Za-z0-9]+/'], ['$1_$2', '_'], $key));
        return preg_match(self::SECRET_PATTERN, $snake) === 1
            && preg_match(self::NOT_SECRET_PATTERN, $snake) !== 1;
    }

    /**
     * A copy of $data with every secret value replaced by the mask. Objects
     * become arrays. A string that holds a JSON object or list is redacted
     * inside and returned as JSON.
     */
    public static function value(mixed $data): mixed
    {
        if (is_string($data)) {
            return self::jsonString($data);
        }
        if (is_object($data)) {
            $data = self::objectToArray($data);
        }
        return is_array($data) ? self::walk($data, 0) : $data;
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
        $params = self::walk($params, 0);
        $isReportDownload = ($params['module'] ?? '') === 'api'
            && ($params['controller'] ?? '') === 'participant'
            && str_starts_with((string) ($params['action'] ?? ''), 'download');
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
     * Free text for a log line, such as an error message or a stack trace:
     * secret "key": "value" pairs and credentials in URLs are hidden.
     */
    public static function logText(string $text): string
    {
        $text = (string) preg_replace_callback(
            '#[a-z][a-z0-9+.-]*://[^\s"\'<>()]+|(?<![\w.~-])/[A-Za-z0-9_.~%/=+-]+(?:\?[^\s"\'<>()]*)?#i',
            static fn (array $m): string => self::url($m[0]),
            $text
        );
        return self::text($text);
    }

    /**
     * Hide "key": "value" and key=value pairs for secret keys in text that may
     * not be valid JSON, such as a cut-off preview, a query string or SQL.
     * Each key is checked on its own, so in "SQL: auth_token = 'x'" the value
     * of auth_token is hidden even though "SQL" is not secret.
     */
    public static function text(string $text): string
    {
        if (!preg_match_all('/("?)([A-Za-z0-9_.%-]+)\1\s*[:=]\s*/', $text, $keys, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $text;
        }
        $out = '';
        $pos = 0;
        foreach ($keys as $key) {
            $start = $key[0][1];
            $end = $start + strlen($key[0][0]);
            if ($start < $pos || !preg_match('/\G("(?:[^"\\\\]|\\\\.)*"?|(?:(?:Bearer|Basic|Token)\s+)?[^\s,&{}\[\]"]+)/i', $text, $value, 0, $end)) {
                continue;
            }
            $quoted = str_starts_with($value[0], '"');
            if (self::isSecretKey(rawurldecode($key[2][0]))) {
                $replacement = $quoted ? '"' . self::MASK . '"' : self::MASK;
            } elseif ($quoted && str_contains($value[0], '\\"')) {
                // A quoted value can hold escaped JSON with secrets of its own.
                $closed = strlen($value[0]) > 1 && str_ends_with($value[0], '"');
                $inner = stripcslashes(substr($value[0], 1, $closed ? -1 : null));
                $replacement = '"' . addcslashes(self::text($inner), '"\\') . ($closed ? '"' : '');
            } else {
                continue;
            }
            $out .= substr($text, $pos, $end - $pos) . $replacement;
            $pos = $end + strlen($value[0]);
        }
        return $out . substr($text, $pos);
    }

    /**
     * A URL or request path with its credentials hidden: secret query values,
     * Zend "/token/<value>" path pairs, signed download links, and the user
     * and password of a DSN such as smtp://user:password@host.
     */
    public static function url(string $url): string
    {
        $url = (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/\s]*@#i', '$1' . self::MASK . '@', $url);
        $query = '';
        $cut = strcspn($url, '?#');
        if ($cut < strlen($url)) {
            $query = self::text(substr($url, $cut));
            $url = substr($url, 0, $cut);
        }
        $prefix = '';
        if (preg_match('#^([a-z][a-z0-9+.-]*://[^/]*)(.*)$#i', $url, $m)) {
            [$prefix, $url] = [$m[1], $m[2]];
        }
        $original = explode('/', $url);
        $segments = $original;
        for ($i = 1, $n = count($segments); $i < $n; $i++) {
            // A Zend parameter name such as "token" holds the next segment.
            // An action name such as "reset-password" has a hyphen and does not.
            $before = rawurldecode($original[$i - 1]);
            $path = implode('/', array_slice($original, 0, $i));
            $isParamName = !str_contains($before, '-') && self::isSecretKey($before);
            if ($segments[$i] !== '' && ($isParamName || preg_match(self::CREDENTIAL_PATH_PATTERN, $path))) {
                $segments[$i] = self::MASK;
            }
        }
        return $prefix . implode('/', $segments) . $query;
    }

    /**
     * Redact a string when it holds JSON. Text that looks like JSON but does
     * not parse gets the text redaction. Any other string is returned as is.
     */
    private static function jsonString(string $data): string
    {
        $trimmed = ltrim($data, self::LEADING_SPACE);
        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return $data;
        }
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return self::text($data);
        }
        return (string) json_encode(self::walk($decoded, 0), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function walk(array $data, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [self::MASK];
        }
        // Build a new array, so a reference inside $data never carries the
        // mask back into the caller's variables.
        $out = [];
        foreach ($data as $key => $item) {
            if (is_string($key) && self::isSecretKey($key)) {
                $out[$key] = ($item === null || $item === '' || is_bool($item)) ? $item : self::MASK;
                continue;
            }
            if (is_object($item)) {
                $item = self::objectToArray($item);
            }
            if (is_array($item)) {
                $out[$key] = self::walk($item, $depth + 1);
            } elseif (is_string($item)) {
                $out[$key] = self::jsonString($item);
            } else {
                $out[$key] = $item;
            }
        }
        return $out;
    }

    /** @return array<mixed>|string */
    private static function objectToArray(object $item): array|string
    {
        try {
            $array = json_decode((string) json_encode($item, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true);
        } catch (Throwable) {
            return self::MASK;
        }
        return is_array($array) ? $array : self::MASK;
    }
}
