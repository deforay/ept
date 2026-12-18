<?php

/**
 * Hides secret values (passwords, tokens, keys) before data is written to a log.
 *
 * A key is secret when its name contains a secret word, in any case and at any
 * depth: "password", "newPassword" and "smtp_password" all match. Flags and
 * dates about a secret, such as "force_password_reset" or
 * "password_reset_expires_at", are not secret and stay readable.
 */
final class Pt_Commons_Redact
{
    public const string MASK = '(hidden)';

    private const string SECRET_PATTERN = '/password|passwd|passphrase|secret|token|otp|hash|api[_-]?key|private[_-]?key|authorization|cookie|dsn|download[_-]?link|^key$|^pin$/i';

    private const int MAX_DEPTH = 32;

    public static function isSecretKey(string $key): bool
    {
        if (!preg_match(self::SECRET_PATTERN, $key)) {
            return false;
        }
        // "forcePasswordReset", "password_reset_expires_at", "tokenGeneratedOn"
        $snake = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key));
        return !preg_match('/^force_|_(at|on|date|datetime|time|expires|count)$/', $snake);
    }

    /**
     * A copy of $data with every secret value replaced by the mask. Objects
     * become arrays. A string that holds a JSON object or list is redacted
     * inside and returned as JSON.
     */
    public static function value(mixed $data): mixed
    {
        if (is_string($data)) {
            $trimmed = ltrim($data);
            if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
                return $data;
            }
            $decoded = json_decode($data, true);
            if (!is_array($decoded)) {
                return $data;
            }
            return (string) json_encode(self::walk($decoded, 0), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if (is_object($data)) {
            $data = json_decode((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE), true);
        }
        return is_array($data) ? self::walk($data, 0) : $data;
    }

    /**
     * Hide "key": "value" pairs for secret keys in text that may not be valid
     * JSON, such as a cut-off preview.
     */
    public static function text(string $text): string
    {
        return (string) preg_replace_callback(
            '/("?)([A-Za-z0-9_.-]+)\1(\s*[:=]\s*)("(?:[^"\\\\]|\\\\.)*"?|[^\s,&}\]]+)/',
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
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function walk(array $data, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [self::MASK];
        }
        foreach ($data as $key => $item) {
            if (is_string($key) && self::isSecretKey($key)) {
                $data[$key] = ($item === null || $item === '' || is_bool($item)) ? $item : self::MASK;
                continue;
            }
            if (is_object($item)) {
                $item = json_decode((string) json_encode($item, JSON_INVALID_UTF8_SUBSTITUTE), true);
            }
            if (is_array($item)) {
                $data[$key] = self::walk($item, $depth + 1);
            } elseif (is_string($item) && $item !== '' && ($item[0] === '{' || $item[0] === '[')) {
                $data[$key] = self::value($item);
            }
        }
        return $data;
    }
}
