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
    private const string SECRET_PATTERN = '/password|passwd|passphrase|secret|token|hash|api_?key|private_?key|authorization|cookie|dsn|download_?link|(^|_)(otp|pin|key)(_|$)/';

    /** Names that describe a secret without holding it. */
    private const string NOT_SECRET_PATTERN = '/^(force|is|has)_|_(at|on|date|datetime|time|expires|count|length|min|max|enabled|required|reset|days|attempts|policy|strength)$/';

    /** URL paths whose next segment is a credential: signed downloads and API report links. */
    private const string CREDENTIAL_PATH_PATTERN = '#^/(dl|api/participant/download-[a-z-]+)$#i';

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
     * Hide "key": "value" and key=value pairs for secret keys in text that may
     * not be valid JSON, such as a cut-off preview or a query string.
     */
    public static function text(string $text): string
    {
        return (string) preg_replace_callback(
            '/("?)([A-Za-z0-9_.-]+)\1(\s*[:=]\s*)("(?:[^"\\\\]|\\\\.)*"?|[^\s,&{}\[\]"]+)/',
            static function (array $m): string {
                if (!self::isSecretKey($m[2])) {
                    return $m[0];
                }
                $quoted = str_starts_with($m[4], '"');
                return $m[1] . $m[2] . $m[1] . $m[3] . ($quoted ? '"' . self::MASK . '"' : self::MASK);
            },
            $text
        );
    }

    /**
     * A URL or request path with its credentials hidden: secret query values,
     * Zend "/token/<value>" path pairs, signed download links, and the user
     * and password of a DSN such as smtp://user:password@host.
     */
    public static function url(string $url): string
    {
        $url = (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@\s]*@#i', '$1' . self::MASK . '@', $url);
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
            // Look at the original segments, so "/new-password/token/ABC" hides ABC as well.
            $before = $original[$i - 1];
            $path = implode('/', array_slice($original, 0, $i));
            if ($segments[$i] !== '' && (self::isSecretKey(rawurldecode($before)) || preg_match(self::CREDENTIAL_PATH_PATTERN, $path))) {
                $segments[$i] = self::MASK;
            }
        }
        return $prefix . implode('/', $segments) . $query;
    }

    /**
     * Redact a string when it holds JSON. Any other string is returned as is.
     */
    private static function jsonString(string $data): string
    {
        $trimmed = ltrim($data);
        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return $data;
        }
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return $data;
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
